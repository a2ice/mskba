<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Invitation\Application\Services\EventClosureInvitationRevoker;
use App\Modules\Tournament\Domain\Models\TournamentMatch;
use Illuminate\Support\Facades\DB;

final class SetEventClosureHandler
{
    public function __construct(
        private readonly EventManagementAccess $access,
        private readonly EventClosureInvitationRevoker $invitations,
    ) {}

    /** Official tournament and section events have their own management boundary. */
    public function supports(Event $event): bool
    {
        return ! $event->trainingSession()->exists()
            && ! TournamentMatch::withTrashed()->where(function ($query) use ($event): void {
                $query->whereIn('game_id', $event->games()->select('games.id'));
                if ($event->primary_game_id !== null) {
                    $query->orWhere('game_id', $event->primary_game_id);
                }
            })->exists();
    }

    public function handle(string $identifier, Actor $actor, bool $closed): Event
    {
        return DB::transaction(function () use ($identifier, $actor, $closed): Event {
            $event = Event::query()->whereRouteIdentifier($identifier)->lockForUpdate()->firstOrFail();
            abort_unless($this->access->allows($event, $actor, EventResponsibilityPermissionEnum::COMPLETE_EVENT), 403);
            abort_unless($event->hasEnded(), 409, 'Закрыть или повторно открыть можно только состоявшееся мероприятие.');

            abort_unless($this->supports($event), 409, 'Для этого мероприятия действует отдельный порядок завершения.');

            if ($event->isClosed() === $closed) {
                return $event;
            }

            $event->forceFill([
                'closed_at' => $closed ? now() : null,
                'closed_by_actor_id' => $closed ? $actor->id : null,
            ])->save();

            if ($closed) {
                $this->invitations->handle($event, $actor);
            }

            DB::afterCommit(static fn () => event(new EventChanged($event->id)));

            return $event->refresh();
        }, 3);
    }
}
