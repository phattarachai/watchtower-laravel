<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use Carbon\CarbonImmutable;
use Phattarachai\WatchtowerCore\Replay\ReplayEncoding;

/**
 * A replay's length is the span of its top-level rrweb event timestamps, not
 * `replay_start_timestamp` (the session start, long before a buffer's ~60 s)
 * or when a segment was sent. The segment is inflated (capped) and the
 * `"timestamp":<13 digits>}` that closes a top-level event is read with one
 * regex; the JSON is never decoded. SDK breadcrumb and span frames carry
 * seconds, so they never match.
 */
final class RecordingSpan
{
    private const int MAX_INFLATED_BYTES = 64 * 1024 * 1024;

    private const string TOP_LEVEL_EVENT_END = '/"timestamp":(\d{13})\}(?=\s*(?:,\s*\{"type"|\]))/';

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable}|null
     */
    public function measure(string $body, ReplayEncoding $encoding): ?array
    {
        $json = $this->inflate($body, $encoding);

        if ($json === null || preg_match_all(self::TOP_LEVEL_EVENT_END, $json, $matches) < 1) {
            return null;
        }

        $timestamps = array_map(intval(...), $matches[1]);

        return [
            'start' => $this->toAppTime(min($timestamps)),
            'end' => $this->toAppTime(max($timestamps)),
        ];
    }

    private function inflate(string $body, ReplayEncoding $encoding): ?string
    {
        $resolved = $encoding === ReplayEncoding::Unknown ? ReplayEncoding::sniff($body) : $encoding;

        $inflated = match ($resolved) {
            ReplayEncoding::Zlib, ReplayEncoding::Gzip => @zlib_decode($body, self::MAX_INFLATED_BYTES),
            ReplayEncoding::None => $body,
            ReplayEncoding::Unknown => false,
        };

        return is_string($inflated) ? $inflated : null;
    }

    private function toAppTime(int $epochMs): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs($epochMs, (string) config('app.timezone'));
    }
}
