<?php

namespace App\Support\Security;

/** The five levels used in security emails and the Security pages. */
enum Severity: string
{
    case Informational = 'informational';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';

    public static function forAttempts(int $attempts): self
    {
        return match (true) {
            $attempts >= 10 => self::Critical,
            $attempts >= 8 => self::High,
            $attempts >= 5 => self::Medium,
            default => self::Low,
        };
    }

    /** The audit log only knows info, warning, high and critical. */
    public function audit(): string
    {
        return match ($this) {
            self::Informational, self::Low => 'info',
            self::Medium => 'warning',
            self::High => 'high',
            self::Critical => 'critical',
        };
    }

    public function label(): string
    {
        return __('security.severity.'.$this->value);
    }
}
