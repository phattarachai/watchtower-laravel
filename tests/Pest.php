<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Phattarachai\WatchtowerLaravel\Server\Models\AlertRule;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\IssueGroup;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;
use Phattarachai\WatchtowerLaravel\Tests\Fixtures\WtUser;
use Phattarachai\WatchtowerLaravel\Tests\LegacyConfigTestCase;
use Phattarachai\WatchtowerLaravel\Tests\RelayWithoutInertiaTestCase;
use Phattarachai\WatchtowerLaravel\Tests\SelfCaptureLoopbackTestCase;
use Phattarachai\WatchtowerLaravel\Tests\SelfCaptureTestCase;
use Phattarachai\WatchtowerLaravel\Tests\SentryHooksTestCase;
use Phattarachai\WatchtowerLaravel\Tests\ServerTestCase;
use Phattarachai\WatchtowerLaravel\Tests\Support\SentryEnvelope;
use Phattarachai\WatchtowerLaravel\Tests\TestCase;
use Phattarachai\WatchtowerLaravel\Tests\UiTestCase;
use Phattarachai\WatchtowerLaravel\Tests\WithoutInertiaTestCase;

uses(TestCase::class)->in('Feature', 'Unit');
uses(ServerTestCase::class, RefreshDatabase::class)->in('Server');
uses(UiTestCase::class, RefreshDatabase::class)->in('Ui');
uses(SelfCaptureTestCase::class, RefreshDatabase::class)->in('SelfCapture');
uses(SelfCaptureLoopbackTestCase::class, RefreshDatabase::class)->in('SelfCaptureLoopback');
uses(WithoutInertiaTestCase::class, RefreshDatabase::class)->in('WithoutInertia');
uses(RelayWithoutInertiaTestCase::class)->in('RelayWithoutInertia');
uses(LegacyConfigTestCase::class)->in('LegacyConfig');
uses(SentryHooksTestCase::class)->in('SentryHooks');

/**
 * @param  array<string, mixed>  $attributes
 */
function makeWatchtowerProject(array $attributes = []): Project
{
    return Project::create(array_replace([
        'name' => 'Embedded App',
        'slug' => 'embedded-app-'.Str::random(6),
        'platform' => 'laravel',
        'public_key' => Project::newPublicKey(),
        'is_active' => true,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function makeWatchtowerGroup(Project $project, array $attributes = []): IssueGroup
{
    return IssueGroup::create(array_replace([
        'project_id' => $project->getKey(),
        'fingerprint' => substr(md5(Str::random(12)), 0, 32),
        'title' => 'RuntimeException: Something exploded',
        'platform' => 'php',
        'level' => 'error',
        'status' => IssueGroup::STATUS_UNRESOLVED,
        'first_seen_at' => now()->subDay(),
        'last_seen_at' => now(),
        'event_count' => 1,
        'user_count' => 1,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $payloadOverrides
 */
function makeWatchtowerEvent(IssueGroup $group, array $attributes = [], array $payloadOverrides = []): Event
{
    return Event::create(array_replace([
        'group_id' => $group->getKey(),
        'project_id' => $group->project_id,
        'environment' => 'production',
        'release' => '1.0.0',
        'received_at' => now(),
        'level' => 'error',
        'sdk_name' => 'sentry.php.laravel',
        'payload' => SentryEnvelope::eventPayload($payloadOverrides),
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function makeWatchtowerRule(Project $project, array $attributes = []): AlertRule
{
    return AlertRule::create(array_replace([
        'project_id' => $project->getKey(),
        'name' => 'All new issues',
        'type' => 'new_issue',
        'environment' => null,
        'min_level' => 'error',
        'cooldown_seconds' => 900,
        'targets' => ['emails' => ['ops@example.test']],
        'is_active' => true,
    ], $attributes));
}

/** A signed-in user the UI gate accepts. */
function wtUser(): WtUser
{
    return WtUser::query()->firstOrCreate(
        ['email' => 'ops@example.test'],
        ['name' => 'Ops User', 'password' => bcrypt('secret')],
    );
}

/**
 * A replay row plus `$segments` zlib segment objects on the replay disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeWatchtowerReplay(Project $project, array $attributes = [], int $segments = 1): Replay
{
    $replay = Replay::create(array_replace([
        'id' => (string) Replay::uuid(bin2hex(random_bytes(16))),
        'project_id' => $project->getKey(),
        'replay_type' => 'buffer',
        'started_at' => now()->subMinutes(5),
        'last_segment_at' => now()->subMinutes(4),
        'recording_started_at' => now()->subMinutes(5),
        'recording_ended_at' => now()->subMinutes(4),
        'segment_count' => $segments,
        'bytes' => 0,
        'urls' => ['https://shop.example.com/cart?token=abc'],
        'error_ids' => [],
        'environment' => 'production',
        'user' => ['id' => '42', 'email' => 'buyer@example.test'],
        'request_url' => 'https://shop.example.com/cart?token=abc',
        'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36',
    ], $attributes));

    for ($segment = 0; $segment < $segments; $segment++) {
        $body = (string) zlib_encode('[{"type":4,"data":{"href":"https://shop.example.com/cart","width":1280,"height":720},"timestamp":1794903627800}]', ZLIB_ENCODING_DEFLATE);
        Storage::disk(config('watchtower.server.replay.disk'))->put($replay->segmentPath($segment), $body);
        ReplaySegment::create(['replay_id' => $replay->id, 'segment_id' => $segment, 'encoding' => 'zlib', 'bytes' => strlen($body)]);
    }

    return $replay;
}

function replayFixture(string $name): string
{
    return (string) file_get_contents(__DIR__."/Fixtures/replay/{$name}.envelope");
}

/**
 * @param  array<string, mixed>  $header
 */
function withEnvelopeHeader(string $envelope, array $header): string
{
    [$first, $rest] = explode("\n", $envelope, 2);

    return json_encode([...json_decode($first, true), ...$header], JSON_THROW_ON_ERROR)."\n".$rest;
}
