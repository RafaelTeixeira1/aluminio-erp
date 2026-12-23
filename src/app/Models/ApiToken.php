<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'last_used_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public static function ttlDays(): int
    {
        return max(1, (int) config('app.api_token_ttl_days', 30));
    }

    public function isExpired(): bool
    {
        $expiresAt = $this->expires_at ?? $this->created_at?->copy()->addDays(self::ttlDays());

        return $expiresAt === null || $expiresAt->isPast();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array{token: self, plainTextToken: string}
     */
    public static function issueForUser(User $user, string $name = 'default'): array
    {
        $plainTextToken = Str::random(64);
        $token = self::create([
            'user_id' => $user->id,
            'name' => $name,
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(self::ttlDays()),
        ]);

        return [
            'token' => $token,
            'plainTextToken' => $plainTextToken,
        ];
    }
}
