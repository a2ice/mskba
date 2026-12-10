<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class ShowEventHandler
{
    public function __construct(private readonly EventManagementAccess $access) {}

    public function handle(string $identifier, ?Actor $actor): Event
    {
        $event = Event::query()
            ->whereRouteIdentifier($identifier)
            ->with([
                'venue.schedule',
                'venue.characteristics',
                'venue.location.address',
                'venue.location.metroStations.line',
                'venue.amenities',
                'venue.media' => fn ($query) => $query
                    ->where('collection', 'gallery')
                    ->orderByDesc('is_featured')
                    ->orderBy('sort_order')
                    ->orderBy('id'),
                'court.media' => fn ($query) => $query->where('collection', 'gallery')->orderByDesc('is_featured')->orderBy('sort_order')->orderBy('id'),
                'venue.courts' => fn ($query) => $query->published()->orderBy('sort_order')->orderBy('id'),
                'venue.courts.media' => fn ($query) => $query->where('collection', 'gallery')->orderByDesc('is_featured')->orderBy('sort_order')->orderBy('id'),
                'booking.court.media',
                'sourceBooking.court.media',
                'venueInterests',
                'venueRevisions.previousVenue',
                'venueRevisions.nextVenue',
                'venueRevisions.previousCourt',
                'venueRevisions.nextCourt',
                'organizerActor.user.profile.activeAvatar',
                'organizerActor.user.telegramAccount',
                'organizerActor.user.contacts',
                'participants.user.profile.activeAvatar',
                'participants.statusChangedByActor.user.profile',
                'participants.responsibilityPermissions',
                'primaryGame' => fn ($query) => $query->with([
                    'sides.team.logo',
                    'rosterEntries.user.profile.activeAvatar',
                    'playerStatistics',
                    'periods',
                    'tournamentMatch.tournament',
                ]),
                'games' => fn ($query) => $query
                    ->withExists(['admissions', 'actions'])
                    ->with([
                        'admissions',
                        'invitationThreads',
                        'plannedTeamA.logo',
                        'plannedTeamB.logo',
                        'sides.team.logo',
                        'rosterEntries.user.profile.activeAvatar',
                        'playerStatistics',
                        'periods',
                    ])
                    ->orderByRaw('scheduled_starts_at nulls last')
                    ->orderBy('id'),
                'media' => fn ($query) => $query
                    ->where('collection', 'event_results')
                    ->with('eventResultPhotoTags.user.profile')
                    ->orderBy('sort_order')
                    ->orderBy('id'),
            ])
            ->firstOrFail();

        if (! $this->canView($event, $actor)) {
            throw (new ModelNotFoundException)->setModel(Event::class, [$identifier]);
        }

        return $event;
    }

    public function canView(Event $event, ?Actor $actor): bool
    {
        $isPublic = in_array($event->status, [
            EventStatusEnum::PUBLISHED,
            EventStatusEnum::COMPLETED,
            EventStatusEnum::CANCELLED,
        ], true) && $event->visibility === EventVisibilityEnum::PUBLIC;
        if ($isPublic || ($actor !== null && $this->access->canManage($event, $actor))) {
            return true;
        }

        $isInvited = $event->proposed_time_options !== null
            && $event->status === EventStatusEnum::PUBLISHED
            && $actor?->user !== null
            && ! $actor->user->canonical()->trashed()
            && ! $actor->user->canonical()->isBlocked()
            && $event->participants->contains(fn ($participant) => in_array((int) $participant->user_id, $actor->user->canonical()->identityIds(), true));

        $user = $actor?->user?->canonical();
        $hasAcceptedPrivateInvitation = $event->status === EventStatusEnum::PUBLISHED
            && $user !== null && $user->isConfirmed() && ! $user->trashed() && ! $user->isBlocked()
            && $event->participants->contains(fn ($participant) => in_array((int) $participant->user_id, $user->identityIds(), true)
                && $participant->status === EventParticipantStatusEnum::CONFIRMED)
            && AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
                ->whereIn('accepted_user_id', $user->identityIds())->where('status', 'completed')->exists();

        return $isInvited || $hasAcceptedPrivateInvitation;
    }
}
