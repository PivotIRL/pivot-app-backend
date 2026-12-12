<?php

namespace App\Organization\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TeamFocusUrgentContactUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $sessionId,
        public int $teamId,
        public int $newUrgentContactUserId,
        public array $payload,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('org-focus-session.'.$this->sessionId),
            new PrivateChannel('org-team.'.$this->teamId),
            new PrivateChannel('user.'.$this->newUrgentContactUserId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'org.focus.urgent_contact.updated';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
