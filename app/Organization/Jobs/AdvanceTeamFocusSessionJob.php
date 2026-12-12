<?php

namespace App\Organization\Jobs;

use App\Organization\Models\OrganizationTeamFocusSession;
use App\Organization\Services\OrganizationTeamFocusService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AdvanceTeamFocusSessionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $sessionId,
    ) {}

    public function handle(OrganizationTeamFocusService $focusService): void
    {
        $session = OrganizationTeamFocusSession::query()->find($this->sessionId);
        if (! $session || ! $session->isActive()) {
            return;
        }

        $focusService->syncSessionState($session);
    }
}
