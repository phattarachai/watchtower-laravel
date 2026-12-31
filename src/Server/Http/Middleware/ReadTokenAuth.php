<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Phattarachai\WatchtowerLaravel\Server\Models\ReadToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read tokens come in the Authorization header only: a query string ends up in
 * access logs. DSN keys and MCP tokens are never accepted here.
 */
class ReadTokenAuth
{
    public const string ATTRIBUTE = 'watchtower_read_token';

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = (string) $request->bearerToken();
        $token = $bearer === '' ? null : ReadToken::findValid($bearer);

        if ($token === null) {
            return response()->json(['error' => 'invalid_read_token'], 401);
        }

        $token->recordUse($request->ip());
        $request->attributes->set(self::ATTRIBUTE, $token);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
