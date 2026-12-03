<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Ui\ProjectPresenter;

/**
 * Scriptable project management for standalone/dual installs — the same
 * operations the Settings screen exposes, without a browser.
 */
class ProjectCommand extends Command
{
    /** @var list<string> */
    private const array ACTIONS = ['list', 'create', 'rotate-key', 'mcp-token', 'activate', 'deactivate', 'replays-on', 'replays-off'];

    protected $signature = 'watchtower:project
        {action=list : list, create, rotate-key, mcp-token, activate, deactivate, replays-on or replays-off}
        {name? : Project name (create) or name/slug/id of an existing project}
        {--platform=laravel : Platform for a newly created project}';

    protected $description = 'List, create, rotate, mint MCP tokens for, (de)activate or switch Session Replay on embedded Watchtower projects.';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        if (! in_array($action, self::ACTIONS, true)) {
            $this->error("Unknown action [{$action}]. Expected one of: ".implode(', ', self::ACTIONS).'.');

            return self::FAILURE;
        }

        return match ($action) {
            'create' => $this->create(),
            'rotate-key' => $this->rotateKey(),
            'mcp-token' => $this->mintMcpToken(),
            'activate' => $this->setActive(true),
            'deactivate' => $this->setActive(false),
            'replays-on' => $this->setReplays(true),
            'replays-off' => $this->setReplays(false),
            default => $this->list(),
        };
    }

    private function list(): int
    {
        $projects = Project::query()->orderBy('id')->get();

        if ($projects->isEmpty()) {
            $this->warn('No projects yet. Create one with: php artisan watchtower:project create "My App"');

            return self::SUCCESS;
        }

        $appUrl = (string) config('app.url', 'http://localhost');

        $this->table(
            ['ID', 'Name', 'Slug', 'Platform', 'Active', 'Replays', 'Key', 'MCP token', 'DSN'],
            $projects->map(fn (Project $project): array => [
                (string) $project->getKey(),
                $project->name,
                $project->slug,
                $project->platform,
                $project->is_active ? 'yes' : 'no',
                $project->replays_enabled ? 'on' : 'off',
                $this->mask($project->public_key),
                $project->mcp_token_hash === null ? 'none' : 'set',
                $project->buildDsn($appUrl),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function create(): int
    {
        $name = trim((string) ($this->argument('name') ?? ''));

        if ($name === '') {
            $name = trim((string) $this->ask('Project name'));
        }

        if ($name === '') {
            $this->error('A project name is required.');

            return self::FAILURE;
        }

        $platform = (string) $this->option('platform');

        if (! in_array($platform, ProjectPresenter::PLATFORMS, true)) {
            $this->error("Unknown platform [{$platform}]. Expected one of: ".implode(', ', ProjectPresenter::PLATFORMS).'.');

            return self::FAILURE;
        }

        $project = Project::create([
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'platform' => $platform,
            'public_key' => Project::newPublicKey(),
            'is_active' => true,
        ]);

        $this->info("Created project [{$project->name}] (id {$project->getKey()}).");
        $this->line($project->buildDsn((string) config('app.url', 'http://localhost')));

        return self::SUCCESS;
    }

    private function rotateKey(): int
    {
        $project = $this->findProject();

        if ($project === null) {
            return self::FAILURE;
        }

        $project->update(['public_key' => Project::newPublicKey()]);

        $this->info("Rotated the key for [{$project->name}]. Update every SDK DSN:");
        $this->line($project->refresh()->buildDsn((string) config('app.url', 'http://localhost')));

        return self::SUCCESS;
    }

    private function mintMcpToken(): int
    {
        $project = $this->findProject();

        if ($project === null) {
            return self::FAILURE;
        }

        $replacing = $project->mcp_token_hash !== null;
        $token = $project->mintMcpToken();

        $this->info(($replacing ? 'Replaced' : 'Minted')." the MCP token for [{$project->name}]. It is shown once:");
        $this->line($token);
        $this->line('Export it as WATCHTOWER_MCP_TOKEN in the shell Claude Code starts from; .mcp.json sends Bearer ${WATCHTOWER_MCP_TOKEN}. Never commit it.');

        return self::SUCCESS;
    }

    private function setActive(bool $active): int
    {
        $project = $this->findProject();

        if ($project === null) {
            return self::FAILURE;
        }

        $project->update(['is_active' => $active]);

        $this->info("Project [{$project->name}] is now ".($active ? 'active' : 'inactive').'.');

        return self::SUCCESS;
    }

    private function setReplays(bool $enabled): int
    {
        $project = $this->findProject();

        if ($project === null) {
            return self::FAILURE;
        }

        $project->update(['replays_enabled' => $enabled]);

        $this->info("Session Replay for [{$project->name}] is now ".($enabled ? 'on' : 'off').'.');

        if ($enabled && config('watchtower.mode', 'relay') !== 'standalone') {
            $this->warn('Only standalone mode stores replays; in '.config('watchtower.mode', 'relay').' mode the switch has no effect.');
        }

        return self::SUCCESS;
    }

    private function findProject(): ?Project
    {
        $needle = trim((string) ($this->argument('name') ?? ''));

        if ($needle === '') {
            $this->error('Pass the project id, slug or name.');

            return null;
        }

        $project = Project::query()
            ->when(ctype_digit($needle), fn ($query) => $query->orWhere('id', (int) $needle))
            ->orWhere('slug', $needle)
            ->orWhere('name', $needle)
            ->first();

        if ($project === null) {
            $this->error("No project matches [{$needle}].");
        }

        return $project;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'project' : $base;
        $slug = $base;

        while (Project::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(6));
        }

        return $slug;
    }

    private function mask(string $key): string
    {
        return strlen($key) <= 8
            ? str_repeat('*', strlen($key))
            : substr($key, 0, 4).str_repeat('*', 8).substr($key, -4);
    }
}
