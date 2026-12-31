<?php

declare(strict_types=1);

namespace Phattarachai\WatchtowerLaravel\Server\Models;

use Illuminate\Support\Carbon;

/**
 * A credential for the read API only: it names the projects it reads, always
 * expires, and is stored as a hash.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property list<int> $project_ids
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 */
class ReadToken extends WatchtowerModel
{
    protected $table = 'watchtower_read_tokens';

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /**
     * @param  list<int>  $projectIds
     * @return array{0: self, 1: string} the row and the plaintext, which is never available again
     */
    public static function mint(string $name, array $projectIds, Carbon $expiresAt): array
    {
        $plaintext = 'wt_read_'.bin2hex(random_bytes(20));

        return [self::query()->create([
            'name' => $name,
            'token_hash' => hash('sha256', $plaintext),
            'project_ids' => $projectIds,
            'expires_at' => $expiresAt,
        ]), $plaintext];
    }

    public static function findValid(string $plaintext): ?self
    {
        return self::query()
            ->where('token_hash', hash('sha256', $plaintext))
            ->where('expires_at', '>', now())
            ->first();
    }

    public function recordUse(?string $ip): void
    {
        if ($this->last_used_ip === $ip && $this->last_used_at?->greaterThan(now()->subMinute())) {
            return;
        }

        $this->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->save();
    }

    protected function casts(): array
    {
        return [
            'project_ids' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }
}
