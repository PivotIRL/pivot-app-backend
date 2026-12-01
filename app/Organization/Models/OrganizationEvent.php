<?php

namespace App\Organization\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class OrganizationEvent extends Model
{
    protected $fillable = [
        'organization_id',
        'title',
        'description',
        'location',
        'meeting_url',
        'starts_at',
        'ends_at',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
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

    public function toApiArray(?bool $isRsvped = null, ?int $rsvpCount = null): array
    {
        $payload = [
            'id' => (string) $this->id,
            'organization_id' => (int) $this->organization_id,
            'title' => $this->title,
            'description' => $this->description,
            'location' => $this->location,
            'meeting_url' => $this->meeting_url,
            'starts_at' => $this->starts_at?->utc()->toISOString(),
            'ends_at' => $this->ends_at?->utc()->toISOString(),
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->utc()->toISOString(),
        ];

        if ($isRsvped !== null) {
            $payload['is_rsvped'] = $isRsvped;
        }
        if ($rsvpCount !== null) {
            $payload['rsvp_count'] = $rsvpCount;
        }

        return $payload;
    }

    public function toggleRsvpFor(int $userId): bool
    {
        $existing = DB::table('organization_event_rsvps')
            ->where('event_id', $this->id)
            ->where('user_id', $userId)
            ->exists();

        if ($existing) {
            DB::table('organization_event_rsvps')
                ->where('event_id', $this->id)
                ->where('user_id', $userId)
                ->delete();

            return false;
        }

        DB::table('organization_event_rsvps')->insert([
            'event_id' => $this->id,
            'user_id' => $userId,
            'created_at' => now(),
        ]);

        return true;
    }
}
