<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Ui;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Replays\ReplayErrors;

/**
 * The replay list: most recently active first, filterable by project, type and
 * user (an exact id, email or username). The entry URL is shown as a path;
 * the full URL, which may carry a token in its query, stays out of the props.
 */
final class ReplayListPresenter
{
    public const int PER_PAGE = 50;

    /** @var list<string> */
    public const array TYPES = ['buffer', 'session'];

    /**
     * @return array<string, mixed>
     */
    public static function props(Request $request): array
    {
        $filters = self::filters($request);

        /** @var LengthAwarePaginator<int, Replay> $paginator */
        $paginator = self::query($filters)->paginate(self::PER_PAGE)->withQueryString();
        $replays = $paginator->items();
        $errors = app(ReplayErrors::class)->countsFor($replays);

        return [
            'filters' => $filters,
            'projects' => ProjectPresenter::options(),
            'replays' => [
                'data' => array_map(fn (Replay $replay): array => self::row($replay, $errors[$replay->id] ?? 0), $replays),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Replay $replay, int $errorCount): array
    {
        return [
            'id' => $replay->hexId(),
            'project_id' => $replay->project_id,
            'type' => $replay->replay_type,
            'started_at' => ($replay->recording_started_at ?? $replay->started_at)->toIso8601String(),
            'duration_s' => $replay->durationSeconds(),
            'path' => ReplaySummary::path($replay->entryUrl()),
            'user' => ReplaySummary::userLabel($replay),
            'device' => ReplaySummary::device($replay->user_agent),
            'environment' => $replay->environment,
            'segment_count' => $replay->segment_count,
            'error_count' => $errorCount,
            'truncated_reason' => $replay->truncated_reason,
        ];
    }

    /**
     * @return array{project_id: int|null, type: string|null, user: string|null}
     */
    private static function filters(Request $request): array
    {
        $project = trim((string) $request->query('project_id', ''));
        $type = (string) $request->query('type', '');
        $user = trim((string) $request->query('user', ''));

        return [
            'project_id' => ctype_digit($project) ? (int) $project : null,
            'type' => in_array($type, self::TYPES, true) ? $type : null,
            'user' => $user === '' ? null : $user,
        ];
    }

    /**
     * @param  array{project_id: int|null, type: string|null, user: string|null}  $filters
     * @return Builder<Replay>
     */
    private static function query(array $filters): Builder
    {
        return Replay::query()
            ->when($filters['project_id'] !== null, fn (Builder $query) => $query->where('project_id', $filters['project_id']))
            ->when($filters['type'] !== null, fn (Builder $query) => $query->where('replay_type', $filters['type']))
            ->when($filters['user'] !== null, fn (Builder $query) => $query->where(fn (Builder $user) => $user
                ->where('user->id', $filters['user'])
                ->orWhere('user->email', $filters['user'])
                ->orWhere('user->username', $filters['user'])))
            ->orderByDesc('last_segment_at')
            ->orderByDesc('id');
    }
}
