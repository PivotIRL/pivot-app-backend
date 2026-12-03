<?php

namespace App\Organization\Concerns;

use App\Models\User;
use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Attributes, relations and scopes shared by organization events and workshops.
 * Dates are stored in UTC (the application timezone); the dashboard shows them in the organization's timezone.
 */
trait IsOrganizationActivity
{
    public function initializeIsOrganizationActivity(): void
    {
        $this->mergeFillable([
            'organization_id',
            'title',
            'description',
            'format',
            'location',
            'meeting_url',
            'starts_at',
            'ends_at',
            'capacity',
            'image_path',
            'status',
            'created_by',
        ]);

        $this->mergeCasts([
            'format' => ActivityFormat::class,
            'status' => ActivityStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
        ]);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Ends in the future, including records that are running now. */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where('ends_at', '>', now());
    }

    public function scopePast(Builder $query): void
    {
        $query->where('ends_at', '<=', now());
    }

    public function hasEnded(): bool
    {
        // Events created through the Organization Hub can have no end (NULL). They are treated as not ended.
        return $this->ends_at !== null && $this->ends_at->lte(now());
    }

    /** Members cannot register yet. A registrations table will back this in a later phase. */
    public function registeredCount(): int
    {
        return 0;
    }
}
