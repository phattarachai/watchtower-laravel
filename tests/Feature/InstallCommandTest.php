<?php

declare(strict_types=1);

use Phattarachai\WatchtowerLaravel\Console\InstallCommand;
use Phattarachai\WatchtowerLaravel\Support\ClaudeMcpConfig;

beforeEach(function (): void {
    $this->bootstrapPath = base_path('bootstrap/app.php');
    $this->envPath = base_path('.env');
    $this->originalBootstrap = is_file($this->bootstrapPath) ? file_get_contents($this->bootstrapPath) : null;
    $this->originalEnv = is_file($this->envPath) ? file_get_contents($this->envPath) : null;

    if (! is_dir(dirname($this->bootstrapPath))) {
        mkdir(dirname($this->bootstrapPath), 0777, true);
    }

    file_put_contents($this->bootstrapPath, <<<'PHP'
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
PHP);

    file_put_contents($this->envPath, "APP_NAME=Testing\n");

    // Never consult the developer's real Keychain.
    $this->app->singleton(ClaudeMcpConfig::class, fn (): ClaudeMcpConfig => new class extends ClaudeMcpConfig
    {
        protected function keychainHasRelayToken(): bool
        {
            return false;
        }
    });
});

afterEach(function (): void {
    if ($this->originalBootstrap !== null) {
        file_put_contents($this->bootstrapPath, $this->originalBootstrap);
    } else {
        @unlink($this->bootstrapPath);
    }

    if ($this->originalEnv !== null) {
        file_put_contents($this->envPath, $this->originalEnv);
    } else {
        @unlink($this->envPath);
    }

    @unlink(base_path('.mcp.json'));
    @unlink(base_path('vite.config.js'));
    @unlink(resource_path('js/vendor/watchtower.js'));
    @unlink(resource_path('js/vendor/livewire.js'));
    @unlink(resource_path('js/vendor/noise.js'));
    @unlink(resource_path('js/vendor/replay-config.js'));
    @unlink(resource_path('js/vendor/replay-integration.js'));
    @unlink(resource_path('js/vendor/replay-link.js'));
    @rmdir(resource_path('js/vendor'));
    @rmdir(resource_path('js'));

    // vendor:publish drops config/watchtower.php into the Testbench skeleton,
    // where it shadows the package config on every later run — mergeConfigFrom
    // is shallow, so a stale copy silently drops newly added keys.
    @unlink(config_path('watchtower.php'));
});

it('writes env keys and patches bootstrap/app.php', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $env = (string) file_get_contents($this->envPath);
    $bootstrap = (string) file_get_contents($this->bootstrapPath);

    expect($env)->toContain('WATCHTOWER_DSN=http://abc@watchtower.test/42')
        ->and($env)->toContain('SENTRY_LARAVEL_DSN=http://abc@watchtower.test/42');

    expect($bootstrap)->toContain('use Sentry\\Laravel\\Integration;')
        ->and($bootstrap)->toContain('Integration::handles($exceptions);');
});

it('is idempotent on a second run', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $bootstrap = (string) file_get_contents($this->bootstrapPath);

    expect(substr_count($bootstrap, 'Integration::handles($exceptions)'))->toBe(1);
    expect(substr_count($bootstrap, 'use Sentry\\Laravel\\Integration;'))->toBe(1);
});

it('does not modify files in dry-run mode', function (): void {
    $envBefore = (string) file_get_contents($this->envPath);
    $bootstrapBefore = (string) file_get_contents($this->bootstrapPath);

    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--dry-run' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    expect(file_get_contents($this->envPath))->toBe($envBefore);
    expect(file_get_contents($this->bootstrapPath))->toBe($bootstrapBefore);
});

it('fails on invalid DSN', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://no-project@watchtower.test/'])
        ->assertExitCode(1);
});

it('writes the headersHelper MCP entry into a fresh .mcp.json', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Wrote .mcp.json with the Watchtower MCP server (key: watchtower).')
        ->assertExitCode(0);

    $json = (string) file_get_contents(base_path('.mcp.json'));

    expect(json_decode($json, true))->toBe(['mcpServers' => ['watchtower' => [
        'type' => 'http',
        'url' => 'http://watchtower.test/mcp/42',
        'headersHelper' => ClaudeMcpConfig::HEADERS_HELPER,
    ]]])
        ->and($json)->toContain("\n        \"watchtower\": {\n            \"type\": \"http\",")
        ->and($json)->not->toContain('"headers"');
});

it('replaces an old static-header entry and keeps the other servers', function (): void {
    file_put_contents(base_path('.mcp.json'), json_encode(['mcpServers' => [
        'laravel-boost' => ['command' => 'php', 'args' => ['artisan', 'boost:mcp'], 'env' => new stdClass],
        'watchtower' => ['type' => 'http', 'url' => 'http://watchtower.test/mcp/42', 'headers' => ['Authorization' => 'Bearer ${WATCHTOWER_TOKEN}']],
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Updated the Watchtower MCP server in .mcp.json')
        ->assertExitCode(0);

    $json = (string) file_get_contents(base_path('.mcp.json'));
    $servers = json_decode($json, true)['mcpServers'];

    expect(array_keys($servers))->toBe(['laravel-boost', 'watchtower'])
        ->and($servers['laravel-boost']['args'])->toBe(['artisan', 'boost:mcp'])
        ->and($json)->toContain('"env": {}')
        ->and($servers['watchtower'])->toBe(ClaudeMcpConfig::relayEntry('http://watchtower.test/mcp/42'));
});

it('leaves an up-to-date entry alone on a second run', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('already up to date')
        ->assertExitCode(0);
});

it('does not overwrite a .mcp.json it cannot parse', function (): void {
    file_put_contents(base_path('.mcp.json'), '{ not json');

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('.mcp.json is not valid JSON')
        ->expectsOutputToContain('"headersHelper"')
        ->assertExitCode(0);

    expect(file_get_contents(base_path('.mcp.json')))->toBe('{ not json');
});

it('skips the MCP step entirely when --no-mcp is passed', function (): void {
    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--no-mcp' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->doesntExpectOutputToContain('MCP')
        ->assertExitCode(0);

    expect(base_path('.mcp.json'))->not->toBeFile();
});

it('tells the user where to store the token when this machine has none', function (): void {
    $saved = ['WATCHTOWER_TOKEN' => getenv('WATCHTOWER_TOKEN'), 'HOME' => getenv('HOME')];
    putenv('WATCHTOWER_TOKEN');
    putenv('HOME='.sys_get_temp_dir().'/wt-install-home-'.uniqid());

    try {
        $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
            ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
            ->expectsOutputToContain('No Watchtower token on this machine')
            ->expectsOutputToContain('http://watchtower.test/me/access-tokens')
            ->expectsOutputToContain('security add-generic-password -U -s claude-secret -a WATCHTOWER_TOKEN -w')
            ->assertExitCode(0);
    } finally {
        foreach ($saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }
});

it('only describes the MCP entry in dry-run mode', function (): void {
    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--dry-run' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Would write the watchtower MCP server (http://watchtower.test/mcp/42) into .mcp.json.')
        ->assertExitCode(0);

    expect(base_path('.mcp.json'))->not->toBeFile();
});

it('writes SENTRY_SEND_DEFAULT_PII=true when user confirms', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    expect((string) file_get_contents($this->envPath))
        ->toContain('SENTRY_SEND_DEFAULT_PII=true');
});

it('writes SENTRY_SEND_DEFAULT_PII=false when user declines', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'no')
        ->assertExitCode(0);

    expect((string) file_get_contents($this->envPath))
        ->toContain('SENTRY_SEND_DEFAULT_PII=false');
});

it('writes 5 breadcrumb env keys with sensible defaults when absent', function (): void {
    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $env = (string) file_get_contents($this->envPath);

    expect($env)->toContain('SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED=true')
        ->and($env)->toContain('SENTRY_BREADCRUMBS_SQL_BINDINGS_ENABLED=false')
        ->and($env)->toContain('SENTRY_BREADCRUMBS_CACHE_ENABLED=true')
        ->and($env)->toContain('SENTRY_BREADCRUMBS_HTTP_CLIENT_REQUESTS_ENABLED=true')
        ->and($env)->toContain('SENTRY_BREADCRUMBS_REDIS_COMMANDS_ENABLED=true');
});

it('preserves existing breadcrumb keys instead of overwriting them', function (): void {
    file_put_contents(
        $this->envPath,
        "APP_NAME=Testing\nSENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED=false\nSENTRY_BREADCRUMBS_CACHE_ENABLED=false\n"
    );

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $env = (string) file_get_contents($this->envPath);

    expect($env)->toContain('SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED=false')
        ->and($env)->toContain('SENTRY_BREADCRUMBS_CACHE_ENABLED=false')
        ->and(substr_count($env, 'SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED='))->toBe(1)
        ->and(substr_count($env, 'SENTRY_BREADCRUMBS_CACHE_ENABLED='))->toBe(1)
        ->and($env)->toContain('SENTRY_BREADCRUMBS_HTTP_CLIENT_REQUESTS_ENABLED=true');
});

it('does not write PII or breadcrumb keys in dry-run mode', function (): void {
    $envBefore = (string) file_get_contents($this->envPath);

    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--dry-run' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Would set in .env: SENTRY_SEND_DEFAULT_PII=true')
        ->expectsOutputToContain('Would set in .env (if absent): SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED')
        ->assertExitCode(0);

    expect(file_get_contents($this->envPath))->toBe($envBefore);
});

it('prints the initWatchtower() snippet and @watchtowerUser directive when Vite is present', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain("import { initWatchtower } from './vendor/watchtower.js';")
        ->expectsOutputToContain('initWatchtower();')
        ->expectsOutputToContain('@watchtowerUser')
        ->assertExitCode(0);

    expect(is_file(resource_path('js/vendor/watchtower.js')))->toBeTrue()
        ->and(is_file(resource_path('js/vendor/noise.js')))->toBeTrue();
});

it('suggests the package-manager-specific install command for @sentry/browser', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");
    file_put_contents(base_path('package.json'), '{}');
    file_put_contents(base_path('pnpm-lock.yaml'), '');

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Install the browser SDK')
        ->expectsOutputToContain('pnpm add @sentry/browser')
        ->assertExitCode(0);

    @unlink(base_path('package.json'));
    @unlink(base_path('pnpm-lock.yaml'));
});

it('suggests bun add when bun.lockb is present', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");
    file_put_contents(base_path('package.json'), '{}');
    file_put_contents(base_path('bun.lockb'), '');

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('bun add @sentry/browser')
        ->assertExitCode(0);

    @unlink(base_path('package.json'));
    @unlink(base_path('bun.lockb'));
});

it('skips the install hint when @sentry/browser is already a declared dependency', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");
    file_put_contents(base_path('package.json'), json_encode([
        'dependencies' => ['@sentry/browser' => '^9.0.0'],
    ]));
    file_put_contents(base_path('package-lock.json'), '{}');

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('@sentry/browser is already in package.json')
        ->doesntExpectOutputToContain('Install the browser SDK')
        ->assertExitCode(0);

    @unlink(base_path('package.json'));
    @unlink(base_path('package-lock.json'));
});

it('writes VITE_SENTRY_ENVIRONMENT with an unescaped dotenv reference', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->assertExitCode(0);

    $env = (string) file_get_contents($this->envPath);

    expect($env)->toContain('VITE_SENTRY_ENVIRONMENT="${APP_ENV}"')
        ->and($env)->not->toContain('\\${APP_ENV}');
});

it('lists detected Vite entries when laravel({ input: [...] }) is parseable', function (): void {
    file_put_contents(base_path('vite.config.js'), <<<'JS'
        export default {
            plugins: [
                laravel({ input: ['resources/js/app.js', 'resources/css/app.css'] }),
            ],
        };
        JS);

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Detected Vite entries (1)')
        ->expectsOutputToContain('resources/js/app.js')
        ->assertExitCode(0);
});

it('lists detected Blade layouts containing <head>', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    @mkdir(resource_path('views/components/layouts'), 0777, true);
    file_put_contents(
        resource_path('views/components/layouts/app.blade.php'),
        '<html><head></head><body>{{ $slot }}</body></html>'
    );

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Detected Blade layouts (1)')
        ->expectsOutputToContain('resources/views/components/layouts/app.blade.php')
        ->assertExitCode(0);

    @unlink(resource_path('views/components/layouts/app.blade.php'));
    @rmdir(resource_path('views/components/layouts'));
    @rmdir(resource_path('views/components'));
    @rmdir(resource_path('views'));
});

it('--patch-js injects the Sentry init block into detected entries', function (): void {
    file_put_contents(base_path('vite.config.js'), <<<'JS'
        export default {
            plugins: [
                laravel({ input: ['resources/js/app.js'] }),
            ],
        };
        JS);

    @mkdir(resource_path('js'), 0777, true);
    file_put_contents(resource_path('js/app.js'), "console.log('hi');\n");

    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--patch-js' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('resources/js/app.js (patched)')
        ->assertExitCode(0);

    $contents = (string) file_get_contents(resource_path('js/app.js'));

    expect($contents)->toContain('// watchtower:sentry-init')
        ->and($contents)->toContain('initWatchtower();')
        ->and($contents)->toEndWith("console.log('hi');\n");

    @unlink(resource_path('js/app.js'));
});

it('--patch-views injects the meta tags into detected layouts', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    @mkdir(resource_path('views/components/layouts'), 0777, true);
    file_put_contents(
        resource_path('views/components/layouts/app.blade.php'),
        "<html>\n<head>\n    <title>App</title>\n</head>\n<body>{{ \$slot }}</body>\n</html>\n"
    );

    $this->artisan('watchtower:install', [
        '--dsn' => 'http://abc@watchtower.test/42',
        '--patch-views' => true,
    ])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('app.blade.php (patched)')
        ->assertExitCode(0);

    $contents = (string) file_get_contents(resource_path('views/components/layouts/app.blade.php'));

    expect($contents)->toContain('{{-- watchtower:user-meta --}}')
        ->and($contents)->toContain('@watchtowerUser');

    @unlink(resource_path('views/components/layouts/app.blade.php'));
    @rmdir(resource_path('views/components/layouts'));
    @rmdir(resource_path('views/components'));
    @rmdir(resource_path('views'));
});

it('prints a Filament render-hook block when a panel provider exists', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    @mkdir(base_path('app/Providers/Filament'), 0777, true);
    file_put_contents(base_path('app/Providers/Filament/AdminPanelProvider.php'), "<?php\n");

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42'])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'yes')
        ->expectsOutputToContain('Detected Filament panel providers (1)')
        ->expectsOutputToContain('AdminPanelProvider.php')
        ->expectsOutputToContain('renderHook(')
        ->assertExitCode(0);

    @unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    @rmdir(base_path('app/Providers/Filament'));
    @rmdir(base_path('app/Providers'));
    @rmdir(base_path('app'));
});

it('writes the replay rate keys switched off, and keeps values already set', function (): void {
    file_put_contents($this->envPath, "APP_NAME=Testing\nWATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE=1.0\n");

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42', '--no-mcp' => true])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'no')
        ->assertExitCode(0);

    $env = (string) file_get_contents($this->envPath);

    expect($env)->toContain('WATCHTOWER_REPLAY_SESSION_SAMPLE_RATE=0')
        ->and($env)->toContain('WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE=1.0')
        ->and(substr_count($env, 'WATCHTOWER_REPLAY_ON_ERROR_SAMPLE_RATE='))->toBe(1);
});

it('publishes the replay modules with the browser helper', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    $this->artisan('watchtower:install', ['--dsn' => 'http://abc@watchtower.test/42', '--no-mcp' => true])
        ->expectsConfirmation(InstallCommand::PII_CONFIRM_QUESTION, 'no')
        ->assertExitCode(0);

    foreach (['watchtower.js', 'replay-config.js', 'replay-integration.js', 'replay-link.js'] as $file) {
        expect(resource_path("js/vendor/{$file}"))->toBeFile();
    }
});
