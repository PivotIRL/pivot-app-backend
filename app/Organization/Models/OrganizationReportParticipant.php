<?php

namespace App\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class OrganizationReportParticipant extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public static function currentFingerprintKeyId(): string
    {
        return hash('sha256', self::appKey());
    }

    public static function fingerprintFor(int|string $organizationId, int|string $userId): string
    {
        return hash_hmac('sha256', $organizationId.':'.$userId, self::appKey());
    }

    private static function appKey(): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new LogicException('APP_KEY is required to maintain organization report participant fingerprints.');
        }

        return $key;
    }
}
