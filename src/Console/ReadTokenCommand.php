<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Console;

use Illuminate\Console\Command;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\ReadToken;

/**
 * Tokens for the read-only API of an embedded install.
 */
class ReadTokenCommand extends Command
{
    private const int MAX_DAYS = 365;

    protected $signature = 'watchtower:read-token
        {action=list : list, create or revoke}
        {name? : A label for a new token, or the id of the one to revoke}
        {--project=* : Slug or id of a project the token may read (repeat for more)}
        {--days=90 : Days until it expires, at most 365}';

    protected $description = 'List, create or revoke tokens for the read-only fix-candidates API.';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'list' => $this->list(),
            'create' => $this->create(),
            'revoke' => $this->revoke(),
            default => $this->refuse('Unknown action. Expected list, create or revoke.'),
        };
    }

    private function list(): int
    {
        $slugs = Project::query()->pluck('slug', 'id');

        $this->table(
            ['ID', 'Name', 'Projects', 'Expires', 'Last used', 'From'],
            ReadToken::query()->orderBy('id')->get()->map(fn (ReadToken $token): array => [
                (string) $token->id,
                $token->name,
                implode(', ', array_map(fn (int $id): string => (string) ($slugs[$id] ?? "#{$id}"), $token->project_ids)),
                $token->expires_at->toDateString().($token->expires_at->isPast() ? ' (expired)' : ''),
                $token->last_used_at?->toDateTimeString() ?? 'never',
                $token->last_used_ip ?? '',
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function create(): int
    {
        $name = trim((string) $this->argument('name'));
        $wanted = (array) $this->option('project');
        $days = (int) $this->option('days');

        if ($name === '' || $wanted === []) {
            return $this->refuse('Pass a name and at least one --project.');
        }

        if ($days < 1 || $days > self::MAX_DAYS) {
            return $this->refuse('--days takes 1 to '.self::MAX_DAYS.'.');
        }

        $ids = [];

        foreach ($wanted as $needle) {
            $project = Project::query()->where(ctype_digit((string) $needle) ? 'id' : 'slug', $needle)->first();

            if ($project === null) {
                return $this->refuse("No project matches [{$needle}].");
            }

            $ids[] = (int) $project->getKey();
        }

        [$token, $plaintext] = ReadToken::mint($name, array_values(array_unique($ids)), now()->addDays($days));

        $this->info("Created read token #{$token->id} [{$name}], valid until {$token->expires_at->toDateString()}. It is shown once:");
        $this->line($plaintext);

        if (! config('watchtower.server.read_api.enabled', false)) {
            $this->warn('The read API is off. Set WATCHTOWER_READ_API_ENABLED=true to serve it.');
        }

        return self::SUCCESS;
    }

    private function revoke(): int
    {
        $id = (string) $this->argument('name');
        $token = ctype_digit($id) ? ReadToken::query()->find((int) $id) : null;

        if ($token === null) {
            return $this->refuse('Pass the id of a token from `watchtower:read-token list`.');
        }

        $token->delete();
        $this->info("Revoked read token #{$id} [{$token->name}].");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
