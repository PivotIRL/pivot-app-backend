<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class UserProfile extends Model
{
    use HasFactory;

    /**
     * Mass assignable attributes
     */
    protected $fillable = [
        'user_id',
        'country_id',
        'gender',
        'birth_year',
        'set_your_goal',
        'weekly_goal_minutes',
        'onboarding_completed',
    ];

    /**
     * Attribute casting
     */
    protected $casts = [
        'onboarding_completed' => 'boolean',
        'weekly_goal_minutes' => 'integer',
        'set_your_goal' => 'float:2',
    ];

    /**
     * Use user_id for implicit route model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'user_id';
    }

    /**
     * Another user's profile is reported exactly like a missing one.
     */
    public function assertOwnedBy(int $userId): void
    {
        if ((int) $this->user_id !== $userId) {
            throw (new ModelNotFoundException)->setModel(self::class, [$this->user_id]);
        }
    }

    /**
     * Relationships
     */

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    public function hobbies(): BelongsToMany
    {
        return $this->belongsToMany(
            Hobby::class,
            'user_hobbies',
            'user_id',
            'hobby_id',
            'user_id',
            'id'
        );
    }
}
