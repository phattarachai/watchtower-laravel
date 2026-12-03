<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Phattarachai\WatchtowerCore\Replay\ReplayEncoding;
use Phattarachai\WatchtowerCore\Replay\ReplayRecording;
use Phattarachai\WatchtowerCore\Replay\ReplayType;
use Phattarachai\WatchtowerCore\Sentry\EnvelopeParser;
use Phattarachai\WatchtowerLaravel\Replay\ReplayContext;
use Phattarachai\WatchtowerLaravel\Replay\ReplayMode;
use Phattarachai\WatchtowerLaravel\Server\Ingest\IngestThrottle;
use Phattarachai\WatchtowerLaravel\Server\Models\Event;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;
use Phattarachai\WatchtowerLaravel\Watchtower;

beforeEach(function (): void {
    config()->set('watchtower.server.replay.disk', 'replays');
    config()->set('watchtower.server.replay.path', 'replays');
    Storage::fake('replays');
    Watchtower::flushRecordReplaysWhen();

    $this->project = makeWatchtowerProject(['replays_enabled' => true]);
});

afterEach(function (): void {
    Watchtower::flushRecordReplaysWhen();
});

function sendReplay(Project $project, string $fixture): TestResponse
{
    return test()->call('POST', "/watchtower/api/{$project->id}/envelope", server: [
        'HTTP_X_SENTRY_AUTH' => "Sentry sentry_version=7, sentry_key={$project->public_key}, sentry_client=sentry.javascript.browser/11.1.0",
    ], content: replayFixture($fixture));
}

function recordingBodyOf(string $fixture): string
{
    $items = (new EnvelopeParser)->parse(replayFixture($fixture))['items'];

    return (string) ReplayRecording::fromPayload($items[1]->payload)?->body;
}

it('stores a stock-SDK session replay verbatim on the configured disk', function (): void {
    foreach (['session-seg0', 'session-seg1'] as $fixture) {
        sendReplay($this->project, $fixture)->assertOk();
    }

    $replay = Replay::query()->sole();

    expect($replay->id)->toBe('c37e209e-c7e5-4a26-9e30-3bcae94e043b')
        ->and($replay->hexId())->toBe('c37e209ec7e54a269e303bcae94e043b')
        ->and($replay->project_id)->toBe($this->project->id)
        ->and($replay->replay_type)->toBe('session')
        ->and($replay->segment_count)->toBe(2)
        ->and($replay->urls)->toBe(['http://localhost:8765/'])
        ->and($replay->user)->toBe(['id' => '42', 'email' => 'demo@example.test'])
        ->and($replay->durationSeconds())->toBeGreaterThan(0)
        ->and(ReplaySegment::query()->pluck('encoding')->unique()->all())->toBe([ReplayEncoding::Zlib]);

    expect($replay->segmentPath(0))->toStartWith("replays/{$this->project->id}/")
        ->and(Storage::disk('replays')->get($replay->segmentPath(0)))->toBe(recordingBodyOf('session-seg0'))
        ->and(Storage::disk('replays')->get($replay->segmentPath(1)))->toBe(recordingBodyOf('session-seg1'));
});

it('stores a stock-SDK buffer replay and links the error that flushed it', function (): void {
    sendReplay($this->project, 'error-in-buffer-mode')->assertOk();
    sendReplay($this->project, 'buffer-seg0')->assertOk();
    sendReplay($this->project, 'buffer-seg1')->assertOk();

    $replay = Replay::query()->sole();
    $event = Event::query()->sole();

    expect($replay->replay_type)->toBe('buffer')
        ->and($replay->segment_count)->toBe(2)
        ->and($replay->error_ids)->toBe(['60086d7afd0c4068853d183a651d5675'])
        ->and($event->replay_id)->toBe($replay->id)
        ->and($event->replay?->is($replay))->toBeTrue();

    Storage::disk('replays')->assertExists([$replay->segmentPath(0), $replay->segmentPath(1)]);
});

it('stores a re-sent segment once', function (): void {
    foreach (['session-seg0', 'session-seg1', 'session-seg1'] as $fixture) {
        sendReplay($this->project, $fixture)->assertOk();
    }

    $replay = Replay::query()->sole();

    expect($replay->segment_count)->toBe(2)
        ->and(Storage::disk('replays')->files($replay->storageDirectory()))->toHaveCount(2);
});

it('turns replays away for an hour while the project switch is off', function (): void {
    $this->project->update(['replays_enabled' => false]);

    $response = sendReplay($this->project, 'buffer-seg0');

    $response->assertStatus(429)->assertJsonFragment(['error' => 'replays_disabled']);
    expect($response->headers->get('X-Sentry-Rate-Limits'))->toBe('3600:replay:project')
        ->and(Replay::query()->count())->toBe(0)
        ->and(Storage::disk('replays')->allFiles())->toBe([]);
});

it('never spends the error budget on replay segments, nor the replay budget on errors', function (): void {
    config()->set('watchtower.server.rate_limit_per_min', 1);

    foreach (['session-seg0', 'session-seg1', 'session-seg3-with-error-id'] as $fixture) {
        sendReplay($this->project, $fixture)->assertOk();
    }

    expect(RateLimiter::attempts(IngestThrottle::projectKey($this->project->id)))->toBe(0);

    sendReplay($this->project, 'error-in-session-mode')->assertOk();
    expect(Event::query()->count())->toBe(1);
});

it('answers 429 naming the replay category once the replay budget is spent', function (): void {
    config()->set('watchtower.server.replay.rate_limit_per_min', 1);

    sendReplay($this->project, 'session-seg0')->assertOk();
    $response = sendReplay($this->project, 'session-seg1');

    expect($response->status())->toBe(429)
        ->and($response->headers->get('X-Sentry-Rate-Limits'))->toBe('60:replay:project');
});

it('ends a replay that goes over a cap with 413', function (array $caps, string $reason): void {
    config()->set($caps);

    sendReplay($this->project, 'session-seg1')->assertOk();
    sendReplay($this->project, 'session-seg0')->assertStatus(413);

    $replay = Replay::query()->sole();

    expect($replay->truncated_reason)->toBe($reason)
        ->and($replay->segment_count)->toBe(1);
})->with([
    'segment size' => [['watchtower.server.replay.max_segment_bytes' => 1_000], 'segment_bytes'],
    'segment count' => [['watchtower.server.replay.max_segments' => 1], 'segment_count'],
    'replay size' => [['watchtower.server.replay.max_replay_bytes' => 1_500], 'replay_bytes'],
]);

it('accepts a replay segment larger than the error payload cap', function (): void {
    config()->set('watchtower.server.max_payload_bytes', 1_000);

    sendReplay($this->project, 'session-seg0')->assertOk();
});

it('refuses a replay id another project owns', function (): void {
    $other = makeWatchtowerProject(['replays_enabled' => true]);

    sendReplay($other, 'session-seg0')->assertOk();
    sendReplay($this->project, 'session-seg1')->assertStatus(400);

    expect(Replay::query()->sole()->project_id)->toBe($other->id);
});

it('rejects a malformed replay item', function (): void {
    $body = withEnvelopeHeader("{}\n{\"type\":\"replay_event\"}\n{\"type\":\"replay_event\",\"replay_id\":\"nope\"}\n", []);

    test()->call('POST', "/watchtower/api/{$this->project->id}/envelope", server: [
        'HTTP_X_SENTRY_AUTH' => "Sentry sentry_version=7, sentry_key={$this->project->public_key}",
    ], content: $body)->assertStatus(400);
});

it('answers 503 and keeps no row when the disk refuses the write', function (): void {
    Storage::set('replays', Mockery::mock(Storage::disk('replays'))->shouldReceive('put')->andThrow(new RuntimeException('bucket gone'))->getMock());

    sendReplay($this->project, 'session-seg0')->assertStatus(503)->assertJsonFragment(['error' => 'replay_storage_unavailable']);

    expect(Replay::query()->count())->toBe(0)
        ->and(ReplaySegment::query()->count())->toBe(0);
});

it('accepts a replay segment through the browser tunnel', function (): void {
    $this->call('POST', '/api/watchtower-relay', content: withEnvelopeHeader(replayFixture('session-seg0'), [
        'dsn' => $this->project->buildDsn('https://app.test'),
    ]))->assertOk();

    expect(Replay::query()->count())->toBe(1);
});

it('hands the callback the segment it is deciding on', function (): void {
    $seen = [];
    Watchtower::recordReplaysWhen(function (Request $request, ?ReplayContext $replay) use (&$seen): bool {
        $seen[] = $replay;

        return true;
    });

    sendReplay($this->project, 'buffer-seg0')->assertOk();

    expect($seen)->toHaveCount(1)
        ->and($seen[0]->project->is($this->project))->toBeTrue()
        ->and($seen[0]->type)->toBe(ReplayType::Buffer)
        ->and($seen[0]->segmentId)->toBe(0)
        ->and($seen[0]->replayId)->toBe('7252b797bb2040ecb481edff6926778a')
        ->and($seen[0]->urls)->toBe(['http://localhost:8765/?mode=buffer']);
});

it('records only on-error replays when the callback answers buffer', function (): void {
    Watchtower::recordReplaysWhen(fn (): ReplayMode => ReplayMode::Buffer);

    sendReplay($this->project, 'buffer-seg0')->assertOk();
    $session = sendReplay($this->project, 'session-seg0');

    $session->assertStatus(403)->assertJsonFragment(['error' => 'replay_mode_refused']);
    expect($session->headers->has('X-Sentry-Rate-Limits'))->toBeFalse()
        ->and(Replay::query()->pluck('replay_type')->all())->toBe(['buffer']);
});

it('records both kinds when the callback answers session', function (): void {
    Watchtower::recordReplaysWhen(fn (): string => 'session');

    sendReplay($this->project, 'buffer-seg0')->assertOk();
    sendReplay($this->project, 'session-seg0')->assertOk();

    expect(Replay::query()->count())->toBe(2);
});

it('stops a running replay once the callback answers off', function (): void {
    $flag = true;
    Watchtower::recordReplaysWhen(function () use (&$flag): bool {
        return $flag;
    });

    sendReplay($this->project, 'session-seg0')->assertOk();
    $flag = false;
    $response = sendReplay($this->project, 'session-seg1');

    $response->assertStatus(429)->assertJsonFragment(['error' => 'replay_not_recorded']);
    expect($response->headers->get('X-Sentry-Rate-Limits'))->toBe('3600:replay:project')
        ->and(Replay::query()->sole()->segment_count)->toBe(1);
});
