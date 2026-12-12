<?php

namespace App\Organization\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TeamFocusSessionCancelled implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $sessionId,
        public int $teamId,
        public array $payload,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('org-focus-session.'.$this->sessionId),
            new PrivateChannel('org-team.'.$this->teamId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'org.focus.session.cancelled';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
