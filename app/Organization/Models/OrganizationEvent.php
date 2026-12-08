<?php

namespace App\Organization\Models;

use App\Organization\Concerns\IsOrganizationActivity;
use App\Organization\Database\Factories\OrganizationEventFactory;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\EventCategory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * An organization event. One model and one table serve the Organization Hub (members see published events and
 * RSVP) and the dashboard (admins manage them, including status, category, format, capacity and an image).
 *
 * is_active is the Hub's original visibility switch and is kept. Members see an event only while it is active
 * and published.
 */
class OrganizationEvent extends Model
{
    use HasFactory, IsOrganizationActivity;

    // Shared attributes are added by IsOrganizationActivity.
    protected $fillable = ['category', 'is_active'];

    protected function casts(): array
    {
        return [
            'category' => EventCategory::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): OrganizationEventFactory
    {
        return OrganizationEventFactory::new();
    }

    /** Active and published: what members of the organization can see and RSVP to. */
    public function isVisibleToMembers(): bool
    {
        return $this->is_active && $this->status === ActivityStatus::PUBLISHED;
    }

    /** Number of RSVPs. Uses the rsvp_count attribute when a list query has already loaded it. */
    public function registeredCount(): int
    {
        return (int) ($this->attributes['rsvp_count']
            ?? DB::table('organization_event_rsvps')->where('event_id', $this->id)->count());
    }

    /** The Hub's original payload. The mobile Hub response must stay exactly this shape. */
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

    /**
     * Whether a member with read-only dashboard access may read this event: not a draft, and not hidden
     * from the Hub with is_active. Cancelled events stay readable. Matches OrganizationEventService::all()
     * with $membersView. (isVisibleToMembers() is the stricter Hub rule for RSVPs: published only.)
     */
    public function isReadableByMembers(): bool
    {
        return $this->status !== ActivityStatus::DRAFT && (bool) $this->is_active;
    }

    /**
     * The dashboard payload: everything in the Hub payload, with the newer fields added after it.
     * $withCreator false leaves out created_by (for members, who only read).
     */
    public function toDashboardArray(bool $withCreator = true): array
    {
        $count = $this->registeredCount();

        $payload = [
            ...$this->toApiArray(rsvpCount: $count),
            'category' => $this->category->value,
            'format' => $this->format->value,
            'capacity' => $this->capacity,
            'image_url' => $this->image_path ? Storage::disk('public')->url($this->image_path) : null,
            'status' => $this->status->value,
            'registered_count' => $count,
            // Null once the creating user has been deleted.
            'created_by' => $this->creator ? ['id' => (int) $this->creator->id, 'name' => $this->creator->name] : null,
            'updated_at' => $this->updated_at?->utc()->toISOString(),
        ];

        if (! $withCreator) {
            unset($payload['created_by']);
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
