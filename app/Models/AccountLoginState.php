<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Failed sign-in counter and automatic lockout of one account. Temporary: see auth-security:prune. */
class AccountLoginState extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'first_failed_at' => 'datetime', 'last_failed_at' => 'datetime', 'locked_until' => 'datetime',
            'lock_expiry_logged_at' => 'datetime', 'user_notified_at' => 'datetime', 'admin_notified_at' => 'datetime',
            'expires_at' => 'datetime', 'recent_ips' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_until?->isFuture() ?? false;
    }
}
