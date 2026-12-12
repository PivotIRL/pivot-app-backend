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
     * @param  list<int>|int  $newUrgentContactUserIds
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $sessionId,
        public int $teamId,
        public array|int $newUrgentContactUserIds,
        public array $payload,
    ) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('org-focus-session.'.$this->sessionId),
            new PrivateChannel('org-team.'.$this->teamId),
        ];

        $userIds = is_array($this->newUrgentContactUserIds)
            ? $this->newUrgentContactUserIds
            : [$this->newUrgentContactUserIds];

        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $channels[] = new PrivateChannel('user.'.$userId);
        }

        return $channels;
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
