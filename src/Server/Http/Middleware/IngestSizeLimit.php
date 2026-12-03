<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Phattarachai\WatchtowerLaravel\Support\ReplayEnvelope;
use Symfony\Component\HttpFoundation\Response;

class IngestSizeLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $cap = (int) config('watchtower.server.max_payload_bytes', 1_048_576);

        // A replay segment (a full DOM snapshot) is routinely past the error
        // cap; StoreReplaySegment applies the replay caps to it.
        if (config('watchtower.mode', 'relay') === 'standalone' && ReplayEnvelope::leadsWithReplay($request->getContent())) {
            $cap = max($cap, (int) config('watchtower.server.replay.max_segment_bytes', 5 * 1_048_576));
        }
        $declared = (int) $request->header('Content-Length', '0');
        $actual = strlen($request->getContent());

        if (max($declared, $actual) > $cap) {
            return response()->json(['error' => 'payload_too_large', 'limit_bytes' => $cap], 413);
        }

        return $next($request);
    }
}
