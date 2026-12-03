<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The filesystem disk replay segments live on: `watchtower.server.replay.disk`
 * (a local disk by default; a private S3-compatible bucket in production) with
 * `watchtower.server.replay.path` as the prefix every object sits under.
 */
final class ReplayStorage
{
    public static function diskName(): string
    {
        return (string) config('watchtower.server.replay.disk', 'local');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    public static function configured(): bool
    {
        return is_array(config('filesystems.disks.'.self::diskName()));
    }
}
