<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Http\Controllers;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Phattarachai\WatchtowerLaravel\Jobs\ForwardEnvelope;
use Phattarachai\WatchtowerLaravel\Server\EnvelopeAccepter;
use Phattarachai\WatchtowerLaravel\Support\Dsn;
use Phattarachai\WatchtowerLaravel\Support\EnvelopeForwarder;
use Phattarachai\WatchtowerLaravel\Support\ReplayEnvelope;
use Phattarachai\WatchtowerLaravel\Watchtower;

class RelayController
{
    public const VERSION = Watchtower::VERSION;

    private const PASSTHROUGH_REQUEST_HEADERS = ['Content-Type', 'Content-Encoding'];

    private const PASSTHROUGH_RESPONSE_HEADERS = [
        'Content-Type',
        'X-Sentry-Rate-Limits',
        'X-Sentry-Rate-Limits-Remaining',
        'Retry-After',
    ];

    public function __invoke(Request $request): Response|JsonResponse
    {
        $mode = (string) config('watchtower.mode', 'relay');

        if ($mode === 'relay') {
            return $this->relay($request);
        }

        $local = $this->ingestLocally($request);

        if ($mode !== 'dual' || $local->getStatusCode() === 429) {
            return $local;
        }

        return $this->relay($request);
    }

    /**
     * Store the envelope in this app's own tables, authenticating off the DSN
     * the SDK embeds in the envelope header.
     */
    protected function ingestLocally(Request $request): JsonResponse
    {
        $accepter = app(EnvelopeAccepter::class);
        $envelope = $accepter->parse($accepter->body($request));
        $project = $accepter->projectFromEnvelope($envelope['header']);

        if ($project === null) {
            return new JsonResponse(['error' => 'project_not_found'], 404);
        }

        $eventId = $accepter->ingest($project, $envelope, $accepter->sdkNameFromEnvelope($envelope['header']));

        return $accepter->respond($project, $envelope, $eventId, $request);
    }

    protected function relay(Request $request): Response|JsonResponse
    {
        $relayPath = (string) config('watchtower.relay.path', '/api/watchtower-relay');
        $parsed = Dsn::parse(config('watchtower.dsn'), $relayPath);

        if ($parsed === null || $this->isThisApp($parsed)) {
            return new JsonResponse(['error' => 'watchtower_dsn_missing'], 503);
        }

        $body = $request->getContent();
        $upstream = Dsn::upstream($parsed, $this->envelopeDsn($body));
        $headers = $this->forwardedHeaders($request);
        $replay = ReplayEnvelope::isReplay($body, $request->header('Content-Encoding'));

        if ((bool) config('watchtower.relay.async', false) && ! $replay) {
            $job = new ForwardEnvelope($upstream, $body, $headers);
            $queue = config('watchtower.relay.queue');

            if ($queue !== null && $queue !== '') {
                $job->onQueue($queue);
            }

            dispatch($job);

            return new JsonResponse(['queued' => true], 202);
        }

        return $this->forwardSync($upstream, $body, $headers, gzip: ! $replay);
    }

    /**
     * In dual mode an unset WATCHTOWER_DSN falls back to SENTRY_LARAVEL_DSN,
     * this app's own project: forwarding there would store every event twice.
     *
     * @param  array{host: string, prefix: string}  $dsn
     */
    private function isThisApp(array $dsn): bool
    {
        return config('watchtower.mode', 'relay') === 'dual'
            && $dsn['prefix'] !== ''
            && $dsn['prefix'] === trim((string) config('watchtower.server.path', 'watchtower'), '/')
            && $dsn['host'] === parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    private function envelopeDsn(string $body): ?string
    {
        $header = json_decode(strtok($body, "\n") ?: '', associative: true);

        return is_array($header) && is_string($header['dsn'] ?? null) ? $header['dsn'] : null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function forwardSync(string $upstream, string $body, array $headers, bool $gzip = true): Response|JsonResponse
    {
        try {
            $response = app(EnvelopeForwarder::class)->forward($upstream, $body, $headers, gzip: $gzip);
        } catch (GuzzleException $e) {
            return new JsonResponse([
                'error' => 'upstream_unreachable',
                'message' => $e->getMessage(),
            ], 502);
        }

        $passthrough = [];

        foreach (self::PASSTHROUGH_RESPONSE_HEADERS as $name) {
            $value = $response->getHeaderLine($name);

            if ($value !== '') {
                $passthrough[$name] = $value;
            }
        }

        return new Response(
            (string) $response->getBody(),
            $response->getStatusCode(),
            $passthrough,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function forwardedHeaders(Request $request): array
    {
        $headers = [
            'User-Agent' => 'WatchtowerLaravel/'.self::VERSION,
        ];

        foreach (self::PASSTHROUGH_REQUEST_HEADERS as $name) {
            $value = $request->headers->get($name);

            if ($value !== null && $value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
