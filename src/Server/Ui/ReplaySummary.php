<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Ui;

use Illuminate\Support\Number;
use Phattarachai\WatchtowerLaravel\Server\Models\Replay;

/**
 * The few labels a replay list and player header need, read from the row:
 * who, where (a path, never a query string that may carry a token), and on
 * which browser.
 */
final class ReplaySummary
{
    private const array BROWSERS = [
        'Edge' => '/Edg(?:e|A|iOS)?\/(\d+)/',
        'Opera' => '/OPR\/(\d+)/',
        'Firefox' => '/(?:Firefox|FxiOS)\/(\d+)/',
        'Chrome Headless' => '/HeadlessChrome\/(\d+)/',
        'Chrome' => '/(?:Chrome|CriOS)\/(\d+)/',
        'Safari' => '/Version\/(\d+)[\d.]* .*Safari/',
    ];

    private const array SYSTEMS = [
        'iOS' => '/iPhone|iPad|iPod/',
        'Android' => '/Android/',
        'Windows' => '/Windows NT/',
        'macOS' => '/Mac OS X/',
        'Linux' => '/Linux/',
    ];

    public static function userLabel(Replay $replay): ?string
    {
        $user = $replay->user ?? [];

        return $user['email'] ?? $user['username'] ?? $user['id'] ?? null;
    }

    public static function path(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    public static function device(?string $userAgent): ?string
    {
        $parts = array_filter([self::browser((string) $userAgent), self::system((string) $userAgent)]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    public static function tags(Replay $replay): array
    {
        $user = $replay->user ?? [];

        $rows = [
            'environment' => $replay->environment,
            'release' => $replay->release,
            'replay type' => $replay->replay_type,
            'browser' => self::browser((string) $replay->user_agent),
            'os' => self::system((string) $replay->user_agent),
            'user.id' => $user['id'] ?? null,
            'user.email' => $user['email'] ?? null,
            'user.username' => $user['username'] ?? null,
            'sdk' => trim("{$replay->sdk_name} {$replay->sdk_version}"),
            'session start' => $replay->started_at->toIso8601String(),
            'segments' => (string) $replay->segment_count,
            'size' => Number::fileSize($replay->bytes, precision: 1),
            'urls' => (string) count($replay->urls ?? []),
            'truncated' => $replay->truncated_reason,
            'user agent' => $replay->user_agent,
        ];

        return collect($rows)
            ->filter(fn (?string $value): bool => $value !== null && $value !== '')
            ->map(fn (string $value, string $label): array => ['label' => $label, 'value' => $value])
            ->values()
            ->all();
    }

    private static function browser(string $userAgent): ?string
    {
        foreach (self::BROWSERS as $name => $pattern) {
            if (preg_match($pattern, $userAgent, $match) === 1) {
                return "{$name} {$match[1]}";
            }
        }

        return null;
    }

    private static function system(string $userAgent): ?string
    {
        foreach (self::SYSTEMS as $name => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
