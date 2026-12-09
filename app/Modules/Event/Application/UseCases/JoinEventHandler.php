<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Social\Application\Services\SocialActionLimiter;
use App\Modules\Social\Application\Services\SocialWallService;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class JoinEventHandler
{
    public function __construct(
        private readonly EventIdentityParticipationService $identityParticipation,
        private readonly SocialActionLimiter $socialActions,
        private readonly SocialWallService $wall,
    ) {}

    public function handle(string $identifier, User $user, bool $deferEventChanged = false): Event
    {
        return $this->join($identifier, $user, $deferEventChanged, null);
    }

    /**
     * Internal entry point after the personal invitation service has locked and
     * verified issuer, recipient, context, privacy and the invitation lifecycle.
     * Never used by public RSVP controllers.
     */
    public function handleValidatedInvitation(Event $event, User $user, AccountInvitation $invitation, bool $reconfirmation = false): Event
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('Приглашение должно обрабатываться в общей транзакции.');
        }

        return $this->join($event->routeIdentifier(), $user, true, $invitation, $reconfirmation);
    }

    private function join(string $identifier, User $user, bool $deferEventChanged, ?AccountInvitation $invitation, bool $reconfirmation = false): Event
    {
        $user = $user->canonical();

        $eventId = Event::query()->whereRouteIdentifier($identifier)->firstOrFail()->id;
        $changed = false;
        $event = $this->socialActions->run($user, 'event', $eventId, 'rsvp', function () use (
            $identifier, $user, $invitation, $reconfirmation, &$changed
        ): array {
            $event = DB::transaction(function () use ($identifier, $user, $invitation, $reconfirmation, &$changed): Event {
            $event = Event::query()->whereRouteIdentifier($identifier)->lockForUpdate()->firstOrFail();

            $addressedAccess = $invitation !== null && config('features.invitations.event_participation')
                && AccountInvitation::query()->eventParticipation()
                ->whereKey($invitation->id)->where('scope_id', $event->id)
                ->whereIn('recipient_user_id', $user->identityIds())
                ->when($reconfirmation, fn ($query) => $query->where('status', 'completed')->whereIn('accepted_user_id', $user->identityIds()),
                    fn ($query) => $query->where('status', 'pending')->whereNull('accepted_user_id')->unexpired())
                ->exists();
            $planning = $addressedAccess && ! $reconfirmation
                && app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)->isPlanningContext($event);

            if (($invitation !== null && ! $addressedAccess) || ($event->status !== EventStatusEnum::PUBLISHED && ! $planning)
                || ($event->visibility !== EventVisibilityEnum::PUBLIC && ! $addressedAccess)) {
                throw new InvalidArgumentException('К этому мероприятию сейчас нельзя присоединиться.');
            }

            if (! $planning && $event->ends_at === null) {
                throw new InvalidArgumentException('Дата и время мероприятия ещё не определены.');
            }
            if ($event->isClosed() || $event->ends_at?->lessThanOrEqualTo(now())) {
                throw new InvalidArgumentException('Мероприятие уже завершилось.');
            }

            if ($invitation === null && app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)
                ->pendingReconfirmationInvitation($event, $user) !== null) {
                throw new InvalidArgumentException('Подтвердите обновлённые условия в разделе «Мои приглашения».');
            }
            $participant = $this->identityParticipation->effectiveParticipant($event, $user);

            if ($participant?->status === EventParticipantStatusEnum::CONFIRMED
                && $participant->confirmation_version === $event->participation_confirmation_version) {
                DB::table('event_participant_rsvp_sources')->where('participant_id', $participant->id)->delete();

                return $event;
            }

            $previousStatus = $participant?->status;
            // Accepting an existing invitation preserves the chosen functions.
            // Ordinary "Пойду" without an invitation is a player signup.
            $roles = $participant?->participation_roles ?: [UserParticipationRoleEnum::PLAYER->value];
            if (in_array(UserParticipationRoleEnum::PLAYER->value, $roles, true)
                && $event->max_participants !== null
                && $this->identityParticipation->confirmedIdentityCount($event) >= $event->max_participants) {
                throw new InvalidArgumentException('Все места на мероприятии уже заняты.');
            }

            $participant?->responsibilityPermissions()->delete();

            $attributes = [
                // Joining does not revoke the organizer's independent ACL.
                'role' => $participant?->role === EventParticipantRoleEnum::ORGANIZER
                    ? EventParticipantRoleEnum::ORGANIZER
                    : EventParticipantRoleEnum::PARTICIPANT,
                'participation_roles' => $roles,
                'status' => EventParticipantStatusEnum::CONFIRMED,
                'joined_at' => now(),
                'left_at' => null,
                'confirmation_version' => $event->participation_confirmation_version,
                'responsibility_status' => null,
                'responsibility_requested_by_user_id' => null,
                'responsibility_requested_at' => null,
                'responsibility_responded_at' => null,
                'status_changed_by_actor_id' => null,
                'status_changed_at' => null,
            ];

            if ($participant !== null) {
                $participant->update($attributes);
            } else {
                $event->participants()->create([
                    'user_id' => $user->id,
                    ...$attributes,
                ]);
            }

            $this->wall->appendSystem('event', $event->id, $user, 'event_rsvp_changed', [
                'from' => $previousStatus?->value,
                'to' => EventParticipantStatusEnum::CONFIRMED->value,
                'confirmation_version' => $event->participation_confirmation_version,
            ]);
            $changed = true;
            return $event->load('participants.user');
            });

            return ['changed' => $changed, 'value' => $event];
        });

        if ($changed) {
            if ($deferEventChanged && DB::transactionLevel() > 0) {
                DB::afterCommit(static fn () => event(new EventChanged($event->id)));
            } else {
                event(new EventChanged($event->id));
            }
        }

        return $event;
    }
}
