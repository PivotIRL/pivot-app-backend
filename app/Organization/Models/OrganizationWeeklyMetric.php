<?php

namespace App\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationWeeklyMetric extends Model
{
    protected $fillable = [
        'organization_id',
        'week_start',
        'active_members',
        'distinct_participants',
    ];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'active_members' => 'integer',
            'distinct_participants' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
