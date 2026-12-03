<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Replay;

use Phattarachai\WatchtowerCore\Replay\ReplayType;

/**
 * What `Watchtower::recordReplaysWhen()` decides for a page or a segment.
 *
 * - Off: record nothing (the ingest answers 429 for an hour).
 * - Buffer: only on error — the SDK keeps the last ~60 s in memory and sends
 *   it when an error happens. A `session`-type replay is refused.
 * - Session: the whole session, and on-error replays too.
 */
enum ReplayMode: string
{
    case Off = 'off';
    case Buffer = 'buffer';
    case Session = 'session';

    /**
     * A callback may answer with a bool (true keeps the configured sample
     * rates), a mode, or the mode's name.
     */
    public static function resolve(mixed $value): self
    {
        return match (true) {
            $value instanceof self => $value,
            $value === true => self::Session,
            is_string($value) => self::tryFrom(strtolower(trim($value))) ?? self::Off,
            default => self::Off,
        };
    }

    public function records(): bool
    {
        return $this !== self::Off;
    }

    public function allows(ReplayType $type): bool
    {
        return match ($this) {
            self::Off => false,
            self::Buffer => $type === ReplayType::Buffer,
            self::Session => true,
        };
    }
}
