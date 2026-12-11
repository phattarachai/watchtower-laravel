<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Redis;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Support\ClaudeMcpConfig;
use Phattarachai\WatchtowerLaravel\Support\EmbeddedUiPatcher;
use Sentry\Laravel\ServiceProvider as SentryServiceProvider;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;

beforeEach(function (): void {
    @mkdir(resource_path('css'), 0777, true);
    @mkdir(resource_path('js/pages'), 0777, true);
});

afterEach(function (): void {
    @unlink(base_path('vite.config.js'));
    @unlink(resource_path('css/app.css'));
    @unlink(resource_path('css/watchtower.css'));
    @unlink(resource_path('js/pages/Watchtower.jsx'));
    @unlink(resource_path('js/pages/Watchtower.tsx'));
    @rmdir(resource_path('css'));
    @rmdir(resource_path('js/pages'));
    @rmdir(resource_path('js'));
});

function wireDoctorFixture(): void
{
    makeWatchtowerProject();

    file_put_contents(base_path('vite.config.js'), <<<'JS'
        export default {
            resolve: {
                alias: {
                    '@watchtower': './vendor/phattarachai/watchtower-laravel/resources/js/watchtower',
                },
            },
        };
        JS);

    file_put_contents(resource_path('css/watchtower.css'), EmbeddedUiPatcher::cssContents());

    file_put_contents(resource_path('js/pages/Watchtower.jsx'), "export default function Watchtower() {}\n");
}

it('passes on a fully wired standalone install', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('Watchtower looks correctly installed.')
        ->assertExitCode(0);
});

it('flags a missing Inertia page stub', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();
    @unlink(resource_path('js/pages/Watchtower.jsx'));

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('vendor:publish --tag=watchtower-inertia')
        ->assertExitCode(1);
});

it('names the stray .jsx page a pre-1.5.1 publish left beside the .tsx one', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();
    file_put_contents(resource_path('js/pages/Watchtower.tsx'), "export default function Watchtower() {}\n");

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('Watchtower.jsx is a stray copy')
        ->assertExitCode(0);
});

it('flags a missing @watchtower Vite alias', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();
    file_put_contents(base_path('vite.config.js'), "export default {};\n");

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('Add a resolve.alias entry for @watchtower')
        ->assertExitCode(1);
});

it('flags a Tailwind entry without prefix(tw)', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();
    file_put_contents(resource_path('css/watchtower.css'), EmbeddedUiPatcher::TAILWIND_SOURCE."\n");

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain("@import 'tailwindcss' prefix(tw) source(none);")
        ->assertExitCode(1);
});

it('flags an install with no active project', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    wireDoctorFixture();
    Project::query()->update(['is_active' => false]);

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('No active project.')
        ->assertExitCode(1);
});

it('passes the self-capture check when the in-process transport is bound', function (): void {
    wireDoctorFixture();
    config()->set('sentry.dsn', Project::query()->firstOrFail()->buildDsn('https://host.test'));
    $this->app->register(SentryServiceProvider::class);
    SentrySdk::setCurrentHub(app(HubInterface::class));

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('Watchtower looks correctly installed.')
        ->assertExitCode(0);
});

it('fails the self-capture check when no Sentry client is bound', function (): void {
    wireDoctorFixture();
    SentrySdk::setCurrentHub(new Hub);

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('No Sentry client is bound')
        ->assertExitCode(1);
});

it('rejects an unknown mode', function (): void {
    config()->set('watchtower.mode', 'sideways');

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('watchtower.mode is [sideways]')
        ->assertExitCode(1);
});

it('runs the relay checks in relay mode', function (): void {
    config()->set('watchtower.mode', 'relay');

    $this->artisan('watchtower:doctor')
        ->doesntExpectOutputToContain('Tables migrated')
        ->assertExitCode(0);
});

it('flags a missing DSN in relay mode', function (): void {
    config()->set('watchtower.mode', 'relay');
    config()->set('watchtower.dsn', null);

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('watchtower.dsn is missing or malformed')
        ->assertExitCode(1);
});

it('advises a dedicated queue when events share the default one', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    config()->set('watchtower.server.queue.connection', 'redis');
    wireDoctorFixture();

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('WATCHTOWER_QUEUE_NAME=watchtower')
        ->assertSuccessful();
});

it('fails when no Horizon supervisor consumes the Watchtower queue', function (): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    config()->set('watchtower.server.queue.connection', 'redis');
    config()->set('watchtower.server.queue.name', 'watchtower');
    config()->set('horizon', [
        'defaults' => ['app-supervisor-default' => ['connection' => 'redis', 'queue' => ['default']]],
        'environments' => ['testing' => ['app-supervisor-default' => []]],
    ]);
    wireDoctorFixture();

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('events would pile up unprocessed')
        ->assertFailed();
});

it('passes when a Horizon supervisor consumes the Watchtower queue', function (array $horizon): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    config()->set('watchtower.server.queue.connection', 'redis');
    config()->set('watchtower.server.queue.name', 'watchtower');
    config()->set('horizon', $horizon);
    wireDoctorFixture();

    $this->artisan('watchtower:doctor')->assertSuccessful();
})->with([
    'listed under defaults and the environment' => [[
        'defaults' => [
            'app-supervisor-default' => ['connection' => 'redis', 'queue' => ['default']],
            'app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower'], 'maxProcesses' => 1],
        ],
        'environments' => ['testing' => ['app-supervisor-default' => [], 'app-supervisor-watchtower' => []]],
    ]],
    'defined only under defaults' => [[
        'defaults' => ['app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower']]],
        'environments' => ['testing' => ['app-supervisor-default' => ['connection' => 'redis', 'queue' => ['default']]]],
    ]],
    'defined only under the environment' => [[
        'defaults' => ['app-supervisor-default' => ['connection' => 'redis', 'queue' => ['default']]],
        'environments' => ['testing' => ['app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower']]]],
    ]],
    'defined under the wildcard environment' => [[
        'defaults' => [],
        'environments' => [
            'production' => ['app-supervisor-default' => ['connection' => 'redis', 'queue' => ['default']]],
            '*' => ['app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower']]],
        ],
    ]],
]);

it('fails when the Watchtower supervisor does not run in this environment', function (array $horizon): void {
    config()->set('watchtower.server.self_capture', 'loopback');
    config()->set('watchtower.server.queue.connection', 'redis');
    config()->set('watchtower.server.queue.name', 'watchtower');
    config()->set('horizon', $horizon);
    wireDoctorFixture();

    $this->artisan('watchtower:doctor')
        ->expectsOutputToContain('events would pile up unprocessed')
        ->assertFailed();
})->with([
    'scaled to zero processes here' => [[
        'defaults' => ['app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower']]],
        'environments' => ['testing' => ['app-supervisor-watchtower' => ['maxProcesses' => 0]]],
    ]],
    'no environment matches, so Horizon deploys nothing' => [[
        'defaults' => ['app-supervisor-watchtower' => ['connection' => 'redis', 'queue' => ['watchtower']]],
        'environments' => ['production' => []],
    ]],
]);

function fakeRedisInfo(array $info): void
{
    $connection = Mockery::mock();
    $connection->shouldReceive('command')->with('info', ['memory'])->andReturn($info);
    Redis::shouldReceive('connection')->andReturn($connection);
}

function doctorOnRedisQueue(): void
{
    config()->set('watchtower.server.self_capture', 'loopback');
    config()->set('watchtower.server.queue.connection', 'redis');
    wireDoctorFixture();
}

it('warns when the queue Redis has no maxmemory', function (): void {
    doctorOnRedisQueue();
    fakeRedisInfo(['maxmemory' => '0', 'maxmemory_policy' => 'noeviction']);

    $this->artisan('watchtower:doctor')->expectsOutputToContain('maxmemory is unset')->assertSuccessful();
});

it('warns when the queue Redis evicts keys', function (): void {
    doctorOnRedisQueue();
    fakeRedisInfo(['Memory' => ['maxmemory' => '1073741824', 'maxmemory_policy' => 'allkeys-lru']]);

    $this->artisan('watchtower:doctor')->expectsOutputToContain('maxmemory-policy is [allkeys-lru]')->assertSuccessful();
});

it('reports a capped, non-evicting queue Redis', function (): void {
    doctorOnRedisQueue();
    fakeRedisInfo(['maxmemory' => '1073741824', 'maxmemory_policy' => 'noeviction']);

    $this->artisan('watchtower:doctor')->expectsOutputToContain('Capped at 1024 MB with noeviction')->assertSuccessful();
});

describe('Claude MCP advisory (relay mode)', function (): void {
    beforeEach(function (): void {
        config()->set('watchtower.mode', 'relay');
        $this->home = sys_get_temp_dir().'/wt-doctor-home-'.uniqid();
        @mkdir($this->home, 0777, true);
        $this->savedEnv = ['WATCHTOWER_TOKEN' => getenv('WATCHTOWER_TOKEN'), 'HOME' => getenv('HOME')];
        putenv('WATCHTOWER_TOKEN');
        putenv('HOME='.$this->home);
        $this->app->singleton(ClaudeMcpConfig::class, fn (): ClaudeMcpConfig => new class extends ClaudeMcpConfig
        {
            protected function keychainHasRelayToken(): bool
            {
                return false;
            }
        });
    });

    afterEach(function (): void {
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        @unlink(base_path('.mcp.json'));
        @unlink($this->home.'/.watchtower/token');
        @rmdir($this->home.'/.watchtower');
        @rmdir($this->home);
    });

    $mcp = fn (array $servers) => file_put_contents(base_path('.mcp.json'), json_encode(['mcpServers' => $servers]));
    $entry = fn (string $url) => ClaudeMcpConfig::relayEntry($url);
    $static = fn (string $url, string $auth = 'Bearer ${WATCHTOWER_TOKEN}') => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => $auth]];

    it('points at watchtower:install when .mcp.json has no watchtower entry', function (): void {
        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('No watchtower entry in .mcp.json. Re-run php artisan watchtower:install to write the headersHelper entry')
            ->assertExitCode(0);
    });

    it('warns that a static ${WATCHTOWER_TOKEN} header fails under cron and the desktop app', function () use ($mcp, $static): void {
        $mcp(['watchtower' => $static('http://watchtower.test/mcp/shop')]);

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('watchtower in .mcp.json sends a static Bearer ${WATCHTOWER_TOKEN} header, which goes out empty under cron and the Claude desktop app')
            ->assertExitCode(0);
    });

    it('flags an entry that commits a literal token', function () use ($mcp, $static): void {
        $mcp(['watchtower' => $static('http://watchtower.test/mcp/shop', 'Bearer abc123')]);

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('watchtower in .mcp.json has no headersHelper. Never commit a token')
            ->assertExitCode(0);
    });

    it('flags entries on another host than the DSN', function () use ($mcp, $entry): void {
        $mcp(['watchtower' => $entry('https://elsewhere.example/mcp/shop')]);

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('point at another host than the DSN (http://watchtower.test)')
            ->assertExitCode(0);
    });

    it('asks for a token when the entries are fine but none is stored', function () use ($mcp, $entry): void {
        $mcp(['watchtower' => $entry('http://watchtower.test/mcp/shop'), 'watchtower-demo' => $entry('http://watchtower.test/mcp/shop-demo')]);

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('watchtower → http://watchtower.test/mcp/shop, watchtower-demo → http://watchtower.test/mcp/shop-demo. No Watchtower token on this machine')
            ->assertExitCode(0);
    });

    it('passes a headersHelper entry when ~/.watchtower/token exists', function () use ($mcp, $entry): void {
        $mcp(['watchtower' => $entry('http://watchtower.test/mcp/shop')]);
        mkdir($this->home.'/.watchtower');
        file_put_contents($this->home.'/.watchtower/token', 'wt_pat_x');

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('watchtower → http://watchtower.test/mcp/shop.')
            ->doesntExpectOutputToContain('No Watchtower token')
            ->doesntExpectOutputToContain('static Bearer')
            ->assertExitCode(0);
    });

    it('accepts a token that only the Keychain holds', function () use ($mcp, $entry): void {
        $mcp(['watchtower' => $entry('http://watchtower.test/mcp/shop')]);
        $this->app->singleton(ClaudeMcpConfig::class, fn (): ClaudeMcpConfig => new class extends ClaudeMcpConfig
        {
            protected function keychainHasRelayToken(): bool
            {
                return true;
            }
        });

        $this->artisan('watchtower:doctor')
            ->expectsOutputToContain('watchtower → http://watchtower.test/mcp/shop.')
            ->doesntExpectOutputToContain('No Watchtower token')
            ->assertExitCode(0);
    });

    it('skips the check in production', function (): void {
        app()->detectEnvironment(fn (): string => 'production');

        $this->artisan('watchtower:doctor')
            ->doesntExpectOutputToContain('Claude MCP')
            ->assertExitCode(0);
    });
});
