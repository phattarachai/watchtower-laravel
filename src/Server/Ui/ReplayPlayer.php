<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Ui;

use Illuminate\Support\Collection;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;

/**
 * What the browser player needs to fetch and mount one replay: the segment
 * URLs in order, any gap in them, and the errors to mark on the scrubber.
 * The recording itself never travels in the page props.
 */
final class ReplayPlayer
{
    /** The player opens this long before the error it was linked from. */
    public const int LEAD_IN_MS = 5_000;

    /**
     * @param  Collection<int, Event>  $errors
     * @return array{
     *     id: string,
     *     url: string,
     *     segments: list<array{id: int, encoding: string, url: string}>,
     *     missingSegments: list<int>,
     *     startedAtMs: int,
     *     startAtMs: int|null,
     *     errors: list<array{atMs: int, title: string, origin: string, url: string}>,
     * }
     */
    public static function config(Replay $replay, Collection $errors, ?int $startAtMs = null): array
    {
        $segments = $replay->segments()->orderBy('segment_id')->get(['segment_id', 'encoding']);

        return [
            'id' => $replay->hexId(),
            'url' => self::url($replay, $startAtMs),
            'segments' => $segments->map(fn (ReplaySegment $segment): array => [
                'id' => $segment->segment_id,
                'encoding' => $segment->encoding->value,
                'url' => route('watchtower.ui.replays.segment', ['replay' => $replay->hexId(), 'segment' => $segment->segment_id]),
            ])->values()->all(),
            'missingSegments' => self::missing($segments->pluck('segment_id')),
            'startedAtMs' => $replay->started_at->getTimestampMs(),
            'startAtMs' => $startAtMs === null ? null : max(0, $startAtMs),
            'errors' => $errors->map(fn (Event $event): array => [
                'atMs' => $event->received_at->getTimestampMs(),
                'title' => (string) ($event->group->title ?? 'Error'),
                'origin' => str_contains((string) $event->sdk_name, 'php') ? 'php' : 'browser',
                'url' => route('watchtower.ui.issue', ['group' => $event->group_id, 'event' => $event->getKey()]),
            ])->values()->all(),
        ];
    }

    /** Where the player opens for an error: LEAD_IN_MS before it. */
    public static function offsetFor(Replay $replay, Event $event): int
    {
        return max(0, $event->received_at->getTimestampMs() - $replay->started_at->getTimestampMs() - self::LEAD_IN_MS);
    }

    public static function url(Replay $replay, ?int $startAtMs = null): string
    {
        return route('watchtower.ui.replay', array_filter([
            'replay' => $replay->hexId(),
            't' => $startAtMs,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * @param  Collection<int, int>  $present
     * @return list<int>
     */
    private static function missing(Collection $present): array
    {
        if ($present->isEmpty()) {
            return [];
        }

        return collect(range(0, (int) $present->max()))->diff($present)->values()->all();
    }
}
