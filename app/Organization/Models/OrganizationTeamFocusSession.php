<?php

namespace App\Organization\Models;

use App\Models\Activity;
use App\Models\User;
use App\Organization\Enums\TeamFocusPhase;
use App\Organization\Enums\TeamFocusSessionStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationTeamFocusSession extends Model
{
    protected $fillable = [
        'organization_id',
        'organization_team_id',
        'created_by',
        'urgent_contact_user_id',
        'urgent_instructions',
        'activity_id',
        'title',
        'status',
        'phase',
        'focus_duration_minutes',
        'activity_duration_minutes',
        'started_at',
        'focus_ends_at',
        'activity_started_at',
        'activity_ends_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'organization_team_id' => 'integer',
            'created_by' => 'integer',
            'urgent_contact_user_id' => 'integer',
            'activity_id' => 'integer',
            'status' => TeamFocusSessionStatus::class,
            'phase' => TeamFocusPhase::class,
            'focus_duration_minutes' => 'integer',
            'activity_duration_minutes' => 'integer',
            'started_at' => 'datetime',
            'focus_ends_at' => 'datetime',
            'activity_started_at' => 'datetime',
            'activity_ends_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
            'version' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(OrganizationTeam::class, 'organization_team_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function urgentContact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'urgent_contact_user_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(OrganizationTeamFocusParticipant::class, 'focus_session_id');
    }

    public function isActive(): bool
    {
        return $this->status === TeamFocusSessionStatus::ACTIVE;
    }

    public function currentPhaseEndsAt(): ?CarbonInterface
    {
        return match ($this->phase) {
            TeamFocusPhase::FOCUS => $this->focus_ends_at,
            TeamFocusPhase::ACTIVITY => $this->activity_ends_at,
            default => null,
        };
    }

    public function remainingSeconds(?CarbonInterface $now = null): int
    {
        $endsAt = $this->currentPhaseEndsAt();
        if (! $endsAt || ! $this->isActive()) {
            return 0;
        }

        $now ??= now();

        return max(0, (int) $now->diffInSeconds($endsAt, false));
    }
}
