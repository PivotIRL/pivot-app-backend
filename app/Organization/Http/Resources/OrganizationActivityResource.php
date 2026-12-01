<?php

namespace App\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Fields shared by organization events and workshops. Dates are ISO 8601 in UTC; the dashboard
 * shows them in the organization's timezone.
 */
abstract class OrganizationActivityResource extends JsonResource
{
    // The API spec wraps single records in "data"; AppServiceProvider turns wrapping off for the rest of the app.
    public static $wrap = 'data';

    /** Fields only this type has. */
    abstract protected function typeAttributes(): array;

    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'title' => $this->title,
            'description' => $this->description,
            ...$this->typeAttributes(),
            'format' => $this->format->value,
            'location' => $this->location,
            'meeting_url' => $this->meeting_url,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'capacity' => $this->capacity,
            'image_url' => $this->image_path ? Storage::disk('public')->url($this->image_path) : null,
            'status' => $this->status->value,
            'registered_count' => $this->registeredCount(),
            // Null once the creating user has been deleted.
            'created_by' => $this->creator ? ['id' => (int) $this->creator->id, 'name' => $this->creator->name] : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
