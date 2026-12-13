<?php
namespace App\Modules\Venue\Infrastructure\Broadcasting;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final readonly class CourtGameChanged implements ShouldBroadcastNow
{
    public function __construct(public int $courtId, public string $gameId, public int $revision, public ?array $frame = null, public array $frames = [], public ?string $membership = null, public ?array $activity = null, public ?array $control = null) {}
    public function broadcastOn(): array { return [new Channel('court-game.'.$this->courtId)]; }
    public function broadcastAs(): string { return 'court.game.changed'; }
    public function broadcastWith(): array { return ['id'=>$this->gameId,'revision'=>$this->revision,'frame'=>$this->frame,'frames'=>$this->frames,'membership'=>$this->membership,'activity'=>$this->activity,'control'=>$this->control]; }
}
