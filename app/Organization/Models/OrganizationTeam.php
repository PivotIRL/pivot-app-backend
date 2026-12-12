<?php

namespace App\Organization\Models;

use App\Models\User;
use App\Organization\Enums\TeamFocusSessionStatus;
use App\Organization\Enums\TeamMemberRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrganizationTeam extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'name',
        'description',
        'created_by',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'created_by' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationTeamMember::class, 'organization_team_id');
    }

    public function leaders(): HasMany
    {
        return $this->hasMany(OrganizationTeamMember::class, 'organization_team_id')
            ->where('role', TeamMemberRole::LEADER->value);
    }

    public function focusSessions(): HasMany
    {
        return $this->hasMany(OrganizationTeamFocusSession::class, 'organization_team_id');
    }

    public function activeFocusSession(): HasOne
    {
        return $this->hasOne(OrganizationTeamFocusSession::class, 'organization_team_id')
            ->where('status', TeamFocusSessionStatus::ACTIVE->value);
    }

    public function hasMember(int $userId): bool
    {
        return $this->members()->where('user_id', $userId)->exists();
    }

    public function hasLeader(int $userId): bool
    {
        return $this->members()
            ->where('user_id', $userId)
            ->where('role', TeamMemberRole::LEADER->value)
            ->exists();
    }
}
