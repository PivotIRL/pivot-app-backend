<?php

namespace App\Organization\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TeamFocusSessionStarted implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<int>  $participantUserIds
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $teamId,
        public array $participantUserIds,
        public array $payload,
    ) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('org-team.'.$this->teamId),
        ];

        foreach (array_unique($this->participantUserIds) as $userId) {
            $channels[] = new PrivateChannel('user.'.$userId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'org.focus.session.started';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
