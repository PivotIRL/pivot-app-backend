<?php

namespace App\Organization\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class OrganizationNotice extends Model
{
    protected $fillable = [
        'organization_id',
        'title',
        'body',
        'category',
        'is_pinned',
        'published_at',
        'expires_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * What members see, in the mobile Hub and in the dashboard: published (no publish time, or one that has
     * passed) and not expired (no expiry, or one still ahead).
     */
    public function scopePublishedAndUnexpired(Builder $query, ?CarbonInterface $at = null): void
    {
        $at ??= now();

        $query->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $at));
    }

    /** The same rule as scopePublishedAndUnexpired(), for a notice already loaded. */
    public function isPublishedAndUnexpired(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return ($this->published_at === null || $this->published_at->lessThanOrEqualTo($at))
            && ($this->expires_at === null || $this->expires_at->greaterThan($at));
    }

    public function toApiArray(?bool $isRead = null): array
    {
        $payload = [
            'id' => (string) $this->id,
            'organization_id' => (int) $this->organization_id,
            'title' => $this->title,
            'body' => $this->body,
            'category' => $this->category,
            'is_pinned' => (bool) $this->is_pinned,
            'published_at' => ($this->published_at ?? $this->created_at)?->utc()->toISOString(),
            'expires_at' => $this->expires_at?->utc()->toISOString(),
            'created_at' => $this->created_at?->utc()->toISOString(),
        ];

        if ($isRead !== null) {
            $payload['is_read'] = $isRead;
        }

        return $payload;
    }

    public function markReadBy(int $userId): void
    {
        DB::table('organization_notice_reads')->upsert(
            [['notice_id' => $this->id, 'user_id' => $userId, 'read_at' => now()]],
            ['notice_id', 'user_id'],
            ['read_at'],
        );
    }
}
