<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Phattarachai\WatchtowerLaravel\Server\Models\Project;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    config()->set('watchtower.server.replay.disk', 'replays');
    config()->set('watchtower.server.replay.path', 'replays');
    Storage::fake('replays');
});

function ingestReplayFixtures(Project $project, string ...$fixtures): void
{
    foreach ($fixtures as $fixture) {
        test()->call('POST', "/watchtower/api/{$project->id}/envelope", server: [
            'HTTP_X_SENTRY_AUTH' => "Sentry sentry_version=7, sentry_key={$project->public_key}, sentry_client=sentry.javascript.browser/11.1.0",
        ], content: replayFixture($fixture))->assertOk();
    }
}

it('plays a stored buffer replay and a session replay from their own pages', function (): void {
    $project = makeWatchtowerProject(['replays_enabled' => true]);
    ingestReplayFixtures($project, 'error-in-buffer-mode', 'buffer-seg0', 'buffer-seg1', 'session-seg0', 'session-seg1');

    expect(Replay::query()->count())->toBe(2);

    foreach (Replay::all() as $replay) {
        $page = actingAs(wtUser())->get(route('watchtower.ui.replay', ['replay' => $replay->hexId()]));

        $page->assertOk()->assertInertia(fn ($inertia) => $inertia
            ->component('Watchtower')
            ->where('view', 'replay')
            ->where('replay.id', $replay->hexId())
            ->where('replay.type', $replay->replay_type)
            ->where('replay.error_count', $replay->replay_type === 'buffer' ? 1 : 0)
            ->has('player.segments', 2)
            ->where('player.missingSegments', [])
            ->has('tags'));

        $segments = $page->viewData('page')['props']['player']['segments'];

        foreach ($segments as $segment) {
            $bytes = actingAs(wtUser())->get($segment['url']);

            $bytes->assertOk()->assertHeader('X-Replay-Encoding', 'zlib');
            expect($bytes->getContent())->toBe(Storage::disk('replays')->get($replay->segmentPath($segment['id'])))
                ->and(json_decode((string) zlib_decode($bytes->getContent()), true))->toBeArray();
        }
    }
});

it('lists replays with their errors, newest activity first, filtered by type and user', function (): void {
    $project = makeWatchtowerProject(['replays_enabled' => true]);
    ingestReplayFixtures($project, 'error-in-buffer-mode', 'buffer-seg0', 'session-seg0');

    actingAs(wtUser())
        ->get(route('watchtower.ui.replays'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('view', 'replays')
            ->has('replays.data', 2)
            ->where('replays.data.0.id', '7252b797bb2040ecb481edff6926778a')
            ->where('replays.data.0.error_count', 1)
            ->where('replays.data.0.path', '/')
            ->where('replays.meta.total', 2));

    actingAs(wtUser())
        ->get(route('watchtower.ui.replays', ['type' => 'session']))
        ->assertInertia(fn ($page) => $page->has('replays.data', 1)->where('replays.data.0.type', 'session'));

    actingAs(wtUser())
        ->get(route('watchtower.ui.replays', ['user' => 'demo@example.test']))
        ->assertInertia(fn ($page) => $page->has('replays.data', 2));

    actingAs(wtUser())
        ->get(route('watchtower.ui.replays', ['user' => 'nobody@example.test']))
        ->assertInertia(fn ($page) => $page->has('replays.data', 0));
});

it('plays the linked replay on the issue page, opening before the error', function (): void {
    $project = makeWatchtowerProject(['replays_enabled' => true]);
    ingestReplayFixtures($project, 'error-in-buffer-mode', 'buffer-seg0', 'buffer-seg1');

    $replay = Replay::query()->sole();
    $group = $project->issueGroups()->sole();

    actingAs(wtUser())
        ->get(route('watchtower.ui.issue', ['group' => $group->getKey()]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('replay.id', $replay->hexId())
            ->where('replay.is_selected_event', true)
            ->has('replay.player.segments', 2)
            ->where('replay.player.startAtMs', fn (?int $offset): bool => $offset !== null && $offset >= 0)
            ->has('replay.player.errors', 1));
});

it('shows no replay on an issue whose replay was never stored', function (): void {
    $group = makeWatchtowerGroup(makeWatchtowerProject());
    makeWatchtowerEvent($group, ['replay_id' => (string) Replay::uuid(str_repeat('ab', 16))]);

    actingAs(wtUser())
        ->get(route('watchtower.ui.issue', ['group' => $group->getKey()]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('replay', null));
});

it('answers 404 for a missing segment object or an unknown replay', function (): void {
    $replay = makeWatchtowerReplay(makeWatchtowerProject(), segments: 1);
    Storage::disk('replays')->delete($replay->segmentPath(0));

    actingAs(wtUser())->get(route('watchtower.ui.replays.segment', ['replay' => $replay->hexId(), 'segment' => 0]))->assertNotFound();
    actingAs(wtUser())->get(route('watchtower.ui.replays.segment', ['replay' => $replay->hexId(), 'segment' => 7]))->assertNotFound();
    actingAs(wtUser())->get(route('watchtower.ui.replay', ['replay' => 'not-a-replay']))->assertNotFound();
    actingAs(wtUser())->get(route('watchtower.ui.replay', ['replay' => str_repeat('0', 32)]))->assertNotFound();

    expect(ReplaySegment::query()->count())->toBe(1);
});

it('reports a gap in the segments to the player', function (): void {
    $replay = makeWatchtowerReplay(makeWatchtowerProject(), segments: 3);
    ReplaySegment::query()->where('segment_id', 1)->delete();

    actingAs(wtUser())
        ->get(route('watchtower.ui.replay', ['replay' => $replay->hexId(), 't' => 1500]))
        ->assertInertia(fn ($page) => $page
            ->has('player.segments', 2)
            ->where('player.missingSegments', [1])
            ->where('player.startAtMs', 1500));
});

it('serves the vendored player build and nothing else from its folder', function (): void {
    actingAs(wtUser())->get(route('watchtower.ui.replays.player', ['file' => 'rrweb-player.min.js']))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
    actingAs(wtUser())->get(route('watchtower.ui.replays.player', ['file' => 'rrweb-player.min.css']))->assertOk();
    actingAs(wtUser())->get(route('watchtower.ui.replays.player', ['file' => 'LICENSE']))->assertNotFound();
    actingAs(wtUser())->get('/watchtower/replay-player/..%2F..%2Fcomposer.json')->assertNotFound();
});

it('keeps replays, their bytes and the player behind the UI gate', function (): void {
    $replay = makeWatchtowerReplay(makeWatchtowerProject(), segments: 1);

    get(route('watchtower.ui.replays'))->assertRedirect('/login');
    get(route('watchtower.ui.replay', ['replay' => $replay->hexId()]))->assertRedirect('/login');
    get(route('watchtower.ui.replays.segment', ['replay' => $replay->hexId(), 'segment' => 0]))->assertRedirect('/login');
});

it('switches a project replay on from the settings screen', function (): void {
    $project = makeWatchtowerProject();

    actingAs(wtUser())
        ->patchJson(route('watchtower.ui.projects.update', ['project' => $project->getKey()]), [
            'name' => $project->name,
            'is_active' => true,
            'replays_enabled' => true,
        ])
        ->assertOk()
        ->assertJsonPath('project.replays_enabled', true);

    expect($project->refresh()->replays_enabled)->toBeTrue();

    actingAs(wtUser())
        ->patchJson(route('watchtower.ui.projects.update', ['project' => $project->getKey()]), ['name' => 'Renamed', 'is_active' => true])
        ->assertOk();

    expect($project->refresh()->replays_enabled)->toBeTrue();
});
