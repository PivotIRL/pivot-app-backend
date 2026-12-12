<?php

namespace App\Organization\Models;

use App\Models\User;
use App\Organization\Enums\TeamMemberRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationTeamMember extends Model
{
    protected $fillable = [
        'organization_team_id',
        'organization_id',
        'user_id',
        'role',
        'added_by',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_team_id' => 'integer',
            'organization_id' => 'integer',
            'user_id' => 'integer',
            'added_by' => 'integer',
            'role' => TeamMemberRole::class,
            'joined_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(OrganizationTeam::class, 'organization_team_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function isLeader(): bool
    {
        return $this->role === TeamMemberRole::LEADER;
    }
}
