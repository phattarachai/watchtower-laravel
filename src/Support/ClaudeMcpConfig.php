<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Support;

use Symfony\Component\Process\Process;

/**
 * Writes the Watchtower entry into a project's committed .mcp.json and tells
 * whether this machine holds a Watchtower token for it.
 *
 * The relay entry resolves its bearer through a `headersHelper` rather than a
 * static `Bearer ${WATCHTOWER_TOKEN}` header: cron jobs and the Claude desktop
 * app never source ~/.zshrc, so a static header goes out empty there. The
 * helper reads the macOS Keychain, then $WATCHTOWER_TOKEN, then
 * ~/.watchtower/token. `claude mcp add` cannot set headersHelper, hence the
 * direct write.
 */
class ClaudeMcpConfig
{
    public const string SERVER_NAME = 'watchtower';

    public const string KEYCHAIN_SERVICE = 'claude-secret';

    public const string HEADERS_HELPER = 'sh -c \'t=$(security find-generic-password -s claude-secret -a WATCHTOWER_TOKEN -w 2>/dev/null); [ -n "$t" ] || t=$WATCHTOWER_TOKEN; [ -n "$t" ] || t=$(cat "$HOME/.watchtower/token" 2>/dev/null); printf "{\"Authorization\":\"Bearer %s\"}" "$t"\'';

    /**
     * @return array{type: string, url: string, headersHelper: string}
     */
    public static function relayEntry(string $url): array
    {
        return ['type' => 'http', 'url' => $url, 'headersHelper' => self::HEADERS_HELPER];
    }

    /**
     * The embedded server's token is per project, so it cannot share the one
     * Keychain item or token file the relay helper reads.
     *
     * @return array{type: string, url: string, headers: array{Authorization: string}}
     */
    public static function embeddedEntry(string $url): array
    {
        return ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ${WATCHTOWER_MCP_TOKEN}']];
    }

    /**
     * The entry as it sits in .mcp.json, for printing.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function snippet(array $entry): string
    {
        return self::encode(['mcpServers' => [self::SERVER_NAME => $entry]]);
    }

    /**
     * Adds or replaces the `watchtower` server, keeping every other server and
     * key. An unreadable file is left alone.
     *
     * @param  array<string, mixed>  $entry
     * @return 'created'|'updated'|'unchanged'|'invalid'
     */
    public function write(string $path, array $entry): string
    {
        $exists = is_file($path);
        // Decoded as objects so another server's empty `{}` (env, headers) survives the round trip.
        $config = $exists ? json_decode((string) file_get_contents($path)) : new \stdClass;

        if (! $config instanceof \stdClass || (isset($config->mcpServers) && ! $config->mcpServers instanceof \stdClass)) {
            return 'invalid';
        }

        $config->mcpServers ??= new \stdClass;

        if (json_decode((string) json_encode($config->mcpServers->{self::SERVER_NAME} ?? null), true) === $entry) {
            return 'unchanged';
        }

        $config->mcpServers->{self::SERVER_NAME} = $entry;

        file_put_contents($path, self::encode($config));

        return $exists ? 'updated' : 'created';
    }

    public function hasRelayToken(): bool
    {
        if ((string) getenv('WATCHTOWER_TOKEN') !== '') {
            return true;
        }

        $home = (string) getenv('HOME');

        return ($home !== '' && is_file($home.'/.watchtower/token')) || $this->keychainHasRelayToken();
    }

    /**
     * Looks the item up without -w, so the token itself is never read.
     */
    protected function keychainHasRelayToken(): bool
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return false;
        }

        $process = new Process(['security', 'find-generic-password', '-s', self::KEYCHAIN_SERVICE, '-a', 'WATCHTOWER_TOKEN']);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  array<string, mixed>|\stdClass  $config
     */
    private static function encode(array|\stdClass $config): string
    {
        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
