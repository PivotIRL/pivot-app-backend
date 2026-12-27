<?php

namespace App\Organization\Models;

use App\Models\Hobby;
use App\Organization\Enums\OrganizationCategoryScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationCategory extends Model
{
    protected $table = 'organization_categories';

    protected $fillable = [
        'organization_id',
        'hobby_id',
        'scope',
    ];

    protected function casts(): array
    {
        return [
            'scope' => OrganizationCategoryScope::class,
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function hobby(): BelongsTo
    {
        return $this->belongsTo(Hobby::class);
    }
}
