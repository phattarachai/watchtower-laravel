<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Console;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\NotificationSent;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;
use Phattarachai\WatchtowerLaravel\Server\Replays\ReplayStorage;
use Throwable;

/**
 * Drops aged event rows and the alert-dedup ledger. Issue groups survive: a
 * group with a zero event_count is still the record that this class of failure
 * was seen, and its status is what stops it being re-alerted.
 *
 * Session replays go after `server.replay.retention_days` since their last
 * segment: each replay's objects on the replay disk first, then its rows. A
 * replay whose objects can't be deleted keeps its row, so the next run retries
 * it instead of leaving an orphan in the bucket.
 */
final class PruneCommand extends Command
{
    private const int CHUNK = 1000;

    private const int NOTIFICATION_KEEP_DAYS = 90;

    protected $signature = 'watchtower:prune';

    protected $description = 'Delete Watchtower events and session replays past their retention window, and stale notification records.';

    public function handle(): int
    {
        $events = 0;

        foreach (Project::query()->orderBy('id')->get() as $project) {
            $events += $this->pruneProject($project);
        }

        $this->line("Events past retention: {$events} row(s) deleted.");

        $replays = $this->pruneReplays();
        $this->line("Replays past retention: {$replays['deleted']} deleted".($replays['failed'] > 0 ? ", {$replays['failed']} kept (their objects could not be deleted)." : '.'));

        $notifications = $this->pruneNotifications();
        $this->line('Notification records older than '.self::NOTIFICATION_KEEP_DAYS." days: {$notifications} row(s) deleted.");

        return self::SUCCESS;
    }

    private function pruneProject(Project $project): int
    {
        $days = $project->retention_days ?? (int) config('watchtower.server.retention_days', 90);

        if ($days <= 0) {
            return 0;
        }

        $cutoff = Carbon::now()->subDays($days);

        return $this->deleteInChunks(fn (): Builder => Event::query()
            ->where('project_id', $project->getKey())
            ->where('received_at', '<', $cutoff));
    }

    /**
     * @return array{deleted: int, failed: int}
     */
    private function pruneReplays(): array
    {
        $days = (int) config('watchtower.server.replay.retention_days', 30);
        $tally = ['deleted' => 0, 'failed' => 0];

        if ($days <= 0) {
            return $tally;
        }

        Replay::query()
            ->where('last_segment_at', '<', Carbon::now()->subDays($days))
            ->select(['id', 'project_id', 'started_at'])
            ->chunkById(self::CHUNK / 10, function ($replays) use (&$tally): void {
                $gone = [];

                foreach ($replays as $replay) {
                    if ($this->deleteObjects($replay)) {
                        $gone[] = $replay->getKey();
                    } else {
                        $tally['failed']++;
                    }
                }

                if ($gone !== []) {
                    ReplaySegment::query()->whereIn('replay_id', $gone)->delete();
                    $tally['deleted'] += Replay::query()->whereKey($gone)->delete();
                }
            });

        return $tally;
    }

    private function deleteObjects(Replay $replay): bool
    {
        try {
            return ReplayStorage::disk()->deleteDirectory($replay->storageDirectory()) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function pruneNotifications(): int
    {
        $cutoff = Carbon::now()->subDays(self::NOTIFICATION_KEEP_DAYS);

        return $this->deleteInChunks(fn (): Builder => NotificationSent::query()
            ->where('sent_at', '<', $cutoff));
    }

    /**
     * Deletes by explicit key batches: Postgres has no `DELETE ... LIMIT`, so a
     * limited builder would silently delete the whole match in one statement.
     *
     * @param  Closure(): Builder<*>  $filtered  a fresh, filtered query per pass
     */
    private function deleteInChunks(Closure $filtered): int
    {
        $deleted = 0;

        while (true) {
            $keys = $filtered()->orderBy('id')->limit(self::CHUNK)->pluck('id');

            if ($keys->isEmpty()) {
                return $deleted;
            }

            $removed = $filtered()->whereIn('id', $keys->all())->delete();

            if ($removed === 0) {
                return $deleted;
            }

            $deleted += $removed;
        }
    }
}
