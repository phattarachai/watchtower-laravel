<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Phattarachai\WatchtowerLaravel\Server\Mcp\McpRegistrar;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\ReadToken;
use Phattarachai\WatchtowerLaravel\Server\Replays\ReplayStorage;
use Phattarachai\WatchtowerLaravel\Server\Sentry\LocalTransport;
use Phattarachai\WatchtowerLaravel\Server\Ui\UiPage;
use Phattarachai\WatchtowerLaravel\Support\ClaudeMcpConfig;
use Phattarachai\WatchtowerLaravel\Support\Dsn;
use Phattarachai\WatchtowerLaravel\Support\EmbeddedUiPatcher;
use Phattarachai\WatchtowerLaravel\Support\ReplayConfig;
use Sentry\Client;
use Sentry\SentrySdk;
use Throwable;

/**
 * Reports the host-app wiring the package cannot work around — tables, routes,
 * the two build-tool edits, and the delivery path events actually take — so a
 * half-finished install names what is missing instead of failing silently.
 */
final class DoctorCommand extends Command
{
    /** @var list<string> */
    private const array MODES = ['relay', 'standalone', 'dual'];

    /** @var list<string> */
    private const array TABLES = [
        'watchtower_projects',
        'watchtower_issue_groups',
        'watchtower_events',
        'watchtower_replays',
        'watchtower_replay_segments',
        'watchtower_issue_users',
        'watchtower_alert_rules',
        'watchtower_notifications_sent',
    ];

    private const int REPLAY_BODY_BYTES = 5_242_880;

    protected $signature = 'watchtower:doctor';

    protected $description = 'Check that this application satisfies the Watchtower requirements.';

    public function handle(): int
    {
        $mode = (string) config('watchtower.mode', 'relay');

        $failures = $this->check('Mode', fn (): ?string => in_array($mode, self::MODES, true)
            ? null
            : "watchtower.mode is [{$mode}] — expected one of: ".implode(', ', self::MODES).'.');

        $failures += $mode === 'relay' ? $this->relayChecks() : $this->embeddedChecks();

        $this->newLine();

        if ($failures === 0) {
            $this->components->info('Watchtower looks correctly installed.');

            return self::SUCCESS;
        }

        $this->components->error("{$failures} check(s) need attention.");

        return self::FAILURE;
    }

    private function relayChecks(): int
    {
        $failures = $this->check('Watchtower DSN', fn (): ?string => Dsn::parse(config('watchtower.dsn')) === null
            ? 'watchtower.dsn is missing or malformed — expected scheme://key@host/{numeric project id}.'
            : null);

        $failures += $this->check('Relay route registered', fn (): ?string => config('watchtower.relay.enabled', true) === false
            ? 'watchtower.relay.enabled is false, so the browser tunnel route is not registered.'
            : (Route::has('watchtower.relay') ? null : 'Route [watchtower.relay] is missing.'));

        $this->replayAdvisory();
        $this->claudeMcpAdvisory();

        return $failures;
    }

    /**
     * Whether Claude can triage this project: a `watchtower*` entry in the committed
     * .mcp.json whose headersHelper finds the token, and a token for it on this
     * machine. A static `Bearer ${WATCHTOWER_TOKEN}` header comes through empty
     * under cron and the Claude desktop app, which never source ~/.zshrc. A
     * dev-machine concern, so production skips it, and it never fails: a host
     * that keeps its DSN out of local .env still triages through the skill.
     */
    private function claudeMcpAdvisory(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $dsn = Dsn::parse(config('watchtower.dsn'));

        if ($dsn !== null && $dsn['prefix'] !== '') {
            $this->advisory('Claude MCP', 'The DSN names a standalone Watchtower at '.Dsn::home($dsn).': its MCP server is '.Dsn::home($dsn).'/mcp, with a token minted there.');

            return;
        }

        $host = $dsn === null ? '<watchtower-host>' : $dsn['scheme'].'://'.$dsn['host_with_port'];
        $repair = "Re-run php artisan watchtower:install to write the headersHelper entry, or ask Claude to repair it (the skill's connect.md).";
        $entries = $this->watchtowerMcpEntries();

        if ($entries === []) {
            $this->advisory('Claude MCP', "No watchtower entry in .mcp.json. {$repair}", warn: true);

            return;
        }

        $static = array_keys(array_filter($entries, fn (array $entry): bool => $entry['auth'] === 'static'));

        if ($static !== []) {
            $this->advisory('Claude MCP', implode(', ', $static).' in .mcp.json sends a static Bearer ${WATCHTOWER_TOKEN} header, which goes out empty under cron and the Claude desktop app (neither sources ~/.zshrc). '.$repair, warn: true);

            return;
        }

        $literal = array_keys(array_filter($entries, fn (array $entry): bool => $entry['auth'] === 'other'));

        if ($literal !== []) {
            $this->advisory('Claude MCP', implode(', ', $literal).' in .mcp.json has no headersHelper. Never commit a token or the public DSN key. '.$repair, warn: true);

            return;
        }

        if ($dsn !== null && ! in_array($host, array_column($entries, 'host'), true)) {
            $this->advisory('Claude MCP', "The .mcp.json entries point at another host than the DSN ({$host}). Ask Claude to repair them (connect.md).", warn: true);

            return;
        }

        $summary = implode(', ', array_map(fn (string $name, array $entry): string => "{$name} → {$entry['host']}/mcp/{$entry['project']}", array_keys($entries), $entries));

        if (! app(ClaudeMcpConfig::class)->hasRelayToken()) {
            $this->advisory('Claude MCP', "{$summary}. No Watchtower token on this machine (Keychain claude-secret/WATCHTOWER_TOKEN, \$WATCHTOWER_TOKEN or ~/.watchtower/token): mint one at {$host}/me/access-tokens and store it in the Keychain or ~/.watchtower/token.", warn: true);

            return;
        }

        $this->advisory('Claude MCP', $summary.'.');
    }

    /**
     * @return array<string, array{host: string, project: string, auth: 'helper'|'static'|'other'}>
     */
    private function watchtowerMcpEntries(): array
    {
        $path = base_path('.mcp.json');
        $config = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $entries = [];

        foreach ((array) ($config['mcpServers'] ?? []) as $name => $server) {
            if (! is_array($server) || ! str_starts_with((string) $name, 'watchtower')) {
                continue;
            }

            if (preg_match('#^(https?://[^/]+)/mcp/([^/?\#]+)/?$#', (string) ($server['url'] ?? ''), $match) !== 1) {
                continue;
            }

            $entries[(string) $name] = [
                'host' => $match[1],
                'project' => $match[2],
                'auth' => match (true) {
                    is_string($server['headersHelper'] ?? null) && $server['headersHelper'] !== '' => 'helper',
                    str_contains((string) ($server['headers']['Authorization'] ?? ''), '${WATCHTOWER_TOKEN}') => 'static',
                    default => 'other',
                },
            ];
        }

        return $entries;
    }

    private function replayAdvisory(): void
    {
        if (! ReplayConfig::configured()) {
            $this->advisory('Session Replay', 'Off — set WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE to record replays on the central Watchtower.');

            return;
        }

        $rates = 'session '.ReplayConfig::sessionSampleRate().', on-error '.ReplayConfig::onErrorSampleRate();

        match (true) {
            ReplayConfig::publishedHelperLacksReplay() => $this->advisory('Session Replay', "On ({$rates}), but resources/js/vendor/watchtower.js predates replay. Re-publish it with `php artisan vendor:publish --tag=watchtower-js --force`.", warn: true),
            self::bytes((string) ini_get('post_max_size')) < self::REPLAY_BODY_BYTES => $this->advisory('Session Replay', "On ({$rates}), but post_max_size is ".ini_get('post_max_size').' — a replay segment can be 5 MB. Raise post_max_size and nginx client_max_body_size to at least 5M.', warn: true),
            default => $this->advisory('Session Replay', "On ({$rates}). Turn on the project's replay switch on the central Watchtower, and keep nginx client_max_body_size at 5M or more."),
        };
    }

    private static function bytes(string $size): int
    {
        $value = (int) $size;

        return match (strtoupper(substr(trim($size), -1))) {
            'G' => $value * 1_073_741_824,
            'M' => $value * 1_048_576,
            'K' => $value * 1_024,
            default => $value,
        };
    }

    private function embeddedReplayAdvisory(): void
    {
        if (config('watchtower.mode') !== 'standalone') {
            if (ReplayConfig::configured()) {
                $this->advisory('Session Replay', 'WATCHTOWER_REPLAY_* rates are set, but '.config('watchtower.mode').' mode refuses replay envelopes (relay forwards them, standalone stores them). Unset them.', warn: true);
            }

            return;
        }

        $projects = Project::query()->where('replays_enabled', true)->pluck('name');

        if ($projects->isEmpty() && ! ReplayConfig::configured()) {
            return;
        }

        $disk = ReplayStorage::diskName();
        $where = "disk [{$disk}], under ".trim((string) config('watchtower.server.replay.path', 'watchtower/replays'), '/').'/';
        $switched = $projects->isEmpty()
            ? 'no project has its replay switch on yet (`php artisan watchtower:project replays-on <project>`)'
            : 'on for '.$projects->implode(', ');

        match (true) {
            ! ReplayStorage::configured() => $this->advisory('Session Replay', "Stored on {$where}, but filesystems.disks.{$disk} is not defined. Set WATCHTOWER_REPLAY_DISK to a configured, private disk.", warn: true),
            self::bytes((string) ini_get('post_max_size')) < self::REPLAY_BODY_BYTES => $this->advisory('Session Replay', "Stored on {$where}; {$switched}. post_max_size is ".ini_get('post_max_size').' — a replay segment can be 5 MB. Raise post_max_size and nginx client_max_body_size to at least 5M.', warn: true),
            default => $this->advisory('Session Replay', "Stored on {$where}; {$switched}. Keep nginx client_max_body_size at 5M or more."),
        };
    }

    private function embeddedChecks(): int
    {
        $failures = $this->check('Tables migrated', function (): ?string {
            $schema = Schema::connection(config('watchtower.server.connection'));

            $missing = array_values(array_filter(
                self::TABLES,
                fn (string $table): bool => ! $schema->hasTable($table),
            ));

            return $missing === [] ? null : 'Run `php artisan migrate` — missing: '.implode(', ', $missing).'.';
        });

        $failures += $this->check('Ingest route registered', fn (): ?string => Route::has('watchtower.server.ingest.envelope')
            ? null
            : 'Route [watchtower.server.ingest.envelope] is missing.');

        $failures += $this->uiChecks();
        $failures += $this->check('Active project', fn (): ?string => Project::query()->where('is_active', true)->exists()
            ? null
            : 'No active project. Create one with `php artisan watchtower:project create "My App"`.');

        $this->mailAdvisory();
        $failures += $this->queueCheck();
        $this->redisMemoryAdvisory();
        $this->mcpAdvisory();
        $this->readApiAdvisory();
        $this->embeddedReplayAdvisory();

        return $failures + $this->selfCaptureCheck();
    }

    /**
     * The issue UI is optional: a host can turn it off and triage through MCP,
     * and it needs inertiajs/inertia-laravel, which the package only suggests.
     * The page, alias and Tailwind checks only mean something once both hold.
     */
    private function uiChecks(): int
    {
        if (config('watchtower.server.ui.enabled', true) === false) {
            $this->advisory('Issue UI', 'Disabled (WATCHTOWER_UI_ENABLED=false) — triage through the MCP server.');

            return 0;
        }

        if (! UiPage::available()) {
            return $this->check('Issue UI', fn (): string => 'inertiajs/inertia-laravel is not installed — `composer require inertiajs/inertia-laravel` to mount the UI (it needs an Inertia + React host), or set WATCHTOWER_UI_ENABLED=false to run without it.');
        }

        $failures = $this->check('UI route registered', fn (): ?string => Route::has('watchtower.ui.issues')
            ? null
            : 'Route [watchtower.ui.issues] is missing.');

        $failures += $this->check('Inertia page published', fn (): ?string => EmbeddedUiPatcher::publishedPagePath(base_path()) !== null
            ? null
            : 'Re-run `watchtower:install --standalone`, or publish the stub with `vendor:publish --tag=watchtower-inertia`.');

        $this->strayPageAdvisory();

        $failures += $this->check('Vite alias @watchtower', fn (): ?string => $this->anyViteConfigHasAlias()
            ? null
            : 'Add a resolve.alias entry for @watchtower to vite.config.js — see the package README.');

        return $failures + $this->checkTailwind();
    }

    /**
     * Before 1.5.1, `vendor:publish --tag=watchtower-inertia` always wrote
     * Watchtower.jsx, so re-publishing in a TypeScript host left it beside the
     * Watchtower.tsx the app actually loads, which kept the old stub.
     */
    private function strayPageAdvisory(): void
    {
        if (! is_file(resource_path('js/pages/Watchtower.jsx')) || ! is_file(resource_path('js/pages/Watchtower.tsx'))) {
            return;
        }

        $this->advisory('Inertia page extension', 'Both Watchtower.jsx and Watchtower.tsx are in resources/js/pages. A TypeScript app loads Watchtower.tsx, so Watchtower.jsx is a stray copy and the .tsx may be an older stub. Delete Watchtower.jsx, then refresh Watchtower.tsx with `php artisan vendor:publish --tag=watchtower-inertia --force`.', warn: true);
    }

    private function checkTailwind(): int
    {
        $css = EmbeddedUiPatcher::cssFilePath(base_path());

        if (! is_file($css)) {
            return $this->check('Watchtower CSS', fn (): string => 'No resources/css/watchtower.css — re-run `watchtower:install --standalone`, or create it with the Tailwind prefix(tw) import + @source lines.');
        }

        $failures = $this->check('Tailwind prefix(tw)', fn (): ?string => EmbeddedUiPatcher::hasTailwindPrefix($css)
            ? null
            : "The module's markup needs `".EmbeddedUiPatcher::TAILWIND_IMPORT.'` in resources/css/watchtower.css.');

        return $failures + $this->check('Tailwind @source for the package', fn (): ?string => EmbeddedUiPatcher::hasTailwindSource($css)
            ? null
            : 'Add `'.EmbeddedUiPatcher::TAILWIND_SOURCE.'` to resources/css/watchtower.css, or Tailwind will emit none of the module\'s classes.');
    }

    /**
     * A misconfigured mailer only shows up when an alert fires, so it is worth
     * a row here — but it never fails the run.
     */
    private function mailAdvisory(): void
    {
        $mailer = (string) config('mail.default', 'smtp');

        if (in_array($mailer, ['array', 'log'], true)) {
            $this->advisory('Mail transport', "Mailer is [{$mailer}] — alert emails will not leave the app.", warn: true);

            return;
        }

        $this->advisory('Mail transport', "Alert emails go out over the [{$mailer}] mailer.");
    }

    /**
     * A dedicated queue is only safe if something consumes it, so a named queue
     * on a Horizon host is a real check: Horizon must have a supervisor for this
     * environment listening on it, or events pile up unprocessed.
     */
    private function queueCheck(): int
    {
        $connection = (string) (config('watchtower.server.queue.connection') ?? config('queue.default', 'sync'));
        $queue = (string) config('watchtower.server.queue.name');

        if ($connection === 'sync') {
            $this->advisory('Queue', 'Queue is [sync] — every event is normalized inline on the request that reported it.', warn: true);

            return 0;
        }

        if ($queue === '') {
            $this->advisory('Queue', "Events share the host's default queue on [{$connection}] — set WATCHTOWER_QUEUE_NAME=watchtower and give it its own worker or Horizon supervisor.", warn: true);

            return 0;
        }

        if (config('horizon') === null) {
            $this->advisory('Queue', "Events are processed on the [{$queue}] queue of [{$connection}] — keep a worker running with --queue={$queue}.");

            return 0;
        }

        return $this->check("Horizon listens on [{$queue}]", fn (): ?string => $this->horizonListensOn($connection, $queue)
            ? null
            : 'No Horizon supervisor for the ['.app()->environment()."] environment consumes [{$connection}:{$queue}] — events would pile up unprocessed. Add a supervisor (see the Watchtower skill) or unset WATCHTOWER_QUEUE_NAME.");
    }

    /**
     * An unbounded Redis that holds the queue turns any runaway into an outage
     * (OOM kill → every request 500s); an evicting one silently drops jobs.
     */
    private function redisMemoryAdvisory(): void
    {
        $connection = (string) (config('watchtower.server.queue.connection') ?? config('queue.default', 'sync'));

        if (config("queue.connections.{$connection}.driver") !== 'redis') {
            return;
        }

        try {
            $info = $this->flatten((array) Redis::connection(config("queue.connections.{$connection}.connection") ?? 'default')->command('info', ['memory']));
        } catch (Throwable) {
            $this->advisory('Redis memory', 'Could not read INFO memory — make sure Redis has maxmemory set with maxmemory-policy noeviction.', warn: true);

            return;
        }

        $max = (int) ($info['maxmemory'] ?? 0);
        $policy = (string) ($info['maxmemory_policy'] ?? 'unknown');

        match (true) {
            $max === 0 => $this->advisory('Redis memory', 'maxmemory is unset — a queue runaway grows until the kernel OOM-kills Redis. Set maxmemory with maxmemory-policy noeviction.', warn: true),
            $policy !== 'noeviction' => $this->advisory('Redis memory', "maxmemory-policy is [{$policy}] — Redis can evict queued jobs. Prefer noeviction on the queue instance.", warn: true),
            default => $this->advisory('Redis memory', 'Capped at '.round($max / 1_048_576).' MB with noeviction.'),
        };
    }

    /**
     * phpredis returns INFO as a flat map; predis nests it under the section.
     *
     * @param  array<mixed>  $info
     * @return array<string, mixed>
     */
    private function flatten(array $info): array
    {
        $flat = [];

        foreach ($info as $key => $value) {
            $flat = is_array($value) ? [...$flat, ...$this->flatten($value)] : [...$flat, (string) $key => $value];
        }

        return $flat;
    }

    /**
     * Resolve the plan the way Horizon's ProvisioningPlan deploys it: the first
     * environment key that matches APP_ENV (patterns like `*` included) gets
     * every `defaults` supervisor merged in, and one scaled to zero processes
     * never starts.
     */
    private function horizonListensOn(string $connection, string $queue): bool
    {
        $environment = app()->environment();
        $plan = collect((array) config('horizon.environments', []))
            ->first(fn (mixed $supervisors, int|string $name): bool => Str::is((string) $name, $environment));

        if ($plan === null) {
            return false;
        }

        foreach (array_replace_recursive((array) config('horizon.defaults', []), (array) $plan) as $options) {
            $options = (array) $options;
            $queues = explode(',', implode(',', (array) ($options['queue'] ?? [])));
            $processes = (int) ($options['maxProcesses'] ?? $options['max_processes'] ?? $options['processes'] ?? 1);

            if ($processes > 0 && ($options['connection'] ?? $connection) === $connection && in_array($queue, $queues, true)) {
                return true;
            }
        }

        return false;
    }

    private function mcpAdvisory(): void
    {
        if (! McpRegistrar::available()) {
            $this->advisory('MCP server', 'laravel/mcp is not installed — `composer require laravel/mcp` to serve the embedded MCP server.', warn: true);

            return;
        }

        if (config('watchtower.server.mcp.enabled', true) === false) {
            $this->advisory('MCP server', 'watchtower.server.mcp.enabled is false — the MCP route is not registered.', warn: true);

            return;
        }

        $project = new Project;

        if (! Schema::connection($project->getConnectionName())->hasColumn($project->getTable(), 'mcp_token_hash')) {
            $this->advisory('MCP server', 'Mounted at '.McpRegistrar::route().' — run `php artisan migrate` to add MCP tokens.', warn: true);

            return;
        }

        if (! Project::query()->where('is_active', true)->whereNotNull('mcp_token_hash')->exists()) {
            $this->advisory('MCP server', 'Mounted at '.McpRegistrar::route().' — no active project has an MCP token. Mint one with `php artisan watchtower:project mcp-token <project>`.', warn: true);

            return;
        }

        if ((bool) config('watchtower.server.mcp.legacy_keys', true)) {
            $this->advisory('MCP server', 'Mounted at '.McpRegistrar::route().' — still accepts public DSN keys. Set WATCHTOWER_MCP_LEGACY_KEYS=false once .mcp.json sends the MCP token.', warn: true);

            return;
        }

        $this->advisory('MCP server', 'Mounted at '.McpRegistrar::route().' — authenticates with project MCP tokens.');
    }

    private function readApiAdvisory(): void
    {
        if (! config('watchtower.server.read_api.enabled', false)) {
            return;
        }

        $token = new ReadToken;

        if (! Schema::connection($token->getConnectionName())->hasTable($token->getTable())) {
            $this->advisory('Read API', 'Enabled, but its token table is missing. Run `php artisan migrate`.', warn: true);

            return;
        }

        $expiry = ReadToken::query()->where('expires_at', '>', now())->max('expires_at');

        match (true) {
            $expiry === null => $this->advisory('Read API', 'Enabled, but no token is valid. Create one with `php artisan watchtower:read-token create <name> --project=<slug>`, or turn it off.', warn: true),
            now()->addDays(14)->greaterThan($expiry) => $this->advisory('Read API', "Enabled. The last valid token expires {$expiry}.", warn: true),
            default => $this->advisory('Read API', 'Enabled, read-only.'),
        };
    }

    private function selfCaptureCheck(): int
    {
        $setting = config('watchtower.server.self_capture', 'transport');

        if ($setting === false || $setting === 'false') {
            $this->advisory('Self-capture', "Disabled — this app's own exceptions are not stored locally.", warn: true);

            return 0;
        }

        if ($setting === 'loopback') {
            $this->advisory('Self-capture', "Loopback — the SDK posts events over HTTP to this app's ingest route.");

            return 0;
        }

        return $this->check('Self-capture', fn (): ?string => match (true) {
            SentrySdk::getCurrentHub()->getClient() === null => 'No Sentry client is bound — set SENTRY_LARAVEL_DSN so the SDK initializes.',
            ! $this->transportBound() => "The Sentry client is not using Watchtower's in-process transport.",
            default => null,
        });
    }

    private function transportBound(): bool
    {
        $client = SentrySdk::getCurrentHub()->getClient();

        return $client instanceof Client && $client->getTransport() instanceof LocalTransport;
    }

    private function anyViteConfigHasAlias(): bool
    {
        $paths = EmbeddedUiPatcher::viteConfigPaths(base_path());

        if ($paths === []) {
            return false;
        }

        foreach ($paths as $path) {
            if (EmbeddedUiPatcher::hasAlias($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(): (string|null)  $check
     */
    private function check(string $label, callable $check): int
    {
        try {
            $problem = $check();
        } catch (Throwable $throwable) {
            $problem = $throwable->getMessage();
        }

        $this->components->twoColumnDetail($label, $problem === null ? '<fg=green>OK</>' : '<fg=red>FAIL</>');

        if ($problem !== null) {
            $this->line("  <fg=gray>{$problem}</>");

            return 1;
        }

        return 0;
    }

    /** A row that reports state without ever failing the run. */
    private function advisory(string $label, string $note, bool $warn = false): void
    {
        $this->components->twoColumnDetail($label, '<fg=green>OK</>');
        $this->line($warn ? "  <fg=yellow>{$note}</>" : "  <fg=gray>{$note}</>");
    }
}
