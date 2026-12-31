<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Support;

/**
 * @phpstan-type ParsedDsn array{
 *     scheme: string,
 *     host_with_port: string,
 *     host: string,
 *     port: int|null,
 *     public_key: string,
 *     project_id: int,
 *     prefix: string,
 *     relay_url: string
 * }
 */
final class Dsn
{
    /**
     * `prefix` is what sits in front of the project id: empty for a central
     * server, `watchtower` for a DSN that names a standalone host.
     *
     * @return ParsedDsn|null
     */
    public static function parse(?string $dsn, string $relayPath = '/api/watchtower-relay'): ?array
    {
        if ($dsn === null || $dsn === '') {
            return null;
        }

        $parts = parse_url($dsn);

        if ($parts === false || ! is_array($parts)) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $user = $parts['user'] ?? null;
        $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
        $projectId = (string) array_pop($segments);

        if ($scheme === null || $host === null || $user === null || ! ctype_digit($projectId)) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $hostWithPort = $port !== null ? $host.':'.$port : $host;

        return [
            'scheme' => $scheme,
            'host_with_port' => $hostWithPort,
            'host' => $host,
            'port' => $port,
            'public_key' => $user,
            'project_id' => (int) $projectId,
            'prefix' => implode('/', $segments),
            'relay_url' => $scheme.'://'.$hostWithPort.$relayPath,
        ];
    }

    /**
     * Where the relay posts an envelope. A central server has the relay
     * endpoint, which reads the project from the envelope. A standalone host
     * takes it on the project's own ingest endpoint, so the envelope's DSN
     * picks the project (backend and browser may be two) as long as it names
     * the configured host; anything else goes to the configured project.
     *
     * @param  ParsedDsn  $configured
     */
    public static function upstream(array $configured, ?string $envelopeDsn): string
    {
        if ($configured['prefix'] === '') {
            return $configured['relay_url'];
        }

        $sent = self::parse($envelopeDsn);
        $target = $sent !== null && self::home($sent) === self::home($configured) ? $sent : $configured;

        return self::home($configured).'/api/'.$target['project_id'].'/envelope?'.http_build_query(['sentry_version' => 7, 'sentry_key' => $target['public_key']]);
    }

    /**
     * @param  ParsedDsn  $dsn
     */
    public static function home(array $dsn): string
    {
        return rtrim($dsn['scheme'].'://'.$dsn['host_with_port'].'/'.$dsn['prefix'], '/');
    }
}
