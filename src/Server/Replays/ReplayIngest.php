<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Phattarachai\WatchtowerCore\Replay\ReplayEventMeta;
use Phattarachai\WatchtowerCore\Replay\ReplayRecording;
use Phattarachai\WatchtowerCore\Sentry\EnvelopeItem;
use Phattarachai\WatchtowerLaravel\Replay\ReplayContext;
use Phattarachai\WatchtowerLaravel\Replay\ReplayMode;
use Phattarachai\WatchtowerLaravel\Server\Ingest\IngestCategory;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Watchtower;
use Throwable;

/**
 * Admits one replay segment (`replay_event` + `replay_recording`) in
 * standalone mode. Any non-2xx ends that replay in the SDK, with no retry, so
 * the status code is how the server stops a recording:
 *
 *   project switch off                                 429  3600:replay:project
 *   recordReplaysWhen() → off                          429  3600:replay:project
 *   malformed, or a replay id of another project       400  invalid_replay
 *   recordReplaysWhen() → buffer, segment is session   403  replay_mode_refused
 *   replay bucket spent                                429  60:replay:project
 *   over a size or count cap                           413  replay_too_large
 *   the disk refused the write                         503  replay_storage_unavailable
 */
final readonly class ReplayIngest
{
    public const int DISABLED_RETRY_AFTER = 3_600;

    private const int WINDOW_SECONDS = 60;

    public function __construct(private StoreReplaySegment $storeSegment) {}

    /**
     * @param  list<EnvelopeItem>  $items  the envelope's replay items
     * @return JsonResponse|null null when the segment was stored
     */
    public function accept(Project $project, array $items, Request $request): ?JsonResponse
    {
        if (! $project->replays_enabled) {
            return self::switchedOff('replays_disabled');
        }

        $meta = $this->meta($items);
        $recording = ReplayRecording::fromPayload($this->payloadOf($items, 'replay_recording') ?? '');

        if (! $meta instanceof ReplayEventMeta || ! $recording instanceof ReplayRecording || $meta->segmentId !== $recording->segmentId) {
            return new JsonResponse(['error' => 'invalid_replay'], 400);
        }

        $mode = Watchtower::replayModeOrNull($request, ReplayContext::from($project, $meta));

        if ($mode === ReplayMode::Off) {
            return self::switchedOff();
        }

        if ($mode !== null && ! $mode->allows($meta->replayType)) {
            return new JsonResponse(['error' => 'replay_mode_refused'], 403);
        }

        if (! $this->spend((int) $project->getKey())) {
            return new JsonResponse(['error' => 'rate_limited'], 429, [
                'Retry-After' => (string) self::WINDOW_SECONDS,
                'X-Sentry-Rate-Limits' => IngestCategory::Replay->rateLimitHeader(self::WINDOW_SECONDS),
            ]);
        }

        return match (($this->storeSegment)($project, $meta, $recording)) {
            ReplaySegmentOutcome::Stored => null,
            ReplaySegmentOutcome::TooLarge => new JsonResponse(['error' => 'replay_too_large'], 413),
            ReplaySegmentOutcome::ForeignReplay => new JsonResponse(['error' => 'invalid_replay'], 400),
            ReplaySegmentOutcome::StorageFailed => new JsonResponse(['error' => 'replay_storage_unavailable'], 503),
        };
    }

    /**
     * The SDK stops sending replays from this browser for an hour; errors keep
     * flowing. Also what dual mode answers, since it never stores replays.
     */
    public static function switchedOff(string $error = 'replay_not_recorded'): JsonResponse
    {
        return new JsonResponse(['error' => $error], 429, [
            'X-Sentry-Rate-Limits' => IngestCategory::Replay->rateLimitHeader(self::DISABLED_RETRY_AFTER),
        ]);
    }

    private function spend(int $projectId): bool
    {
        $limit = IngestCategory::Replay->limit();

        if ($limit <= 0) {
            return true;
        }

        $key = IngestCategory::Replay->key($projectId);

        try {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return false;
            }

            RateLimiter::hit($key, self::WINDOW_SECONDS);
        } catch (Throwable) {
            // A cache outage must not stop replays any more than it stops errors.
        }

        return true;
    }

    /**
     * @param  list<EnvelopeItem>  $items
     */
    private function meta(array $items): ?ReplayEventMeta
    {
        $payload = $this->payloadOf($items, 'replay_event');

        return is_array($payload) ? ReplayEventMeta::fromPayload($payload) : null;
    }

    /**
     * @param  list<EnvelopeItem>  $items
     * @return array<string, mixed>|string|null
     */
    private function payloadOf(array $items, string $type): array|string|null
    {
        foreach ($items as $item) {
            if ($item->type() === $type) {
                return $item->payload;
            }
        }

        return null;
    }
}
