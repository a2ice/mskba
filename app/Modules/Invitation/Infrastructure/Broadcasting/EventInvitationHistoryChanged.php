<?php

namespace App\Modules\Invitation\Infrastructure\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class EventInvitationHistoryChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public int $eventId, public ?int $issuerId = null) {}

    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('event-invitation-history.'.$this->eventId.'.managers')];
        if ($this->issuerId !== null) {
            $channels[] = new PrivateChannel('event-invitation-history.'.$this->eventId.'.issuer.'.$this->issuerId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'invitation.history.changed';
    }

    public function broadcastWith(): array
    {
        return ['changed' => true];
    }
}
