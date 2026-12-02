<?php

namespace App\Enums;

/**
 * Status of one step inside a QC submission.
 */
enum QcStepStatus: string
{
    case Pending = 'pending';       // not reached yet
    case Active = 'active';         // the current step, awaiting a reviewer decision
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Reverted = 'reverted';     // a reviewer sent the release back from/to this step
    case Invalidated = 'invalidated'; // a revert cleared a previously-approved step so it must be reviewed again

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Active => __('Awaiting review'),
            self::Approved => __('Approved'),
            self::Rejected => __('Rejected'),
            self::Reverted => __('Reverted'),
            self::Invalidated => __('Needs review again'),
        };
    }

    public function variant(): ?string
    {
        return match ($this) {
            self::Pending, self::Invalidated => null,
            self::Active => 'accent',
            self::Approved => 'success',
            self::Rejected => 'danger',
            self::Reverted => 'warning',
        };
    }
}
