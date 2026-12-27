<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Hobby extends Model
{
    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_ORGANIZATION_ONLY = 'organization_only';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_ORGANIZATION_ONLY,
    ];

    protected $fillable = ['name', 'icon_url', 'active', 'visibility', 'image_path'];

    protected $casts = ['active' => 'boolean'];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('hobbies.active', true);
    }

    public function scopePublicVisible(Builder $query): Builder
    {
        return $query
            ->where('hobbies.active', true)
            ->where('hobbies.visibility', self::VISIBILITY_PUBLIC);
    }

    public function isPublic(): bool
    {
        return ($this->visibility ?? self::VISIBILITY_PUBLIC) === self::VISIBILITY_PUBLIC;
    }

    public function isOrganizationOnly(): bool
    {
        return $this->visibility === self::VISIBILITY_ORGANIZATION_ONLY;
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->image_path) : null;
    }

    public function activities()
    {
        return $this->hasMany(Activity::class);
    }

    public function users()
    {
        return $this->belongsToMany(
            Users::class,
            'user_hobbies',
            'hobby_id',
            'user_id'
        );
    }

    public function organizationAssignments()
    {
        return $this->hasMany(\App\Organization\Models\OrganizationCategory::class, 'hobby_id');
    }
}
