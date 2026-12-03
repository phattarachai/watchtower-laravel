<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Replay;

use Phattarachai\WatchtowerCore\Replay\ReplayEventMeta;
use Phattarachai\WatchtowerCore\Replay\ReplayType;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;

/**
 * The replay segment a standalone ingest is about to store, handed to the
 * `recordReplaysWhen()` callback as its second argument. The ingest request
 * comes from the browser SDK, usually with no session, so this is where the
 * user lives: `user` is what the page passed to `Sentry.setUser()`. It is
 * client-claimed — fine for choosing what to record, never for access.
 */
final readonly class ReplayContext
{
    /**
     * @param  array{id?: string, email?: string, username?: string}  $user
     * @param  list<string>  $urls  pages this segment visited (segment 0 carries the entry URL)
     */
    public function __construct(
        public Project $project,
        public string $replayId,
        public int $segmentId,
        public ReplayType $type,
        public array $user,
        public array $urls,
        public ?string $requestUrl,
        public ?string $environment,
        public ?string $release,
    ) {}

    public static function from(Project $project, ReplayEventMeta $meta): self
    {
        return new self(
            project: $project,
            replayId: $meta->replayId,
            segmentId: $meta->segmentId,
            type: $meta->replayType,
            user: $meta->user,
            urls: $meta->urls,
            requestUrl: $meta->requestUrl,
            environment: $meta->environment,
            release: $meta->release,
        );
    }

    public function userId(): ?string
    {
        return $this->user['id'] ?? null;
    }
}
