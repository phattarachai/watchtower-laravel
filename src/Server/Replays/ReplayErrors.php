<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;

/**
 * A replay's errors: events tagged with its id, plus the ids the SDK listed in
 * `error_ids` (a buffer replay names the error that flushed it), both scoped
 * to the replay's project.
 */
final class ReplayErrors
{
    /**
     * @return Collection<int, Event>
     */
    public function forReplay(Replay $replay): Collection
    {
        return $this->query([$replay])
            ->with('group:id,project_id,title')
            ->orderBy('received_at')
            ->get(['id', 'group_id', 'project_id', 'replay_id', 'received_at', 'sdk_name']);
    }

    /**
     * @param  iterable<Replay>  $replays
     * @return array<string, int> error count keyed by replay id
     */
    public function countsFor(iterable $replays): array
    {
        $replays = collect($replays);

        if ($replays->isEmpty()) {
            return [];
        }

        $events = $this->query($replays->all())->get(['id', 'replay_id']);

        return $replays->mapWithKeys(function (Replay $replay) use ($events): array {
            $errorIds = $this->errorIdsOf($replay);

            return [$replay->id => $events
                ->filter(fn (Event $event): bool => $event->replay_id === $replay->id || in_array($event->id, $errorIds, true))
                ->count()];
        })->all();
    }

    /**
     * @param  list<Replay>  $replays
     * @return Builder<Event>
     */
    private function query(array $replays): Builder
    {
        $replays = collect($replays);
        $errorIds = $replays->flatMap($this->errorIdsOf(...))->values()->all();

        return Event::query()
            ->whereIn('project_id', $replays->pluck('project_id')->unique()->values())
            ->where(fn (Builder $query) => $query
                ->whereIn('replay_id', $replays->pluck('id'))
                ->when($errorIds !== [], fn (Builder $query) => $query->orWhereIn('id', $errorIds)));
    }

    /**
     * Event ids are stored in the dashed form; the SDK lists them as 32 hex.
     *
     * @return list<string>
     */
    private function errorIdsOf(Replay $replay): array
    {
        return collect($replay->error_ids ?? [])
            ->map(fn (string $id): ?string => Replay::uuid($id))
            ->filter()
            ->values()
            ->all();
    }
}
