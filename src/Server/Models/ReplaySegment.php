<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Phattarachai\WatchtowerCore\Replay\ReplayEncoding;

/**
 * @property int $id
 * @property string $replay_id
 * @property int $segment_id
 * @property ReplayEncoding $encoding
 * @property int $bytes
 * @property Carbon|null $segment_timestamp
 */
class ReplaySegment extends WatchtowerModel
{
    protected $table = 'watchtower_replay_segments';

    /** @return BelongsTo<Replay, $this> */
    public function replay(): BelongsTo
    {
        return $this->belongsTo(Replay::class, 'replay_id');
    }

    protected function casts(): array
    {
        return [
            'segment_id' => 'integer',
            'encoding' => ReplayEncoding::class,
            'bytes' => 'integer',
            'segment_timestamp' => 'datetime',
        ];
    }
}
