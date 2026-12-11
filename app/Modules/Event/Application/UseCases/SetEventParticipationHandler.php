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
use App\Modules\Social\Application\Services\SocialActionLimiter;
use App\Modules\Social\Application\Services\SocialWallService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SetEventParticipationHandler
{
    public function __construct(
        private readonly EventIdentityParticipationService $identityParticipation,
        private readonly SocialActionLimiter $socialActions,
        private readonly SocialWallService $wall,
    ) {}

    public function handle(
        string $identifier,
        User $user,
        EventParticipantStatusEnum $status,
        bool $contextual = false,
        bool $deferEventChanged = false,
    ): Event {
        return $this->perform($identifier, $user, $status, $contextual, $deferEventChanged, false);
    }

    /** Internal poll writer only; not an HTTP permission or general onboarding bypass. */
    public function handleProvisionalTelegramPoll(
        string $identifier,
        User $user,
        EventParticipantStatusEnum $status,
    ): Event {
        return $this->perform($identifier, $user, $status, true, true, true);
    }

    private function perform(
        string $identifier,
        User $user,
        EventParticipantStatusEnum $status,
        bool $contextual,
        bool $deferEventChanged,
        bool $provisionalTelegramPoll,
    ): Event {
        $user = $user->canonical();

        $eventId = Event::query()->whereRouteIdentifier($identifier)->firstOrFail()->id;
        $changed = false;
        $event = $this->socialActions->run($user, 'event', $eventId, 'rsvp', function () use (
            $identifier, $user, $status, $contextual, $provisionalTelegramPoll, &$changed
        ): array {
            $event = Event::query()
                ->whereRouteIdentifier($identifier)
                ->lockForUpdate()
                ->firstOrFail();

            if ($provisionalTelegramPoll) {
                $policy = app(\App\Modules\Telegram\Application\Services\TelegramPollRsvpEligibility::class);
                abort_unless($policy->provisional($user->fresh()) && $policy->eligible($event), 403);
            } elseif ($contextual) {
                abort_unless($event->visibility === EventVisibilityEnum::PUBLIC
                    && $event->status === EventStatusEnum::PUBLISHED
                    && app(\App\Modules\Identity\Application\Services\ContextualActionIntents::class)->ready($user->fresh()), 403);
            }
            $isOrganizer = $event->organizerActor()->whereIn('user_id', $user->identityIds())->exists();
            $participant = $this->identityParticipation->effectiveParticipant($event, $user);
            $native = $event->proposed_time_options !== null;
            $acceptedInvitation = $participant !== null && config('features.invitations.event_participation')
                && \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->eventParticipation()
                    ->where('scope_id', $event->id)->whereIn('accepted_user_id', $user->identityIds())->where('status', 'completed')->exists();
            $isPublished = $event->status === EventStatusEnum::PUBLISHED
                && ($event->visibility === EventVisibilityEnum::PUBLIC || $isOrganizer || ($native && $participant !== null)
                    || ($acceptedInvitation && $participant->status === EventParticipantStatusEnum::CONFIRMED));
            $ownDraft = $native && $isOrganizer && $event->status === EventStatusEnum::DRAFT && $event->starts_at === null;
            if (! $isPublished && ! $ownDraft) {
                throw new InvalidArgumentException('Для этого мероприятия сейчас нельзя изменить участие.');
            }

            if ($event->isClosed() || $event->ends_at?->lessThanOrEqualTo(now())) {
                throw new InvalidArgumentException('После завершения мероприятия изменить участие нельзя.');
            }

            if ($participant?->role === EventParticipantRoleEnum::ORGANIZER && ! $isOrganizer) {
                throw new InvalidArgumentException('Запись организатора не соответствует владельцу мероприятия.');
            }

            if ($participant?->status === $status
                && $participant->confirmation_version === $event->participation_confirmation_version) {
                // An explicit portal reaffirmation of the same status also
                // supersedes any previous Telegram-owned RSVP.
                DB::table('event_participant_rsvp_sources')->where('participant_id', $participant->id)->delete();

                return ['changed' => false, 'value' => $event];
            }

            if ($status === EventParticipantStatusEnum::CONFIRMED
                && app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)
                    ->pendingReconfirmationInvitation($event, $user) !== null) {
                throw new InvalidArgumentException('Подтвердите обновлённые условия в разделе «Мои приглашения».');
            }
            $previousStatus = $participant?->status;
            $roles = $participant?->participation_roles ?: ['player'];
            $hadPlayerSeat = $participant?->status === EventParticipantStatusEnum::CONFIRMED
                && $participant->confirmation_version === $event->participation_confirmation_version
                && $participant->hasPlayerRole();
            if ($status === EventParticipantStatusEnum::CONFIRMED
                && ! $hadPlayerSeat
                && in_array('player', $roles, true)
                && $event->max_participants !== null
                && $this->identityParticipation->confirmedIdentityCount($event) >= $event->max_participants) {
                throw new InvalidArgumentException('Все места на мероприятии уже заняты.');
            }

            if (! $isOrganizer && $status !== EventParticipantStatusEnum::CONFIRMED) {
                $participant?->responsibilityPermissions()->delete();
            }

            $attributes = [
                'role' => $isOrganizer ? EventParticipantRoleEnum::ORGANIZER : EventParticipantRoleEnum::PARTICIPANT,
                'participation_roles' => $roles,
                'status' => $status,
                'joined_at' => $status === EventParticipantStatusEnum::CONFIRMED ? now() : null,
                'left_at' => $status === EventParticipantStatusEnum::LEFT ? now() : null,
                'confirmation_version' => $event->participation_confirmation_version,
                'status_changed_by_actor_id' => null,
                'status_changed_at' => null,
                ...($status === EventParticipantStatusEnum::CONFIRMED || $isOrganizer ? [] : [
                    'responsibility_status' => null,
                    'responsibility_requested_by_user_id' => null,
                    'responsibility_requested_at' => null,
                    'responsibility_responded_at' => null,
                ]),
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
                'to' => $status->value,
                'confirmation_version' => $event->participation_confirmation_version,
            ]);
            $changed = true;
            return ['changed' => true, 'value' => $event];
        });

        if ($changed) {
            if ($deferEventChanged && DB::transactionLevel() > 0) {
                DB::afterCommit(static fn () => event(new EventChanged($event->id)));
            } else {
                event(new EventChanged($event->id));
            }
        }

        return $event->load('participants.user');
    }
}
