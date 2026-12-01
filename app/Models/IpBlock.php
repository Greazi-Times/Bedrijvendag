<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A blocked IP address. Blocks authentication only, never the public website. */
class IpBlock extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_detected_at' => 'datetime', 'last_detected_at' => 'datetime', 'expires_at' => 'datetime', 'unblocked_at' => 'datetime'];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('unblocked_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isActive(): bool
    {
        return $this->unblocked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function status(): string
    {
        return match (true) {
            $this->unblocked_at !== null => 'Lifted',
            $this->expires_at?->isPast() => 'Expired',
            default => 'Active',
        };
    }

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }
}
