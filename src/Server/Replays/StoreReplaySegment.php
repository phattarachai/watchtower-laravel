<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Phattarachai\WatchtowerCore\Replay\ReplayEventMeta;
use Phattarachai\WatchtowerCore\Replay\ReplayRecording;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;
use Throwable;

/**
 * Writes one segment to the replay disk, as received, and folds its metadata
 * into the replay row — inside the request, never through the queue.
 *
 * Idempotent per segment: `(replay_id, segment_id)` is unique, so a re-sent
 * segment overwrites the same object and upserts the same row. The replay row
 * is locked for the write, so two segments of one replay can't race the caps.
 */
final class StoreReplaySegment
{
    public function __construct(private readonly RecordingSpan $recordingSpan) {}

    public function __invoke(Project $project, ReplayEventMeta $meta, ReplayRecording $recording): ReplaySegmentOutcome
    {
        $span = $this->recordingSpan->measure($recording->body, $recording->encoding);
        $connection = DB::connection((new Replay)->getConnectionName());

        try {
            return $connection->transaction(fn (): ReplaySegmentOutcome => $this->store($project, $meta, $recording, $span));
        } catch (ReplayStorageFailed $e) {
            Log::warning('Watchtower could not write a replay segment to its disk.', [
                'disk' => ReplayStorage::diskName(),
                'replay_id' => $meta->replayId,
                'segment_id' => $meta->segmentId,
                'error' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
            ]);

            return ReplaySegmentOutcome::StorageFailed;
        }
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}|null  $span
     */
    private function store(Project $project, ReplayEventMeta $meta, ReplayRecording $recording, ?array $span): ReplaySegmentOutcome
    {
        $replay = $this->lockReplay($project, $meta);

        if ($replay->project_id !== (int) $project->getKey()) {
            return ReplaySegmentOutcome::ForeignReplay;
        }

        $overCap = $this->capExceeded($replay, $meta->segmentId, $recording->bytes());

        if ($overCap !== null) {
            $replay->update(['truncated_reason' => $overCap]);

            return ReplaySegmentOutcome::TooLarge;
        }

        $this->write($replay->segmentPath($meta->segmentId), $recording->body);

        ReplaySegment::query()->upsert([[
            'replay_id' => $replay->id,
            'segment_id' => $meta->segmentId,
            'encoding' => $recording->encoding->value,
            'bytes' => $recording->bytes(),
            'segment_timestamp' => $this->toAppTime($meta->timestamp),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['replay_id', 'segment_id'], ['encoding', 'bytes', 'segment_timestamp', 'updated_at']);

        $this->foldMeta($replay, $meta, $span);

        return ReplaySegmentOutcome::Stored;
    }

    private function lockReplay(Project $project, ReplayEventMeta $meta): Replay
    {
        $id = (string) Replay::uuid($meta->replayId);
        $startedAt = $this->toAppTime($meta->replayStartedAt) ?? CarbonImmutable::now();

        Replay::query()->createOrFirst(['id' => $id], [
            'project_id' => $project->getKey(),
            'replay_type' => $meta->replayType->value,
            'started_at' => $startedAt,
            'last_segment_at' => $this->toAppTime($meta->timestamp) ?? $startedAt,
            'urls' => [],
            'error_ids' => [],
            'environment' => $meta->environment,
            'release' => $meta->release,
            'platform' => $meta->platform,
            'sdk_name' => $meta->sdkName,
            'sdk_version' => $meta->sdkVersion,
            'user' => $meta->user ?: null,
            'request_url' => $meta->requestUrl,
            'user_agent' => $meta->userAgent,
        ]);

        return Replay::query()->lockForUpdate()->findOrFail($id);
    }

    private function capExceeded(Replay $replay, int $segmentId, int $bytes): ?string
    {
        $storedBytes = $replay->segments()->where('segment_id', $segmentId)->value('bytes');

        return match (true) {
            $bytes > (int) config('watchtower.server.replay.max_segment_bytes') => 'segment_bytes',
            $storedBytes === null && $replay->segment_count >= (int) config('watchtower.server.replay.max_segments') => 'segment_count',
            $replay->bytes - (int) $storedBytes + $bytes > (int) config('watchtower.server.replay.max_replay_bytes') => 'replay_bytes',
            default => null,
        };
    }

    /**
     * One `put` per segment: atomic on object storage, and a re-sent segment
     * simply overwrites its object. A disk that throws, or answers false with
     * `throw` off, rolls the rows back too.
     */
    private function write(string $path, string $body): void
    {
        try {
            $written = ReplayStorage::disk()->put($path, $body);
        } catch (Throwable $e) {
            throw new ReplayStorageFailed('Replay disk write failed.', previous: $e);
        }

        if ($written === false) {
            throw new ReplayStorageFailed("Replay disk refused {$path}.");
        }
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}|null  $span
     */
    private function foldMeta(Replay $replay, ReplayEventMeta $meta, ?array $span): void
    {
        $totals = $replay->segments()->selectRaw('count(*) as segment_count, coalesce(sum(bytes), 0) as bytes')->first();
        $segmentAt = $this->toAppTime($meta->timestamp);

        $replay->update([
            'segment_count' => (int) $totals?->getAttribute('segment_count'),
            'bytes' => (int) $totals?->getAttribute('bytes'),
            'urls' => $this->mergeCapped($replay->urls ?? [], $meta->urls, ReplayEventMeta::MAX_URLS),
            'error_ids' => $this->mergeCapped($replay->error_ids ?? [], $meta->errorIds, ReplayEventMeta::MAX_ERROR_IDS),
            'last_segment_at' => $segmentAt instanceof CarbonImmutable && $segmentAt->isAfter($replay->last_segment_at) ? $segmentAt : $replay->last_segment_at,
            'user' => $replay->user ?: ($meta->user ?: null),
            ...$this->widenedSpan($replay, $span),
        ]);
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}|null  $span
     * @return array{recording_started_at?: CarbonImmutable, recording_ended_at?: CarbonImmutable}
     */
    private function widenedSpan(Replay $replay, ?array $span): array
    {
        if ($span === null) {
            return [];
        }

        return [
            'recording_started_at' => $replay->recording_started_at?->min($span['start']) ?? $span['start'],
            'recording_ended_at' => $replay->recording_ended_at?->max($span['end']) ?? $span['end'],
        ];
    }

    /**
     * @param  list<string>  $stored
     * @param  list<string>  $incoming
     * @return list<string>
     */
    private function mergeCapped(array $stored, array $incoming, int $cap): array
    {
        return array_slice(array_values(array_unique([...$stored, ...$incoming])), 0, $cap);
    }

    private function toAppTime(?float $epoch): ?CarbonImmutable
    {
        return $epoch === null ? null : CarbonImmutable::createFromTimestamp($epoch, (string) config('app.timezone'));
    }
}
