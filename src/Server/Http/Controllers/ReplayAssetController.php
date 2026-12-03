<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Http\Controllers;

use Illuminate\Routing\Controller;
use Phattarachai\WatchtowerLaravel\Server\Models\ReplaySegment;
use Phattarachai\WatchtowerLaravel\Server\Replays\ReplayStorage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bytes the replay player fetches: stored segments, streamed as received with
 * their encoding in a header (the browser inflates them), and the vendored
 * rrweb-player build, so a host needs no npm package to play a replay.
 */
final class ReplayAssetController extends Controller
{
    /** @var array<string, string> */
    private const array PLAYER_FILES = [
        'rrweb-player.min.js' => 'text/javascript; charset=utf-8',
        'rrweb-player.min.css' => 'text/css; charset=utf-8',
    ];

    public function segment(string $replay, int $segment): Response
    {
        $found = UiController::findReplay($replay);

        $stored = ReplaySegment::query()
            ->where('replay_id', $found->id)
            ->where('segment_id', $segment)
            ->firstOrFail();

        $disk = ReplayStorage::disk();
        $path = $found->segmentPath($segment);

        abort_unless($disk->exists($path), 404);

        return response((string) $disk->get($path), 200, [
            'Content-Type' => 'application/octet-stream',
            'X-Replay-Encoding' => $stored->encoding->value,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function player(string $file): BinaryFileResponse
    {
        abort_unless(isset(self::PLAYER_FILES[$file]), 404);

        return response()->file(__DIR__.'/../../../../resources/dist/rrweb-player/'.$file, [
            'Content-Type' => self::PLAYER_FILES[$file],
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }
}
