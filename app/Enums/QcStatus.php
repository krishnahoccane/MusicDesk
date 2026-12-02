<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * Status of a QC submission (one revision of a release going through a QC workflow).
 */
enum QcStatus: string
{
    use HasOptions;

    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Reverted = 'reverted';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending QC'),
            self::InProgress => __('In progress'),
            self::Approved => __('Completed'),
            self::Rejected => __('Rejected'),
            self::Reverted => __('Reverted'),
        };
    }

    public function variant(): ?string
    {
        return match ($this) {
            self::Pending => 'info',
            self::InProgress => 'accent',
            self::Approved => 'success',
            self::Rejected => 'danger',
            self::Reverted => 'warning',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::InProgress;
    }
}
