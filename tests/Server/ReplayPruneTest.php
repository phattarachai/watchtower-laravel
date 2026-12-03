<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;

beforeEach(function (): void {
    config()->set('watchtower.server.replay.disk', 'replays');
    config()->set('watchtower.server.replay.path', 'replays');
    config()->set('watchtower.server.replay.retention_days', 30);
    Storage::fake('replays');
});

it('deletes an expired replay together with its objects and keeps a recent one', function (): void {
    $project = makeWatchtowerProject();
    $stale = makeWatchtowerReplay($project, ['started_at' => now()->subDays(40), 'last_segment_at' => now()->subDays(40)], segments: 2);
    $fresh = makeWatchtowerReplay($project, segments: 1);

    $this->artisan('watchtower:prune')
        ->expectsOutputToContain('Replays past retention: 1 deleted.')
        ->assertExitCode(0);

    expect(Replay::query()->pluck('id')->all())->toBe([$fresh->id])
        ->and(ReplaySegment::query()->where('replay_id', $stale->id)->count())->toBe(0)
        ->and(Storage::disk('replays')->allFiles($stale->storageDirectory()))->toBe([])
        ->and(Storage::disk('replays')->allFiles($fresh->storageDirectory()))->toHaveCount(1);
});

it('keeps the row of a replay whose objects could not be deleted', function (): void {
    $stale = makeWatchtowerReplay(makeWatchtowerProject(), ['started_at' => now()->subDays(40), 'last_segment_at' => now()->subDays(40)]);
    Storage::set('replays', Mockery::mock(Storage::disk('replays'))->shouldReceive('deleteDirectory')->andThrow(new RuntimeException('bucket down'))->getMock());

    $this->artisan('watchtower:prune')
        ->expectsOutputToContain('0 deleted, 1 kept')
        ->assertExitCode(0);

    expect(Replay::query()->whereKey($stale->id)->exists())->toBeTrue();
});

it('keeps replays forever when their retention is 0', function (): void {
    config()->set('watchtower.server.replay.retention_days', 0);
    makeWatchtowerReplay(makeWatchtowerProject(), ['last_segment_at' => now()->subYears(2)]);

    $this->artisan('watchtower:prune')->assertExitCode(0);

    expect(Replay::query()->count())->toBe(1);
});
