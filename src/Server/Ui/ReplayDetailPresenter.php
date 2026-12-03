<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Ui;

use Illuminate\Http\Request;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\IssueGroup;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Replays\ReplayErrors;

final class ReplayDetailPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function props(Request $request, Replay $replay): array
    {
        $errors = app(ReplayErrors::class)->forReplay($replay);
        $startAt = $request->query('t');

        return [
            'replay' => [
                ...ReplayListPresenter::row($replay, $errors->count()),
                'release' => $replay->release,
                'project' => $replay->project?->name,
            ],
            'tags' => ReplaySummary::tags($replay),
            'player' => ReplayPlayer::config($replay, $errors, is_string($startAt) && ctype_digit($startAt) ? (int) $startAt : null),
        ];
    }

    /**
     * The replay an issue page plays: the selected event's own, else the most
     * recent event of the group that has a stored replay. Opens 5 s before
     * that event.
     *
     * @return array<string, mixed>|null
     */
    public static function forIssue(IssueGroup $group, ?Event $selected): ?array
    {
        $event = self::replayed($selected) ?? Event::query()
            ->where('group_id', $group->getKey())
            ->whereNotNull('replay_id')
            ->whereIn('replay_id', Replay::query()->select('id')->where('project_id', $group->project_id))
            ->orderByDesc('received_at')
            ->first();

        $replay = $event?->replay;

        if ($event === null || $replay === null || $replay->project_id !== (int) $group->project_id) {
            return null;
        }

        $errors = app(ReplayErrors::class)->forReplay($replay);
        $offset = ReplayPlayer::offsetFor($replay, $event);

        return [
            ...ReplayListPresenter::row($replay, $errors->count()),
            'event_id' => (string) $event->getKey(),
            'is_selected_event' => $selected !== null && $event->is($selected),
            'player' => ReplayPlayer::config($replay, $errors, $offset),
        ];
    }

    private static function replayed(?Event $event): ?Event
    {
        return $event !== null && $event->replay_id !== null && $event->replay !== null ? $event : null;
    }
}
