<?php

namespace App\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationDailyMetric extends Model
{
    protected $fillable = [
        'organization_id',
        'metric_date',
        'report_version',
        'report_version',
        'eligible_members',
        'active_members',
        'access_attempts',
        'challenge_acceptances',
        'focus_minutes',
        'reclaimed_minutes',
        'monotasking_blocks',
        'context_switches_prevented',
        'active_streak_users',
        'mood_response_count',
        'average_mood_score',
        'onboarding_completed',
        'challenges_completed',
        'challenge_participants',
        'blocking_members',
        'mood_responders',
        'mood_distribution',
        'goals_total',
        'goals_completed',
        'screen_time_minutes',
        'group_sessions',
        'group_participants',
        'articles_assigned',
        'articles_saved',
    ];

    protected function casts(): array
    {
        return [
            'metric_date' => 'date',
            'eligible_members' => 'integer',
            'active_members' => 'integer',
            'access_attempts' => 'integer',
            'challenge_acceptances' => 'integer',
            'focus_minutes' => 'integer',
            'reclaimed_minutes' => 'integer',
            'monotasking_blocks' => 'integer',
            'context_switches_prevented' => 'integer',
            'active_streak_users' => 'integer',
            'mood_response_count' => 'integer',
            'average_mood_score' => 'decimal:2',
            'onboarding_completed' => 'integer',
            'challenges_completed' => 'integer',
            'challenge_participants' => 'integer',
            'blocking_members' => 'integer',
            'mood_responders' => 'integer',
            'mood_distribution' => 'array',
            'goals_total' => 'integer',
            'goals_completed' => 'integer',
            'screen_time_minutes' => 'integer',
            'group_sessions' => 'integer',
            'group_participants' => 'integer',
            'articles_assigned' => 'integer',
            'articles_saved' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
