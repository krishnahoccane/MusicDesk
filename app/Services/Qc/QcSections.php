<?php

namespace App\Services\Qc;

use App\Enums\DeliveryStatus;
use App\Enums\QcStatus;
use App\Enums\ReleaseStatus;
use App\Models\QcSubmission;
use App\Models\Release;
use Illuminate\Database\Eloquent\Builder;

/**
 * Turns the six QC sidebar sections into release queries and provides the pending counts shown
 * as sidebar badges. A release's section is decided by its latest QC submission (its current
 * revision); releases never submitted are drafts, and takedowns are read from deliveries.
 */
class QcSections
{
    public const SECTIONS = ['queue', 'approved', 'rejected', 'drafts', 'takedown', 'reverted'];

    public static function label(string $section): string
    {
        return match ($section) {
            'queue' => __('QC Queue'),
            'approved' => __('Approved'),
            'rejected' => __('Rejected'),
            'drafts' => __('Drafts'),
            'takedown' => __('Takedown'),
            'reverted' => __('Reverted'),
            default => $section,
        };
    }

    public static function icon(string $section): string
    {
        return match ($section) {
            'queue' => 'inbox',
            'approved' => 'circle-check-big',
            'rejected' => 'circle-x',
            'drafts' => 'file-pen',
            'takedown' => 'circle-arrow-down',
            'reverted' => 'undo-2',
            default => 'shield-check',
        };
    }

    public static function description(string $section): string
    {
        return match ($section) {
            'queue' => __('Releases waiting for quality control or being validated.'),
            'approved' => __('Releases that passed every QC step and are ready for delivery.'),
            'rejected' => __('Releases rejected during quality control.'),
            'drafts' => __('Releases saved as drafts and not yet submitted for QC.'),
            'takedown' => __('Releases with a takedown request or being taken down.'),
            'reverted' => __('Releases sent back to an earlier step or returned to the submitter.'),
            default => '',
        };
    }

    /** The base (unfiltered, unsorted) release query for a section. */
    public function query(string $section): Builder
    {
        $releases = Release::query()->withoutGlobalScope('artist-account');

        return match ($section) {
            'approved' => $releases->whereIn('id', $this->latestWithStatus([QcStatus::Approved])),
            'rejected' => $releases->whereIn('id', $this->latestWithStatus([QcStatus::Rejected])),
            'reverted' => $releases->whereIn('id', $this->latestWithStatus([QcStatus::Reverted])),
            'queue' => $releases->whereIn('id', $this->latestWithStatus([QcStatus::Pending, QcStatus::InProgress])),
            'takedown' => $releases->whereHas('deliveries', fn ($q) => $q->whereIn('status', [DeliveryStatus::TakedownRequested->value, DeliveryStatus::TakenDown->value])),
            'drafts' => $releases->where('status', ReleaseStatus::Draft->value)
                ->whereDoesntHave('qcSubmissions'),
            default => $releases->whereRaw('1 = 0'),
        };
    }

    /** Release ids whose current (latest) submission has one of the given statuses. */
    protected function latestWithStatus(array $statuses): \Illuminate\Contracts\Database\Query\Builder
    {
        $values = array_map(fn (QcStatus $s) => $s->value, $statuses);

        return QcSubmission::query()
            ->whereIn('id', QcSubmission::query()->selectRaw('MAX(id)')->groupBy('release_id'))
            ->whereIn('status', $values)
            ->select('release_id')
            ->toBase();
    }

    public function count(string $section): int
    {
        return $this->query($section)->count();
    }

    /** Badge counts for the sidebar: the queue and anything needing attention. */
    public function badge(string $section): ?int
    {
        if (! in_array($section, ['queue', 'reverted', 'takedown'], true)) {
            return null;
        }
        $count = $this->count($section);

        return $count > 0 ? $count : null;
    }
}
