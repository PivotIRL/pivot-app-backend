<?php

namespace App\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use SensitiveParameter;

/**
 * The current password reset code for one Organization Dashboard account. Only a keyed hash is stored.
 */
class OrganizationDashboardResetCode extends Model
{
    public $timestamps = false;

    protected $table = 'organization_dashboard_reset_codes';

    protected $fillable = [
        'account_id',
        'code_hash',
        'failed_attempts',
        'expires_at',
        'created_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected function casts(): array
    {
        return [
            'failed_attempts' => 'integer',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(OrganizationDashboardAccount::class, 'account_id');
    }

    // Keyed with the app key and bound to the account: a plain hash of a 6-digit code could be reversed
    // from a database copy, and the same code in two accounts must not give the same hash.
    public static function hashFor(int $accountId, #[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $accountId.'|'.$code, (string) config('app.key'));
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }
}
