<?php

namespace App\Organization\Jobs;

use App\Models\User;
use App\Services\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SendTeamFocusNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CHANNEL_ID = 'pivot_org_focus_sessions';

    /**
     * @param  list<int>  $userIds
     * @param  array<string, scalar|null>  $data
     */
    public function __construct(
        public array $userIds,
        public string $title,
        public string $body,
        public array $data = [],
        public ?string $tag = null,
    ) {}

    public function handle(FcmService $fcm): void
    {
        $uniqueUserIds = array_values(array_unique(array_map('intval', $this->userIds)));
        if ($uniqueUserIds === []) {
            return;
        }

        $tokens = [];

        User::query()
            ->whereIn('id', $uniqueUserIds)
            ->whereNotNull('fcm_token')
            ->pluck('fcm_token')
            ->each(function ($token) use (&$tokens): void {
                if (is_string($token) && $token !== '') {
                    $tokens[$token] = true;
                }
            });

        if (Schema::hasTable('announcement_devices')) {
            DB::table('announcement_devices')
                ->whereIn('user_id', $uniqueUserIds)
                ->whereNotNull('token')
                ->pluck('token')
                ->each(function ($token) use (&$tokens): void {
                    if (is_string($token) && $token !== '') {
                        $tokens[$token] = true;
                    }
                });
        }

        foreach (array_keys($tokens) as $token) {
            $fcm->deliver(
                token: $token,
                title: $this->title,
                body: $this->body,
                data: array_filter($this->data, fn ($v) => $v !== null),
                channel: self::CHANNEL_ID,
                tag: $this->tag,
            );
        }
    }
}
