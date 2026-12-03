<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Replays;

enum ReplaySegmentOutcome: string
{
    case Stored = 'stored';
    case TooLarge = 'too_large';
    case ForeignReplay = 'foreign_replay';
    case StorageFailed = 'storage_failed';
}
