<?php

namespace App\Organization\Models;

use App\Organization\Concerns\IsOrganizationActivity;
use App\Organization\Database\Factories\OrganizationWorkshopFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrganizationWorkshop extends Model
{
    use HasFactory, IsOrganizationActivity;

    // Shared attributes are added by IsOrganizationActivity.
    protected $fillable = ['facilitator_name'];

    protected static function newFactory(): OrganizationWorkshopFactory
    {
        return OrganizationWorkshopFactory::new();
    }
}
