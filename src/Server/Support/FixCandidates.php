<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\IssueGroup;

/**
 * The unresolved errors a fixing tool should look at, in the same shape as the
 * central server's endpoint. The payload is an allowlist: title, counts, where
 * it happened and the stack trace, with emails and long numbers masked. No
 * user, cookie, header, request body, query string or breadcrumb leaves here.
 */
class FixCandidates
{
    private const int LIMIT = 100;

    public function __construct(private readonly ClaudeIssuePrompt $prompt) {}

    /**
     * @param  list<int>  $projectIds
     * @return Collection<int, IssueGroup>
     */
    public function since(Carbon $since, array $projectIds): Collection
    {
        return IssueGroup::query()
            ->with('project')
            ->whereIn('project_id', $projectIds)
            ->whereHas('project', fn (Builder $query) => $query->where('is_active', true))
            ->where('status', IssueGroup::STATUS_UNRESOLVED)
            ->whereIn('level', ['error', 'fatal'])
            ->where('last_seen_at', '>=', $since)
            ->whereHas('events', fn (Builder $query) => $this->deployed($query)->where('received_at', '>=', $since))
            ->orderByDesc('event_count')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * @return array{id: int, title: string, level: string, event_count: int, user_count: int, first_seen_at: ?string, last_seen_at: ?string, last_status_change_at: ?string, environment: ?string, server_name: ?string, permalink: string, project: array{slug: string}, prompt: string}
     */
    public function payload(IssueGroup $group): array
    {
        $event = $this->deployed(Event::query()->where('group_id', $group->getKey()))->latest('received_at')->first();
        $server = $event?->payload['server_name'] ?? null;
        $permalink = $this->permalink($group);

        return [
            'id' => (int) $group->getKey(),
            'title' => $this->mask((string) $group->title),
            'level' => (string) $group->level,
            'event_count' => (int) $group->event_count,
            'user_count' => (int) $group->user_count,
            'first_seen_at' => $group->first_seen_at?->toIso8601String(),
            'last_seen_at' => $group->last_seen_at?->toIso8601String(),
            'last_status_change_at' => $group->last_status_change_at?->toIso8601String(),
            'environment' => $event?->environment,
            'server_name' => is_string($server) ? $server : null,
            'permalink' => $permalink,
            'project' => ['slug' => (string) $group->project->slug],
            'prompt' => $this->mask($this->prompt->build($group->project, $group, $event, $permalink)),
        ];
    }

    /**
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    private function deployed(Builder $query): Builder
    {
        return $query->whereNotNull('environment')
            ->where('environment', '!=', 'local')
            ->where('environment', 'not like', '%.local');
    }

    /**
     * An exception message can quote what a customer typed: an email, a phone
     * number, a national id. URLs lose their query string for the same reason.
     */
    private function mask(string $text): string
    {
        return (string) preg_replace(
            [
                '#(https?://[^\s?\#"\'<>]+)\?[^\s"\'<>)]*#i',
                '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u',
                '/(?<![\w-])\d-\d{4}-\d{5}-\d{2}-\d(?![\w-])/',
                '/(?<![\w-])(?:\+\d{1,3}|0\d{1,2})[ -]\d{2,4}[ -]\d{3,4}(?:[ -]\d{3,4})?(?![\w-])/',
                '/(?<!\w)\+?\d{9,}(?!\w)/',
            ],
            ['$1', '[email]', '[number]', '[number]', '[number]'],
            $text,
        );
    }

    private function permalink(IssueGroup $group): string
    {
        return Route::has('watchtower.ui.issue')
            ? route('watchtower.ui.issue', ['group' => $group->getKey()])
            : url(trim((string) config('watchtower.server.path', 'watchtower'), '/').'/issues/'.$group->getKey());
    }
}
