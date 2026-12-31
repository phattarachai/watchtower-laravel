<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Phattarachai\WatchtowerLaravel\Server\Http\Middleware\ReadTokenAuth;
use Phattarachai\WatchtowerLaravel\Server\Models\IssueGroup;
use Phattarachai\WatchtowerLaravel\Server\Models\ReadToken;
use Phattarachai\WatchtowerLaravel\Server\Support\FixCandidates;

class FixCandidateController
{
    private const int DEFAULT_SINCE_HOURS = 24;

    private const int MAX_SINCE_HOURS = 168;

    public function __invoke(Request $request, FixCandidates $candidates): JsonResponse
    {
        $token = $request->attributes->get(ReadTokenAuth::ATTRIBUTE);
        abort_unless($token instanceof ReadToken, 401);

        $hours = min(self::MAX_SINCE_HOURS, max(1, $request->integer('since_hours', self::DEFAULT_SINCE_HOURS)));

        return new JsonResponse([
            'data' => $candidates->since(now()->subHours($hours), $token->project_ids)
                ->map(fn (IssueGroup $group): array => $candidates->payload($group))
                ->values(),
        ]);
    }
}
