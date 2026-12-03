<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * One Session Replay. `id` is the SDK's replay id in dashed uuid form (the SDK
 * sends 32 hex; `hexId()` gives that back). The recording itself is one object
 * per segment on the replay disk, under `storageDirectory()`.
 *
 * @property string $id
 * @property int $project_id
 * @property string $replay_type
 * @property Carbon $started_at
 * @property Carbon $last_segment_at
 * @property CarbonImmutable|null $recording_started_at
 * @property CarbonImmutable|null $recording_ended_at
 * @property int $segment_count
 * @property int $bytes
 * @property list<string>|null $urls
 * @property list<string>|null $error_ids
 * @property string|null $environment
 * @property string|null $release
 * @property string|null $platform
 * @property string|null $sdk_name
 * @property string|null $sdk_version
 * @property array{id?: string, email?: string, username?: string}|null $user
 * @property string|null $request_url
 * @property string|null $user_agent
 * @property string|null $truncated_reason
 */
class Replay extends WatchtowerModel
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'watchtower_replays';

    /** 32 hex (the SDK's form) or a dashed uuid → the dashed uuid stored here. */
    public static function uuid(string $id): ?string
    {
        $hex = strtolower(str_replace('-', '', trim($id)));

        if (preg_match('/\A[0-9a-f]{32}\z/', $hex) !== 1) {
            return null;
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /** @return HasMany<ReplaySegment, $this> */
    public function segments(): HasMany
    {
        return $this->hasMany(ReplaySegment::class, 'replay_id');
    }

    public function hexId(): string
    {
        return str_replace('-', '', $this->id);
    }

    /**
     * `{path}/{project}/{first segment's date}/{hex id}` on the replay disk.
     * The date keeps a directory listing of one day cheap on object storage.
     */
    public function storageDirectory(): string
    {
        $prefix = trim((string) config('watchtower.server.replay.path', 'watchtower/replays'), '/');
        $directory = "{$this->project_id}/{$this->started_at->format('Y-m-d')}/{$this->hexId()}";

        return $prefix === '' ? $directory : "{$prefix}/{$directory}";
    }

    public function segmentPath(int $segmentId): string
    {
        return "{$this->storageDirectory()}/{$segmentId}";
    }

    /** The recorded span in seconds, or null before a segment carried rrweb events. */
    public function durationSeconds(): ?int
    {
        if ($this->recording_started_at === null || $this->recording_ended_at === null) {
            return null;
        }

        return (int) round($this->recording_started_at->diffInMilliseconds($this->recording_ended_at, absolute: true) / 1000);
    }

    public function entryUrl(): ?string
    {
        return $this->request_url ?? ($this->urls[0] ?? null);
    }

    /**
     * A get/set pair rather than a cast: Eloquent compares datetime casts at
     * second precision when it decides what is dirty, so a wider span inside
     * the same second would never be saved.
     *
     * @return Attribute<?CarbonImmutable, ?CarbonInterface>
     */
    protected function recordingStartedAt(): Attribute
    {
        return Attribute::make(get: $this->fromMilliseconds(...), set: $this->withMilliseconds(...));
    }

    /**
     * @return Attribute<?CarbonImmutable, ?CarbonInterface>
     */
    protected function recordingEndedAt(): Attribute
    {
        return Attribute::make(get: $this->fromMilliseconds(...), set: $this->withMilliseconds(...));
    }

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'started_at' => 'datetime',
            'last_segment_at' => 'datetime',
            'segment_count' => 'integer',
            'bytes' => 'integer',
            'urls' => 'array',
            'error_ids' => 'array',
            'user' => 'array',
        ];
    }

    private function fromMilliseconds(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::instance(Date::parse($value));
    }

    private function withMilliseconds(?CarbonInterface $value): ?string
    {
        return $value?->format('Y-m-d H:i:s.v');
    }
}
