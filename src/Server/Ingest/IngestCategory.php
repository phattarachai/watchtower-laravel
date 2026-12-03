<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Ingest;

/**
 * The per-project per-minute budgets. Replay segments spend their own, so a
 * busy replay can never starve error ingest, and errors never stop a replay.
 * The value is the category the SDK reads from `X-Sentry-Rate-Limits`.
 */
enum IngestCategory: string
{
    case Error = 'error';
    case Replay = 'replay';

    public function key(int $projectId): string
    {
        return match ($this) {
            self::Error => IngestThrottle::projectKey($projectId),
            self::Replay => "watchtower:ingest:replay:{$projectId}",
        };
    }

    public function limit(): int
    {
        return match ($this) {
            self::Error => (int) config('watchtower.server.rate_limit_per_min', 300),
            self::Replay => (int) config('watchtower.server.replay.rate_limit_per_min', 600),
        };
    }

    public function rateLimitHeader(int $retryAfter): string
    {
        return "{$retryAfter}:{$this->value}:project";
    }
}
