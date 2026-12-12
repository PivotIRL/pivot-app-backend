<?php

namespace App\Organization\Console\Commands;

use App\Organization\Services\OrganizationTeamFocusService;
use Illuminate\Console\Command;

class AdvanceTeamFocusSessionsCommand extends Command
{
    protected $signature = 'organization:advance-focus-sessions';

    protected $description = 'Advance due Organization Team Focus Session phases and sweep stale participant heartbeats.';

    public function handle(OrganizationTeamFocusService $focusService): int
    {
        $advanced = $focusService->advanceDueSessions();
        $disconnected = $focusService->sweepStaleParticipants();

        $this->info("Advanced {$advanced} session(s); marked {$disconnected} participant(s) disconnected.");

        return self::SUCCESS;
    }
}
