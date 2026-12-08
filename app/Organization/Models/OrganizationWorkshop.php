<?php

namespace App\Organization\Models;

use App\Organization\Concerns\IsOrganizationActivity;
use App\Organization\Database\Factories\OrganizationWorkshopFactory;
use App\Organization\Enums\ActivityStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class OrganizationWorkshop extends Model
{
    use HasFactory, IsOrganizationActivity;

    // Shared attributes are added by IsOrganizationActivity.
    protected $fillable = ['facilitator_name'];

    protected static function newFactory(): OrganizationWorkshopFactory
    {
        return OrganizationWorkshopFactory::new();
    }

    /** Published workshops are visible to active organization members in the mobile app. */
    public function isVisibleToMembers(): bool
    {
        return $this->status === ActivityStatus::PUBLISHED;
    }

    /** Payload returned by the mobile Organization Hub endpoints. */
    public function toHubArray(): array
    {
        return [
            'id' => (string) $this->id,
            'organization_id' => (int) $this->organization_id,
            'title' => $this->title,
            'description' => $this->description,
            'facilitator_name' => $this->facilitator_name,
            'format' => $this->format->value,
            'location' => $this->location,
            'meeting_url' => $this->meeting_url,
            'starts_at' => $this->starts_at?->utc()->toISOString(),
            'ends_at' => $this->ends_at?->utc()->toISOString(),
            'capacity' => $this->capacity,
            'registered_count' => $this->registeredCount(),
            'image_url' => $this->image_path ? Storage::disk('public')->url($this->image_path) : null,
            'status' => $this->status->value,
            'created_at' => $this->created_at?->utc()->toISOString(),
        ];
    }
}
