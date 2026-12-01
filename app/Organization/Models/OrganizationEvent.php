<?php

namespace App\Organization\Models;

use App\Organization\Concerns\IsOrganizationActivity;
use App\Organization\Database\Factories\OrganizationEventFactory;
use App\Organization\Enums\EventCategory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationEvent extends Model
{
    use HasFactory, IsOrganizationActivity;

    // Shared attributes are added by IsOrganizationActivity.
    protected $fillable = ['category'];

    protected function casts(): array
    {
        return ['category' => EventCategory::class];
    }

    protected static function newFactory(): OrganizationEventFactory
    {
        return OrganizationEventFactory::new();
    }
}
