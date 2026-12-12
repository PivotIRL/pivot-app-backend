<?php

namespace App\Organization\Models;

use App\Models\User;
use App\Organization\Enums\TeamFocusDndMode;
use App\Organization\Enums\TeamFocusParticipantRole;
use App\Organization\Enums\TeamFocusParticipantStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationTeamFocusParticipant extends Model
{
    protected $fillable = [
        'focus_session_id',
        'user_id',
        'role',
        'status',
        'notifications_silenced',
        'dnd_mode',
        'joined_at',
        'last_seen_at',
        'left_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'focus_session_id' => 'integer',
            'user_id' => 'integer',
            'role' => TeamFocusParticipantRole::class,
            'status' => TeamFocusParticipantStatus::class,
            'notifications_silenced' => 'boolean',
            'dnd_mode' => TeamFocusDndMode::class,
            'joined_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'left_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OrganizationTeamFocusSession::class, 'focus_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUrgentContact(): bool
    {
        return $this->role === TeamFocusParticipantRole::URGENT_CONTACT;
    }
}
