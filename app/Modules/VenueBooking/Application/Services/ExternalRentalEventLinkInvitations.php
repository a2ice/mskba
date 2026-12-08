<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An invitation records mutual consent, not participation, a contract or a payment. */
final class ExternalRentalEventLinkInvitations
{
    public function __construct(
        private readonly InvitationLifecycle $lifecycle,
        private readonly LinkExistingEventBooking $links,
        private readonly VenueCommercialAccess $commercial,
        private readonly VenueAccessResolver $access,
        private readonly CurrentActorResolver $actors,
        private readonly DirectMessageBlockService $blocks,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('features.venue_rental.rental_flow') && (bool) config('features.venue_rental.booking_events');
    }

    /** Route to an existing authorized representative; don't expose the internal roster. */
    public function recipientFor(Event $event, User $organizer): ?User
    {
        if (! $this->enabled() || $event->venue_id === null || $event->venue_court_id === null
            || ! $event->starts_at?->isFuture() || $event->ends_at === null
            || $event->booking_id !== null || $event->booking()->exists() || $event->trainingSession()->exists()
            || ! $event->organizerActor()->whereIn('user_id', $organizer->identityIds())->exists()) {
            return null;
        }
        $court = VenueCourt::query()->where('venue_id', $event->venue_id)->find($event->venue_court_id);
        if ($court === null) {
            return null;
        }
        $memberships = app(\App\Modules\Venue\Application\Services\VenueMembershipAccess::class);
        $ids = $memberships->allowedUserIdsForCourt($court, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS);
        foreach (User::query()->whereIn('id', $ids)->orderBy('id')->get() as $candidate) {
            $candidate = $candidate->canonical();
            if ($candidate->id !== $organizer->id && $this->isReady($candidate)
                && $this->canRepresent($candidate, $court) && ! $this->blocks->blockedBetween($organizer, $candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** Read candidates only after exact court ACL. Never discover private events. */
    public function representativeCandidates(User $viewer, Venue $venue, int $courtId, string $key, int $version): array
    {
        abort_unless($this->enabled(), 404);
        $viewer = $this->ready($viewer);
        $court = $venue->courts()->findOrFail($courtId);
        $this->assertRepresentative($viewer, $court);
        $record = VenueExternalRentalRecord::query()->where('record_key', $key)
            ->whereHas('booking', fn ($query) => $query->where('flow', VenueExternalRentalRecords::FLOW)
                ->where('venue_id', $venue->id)->where('venue_court_id', $courtId))
            ->with('booking')->firstOrFail();
        $booking = $record->booking;
        abort_unless($booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->starts_at->isFuture()
            && $booking->optimistic_version === $version && $booking->event_id === null, 409);
        $events = Event::query()->where('venue_id', $venue->id)->where('venue_court_id', $courtId)
            ->where('visibility', EventVisibilityEnum::PUBLIC->value)->where('status', EventStatusEnum::PUBLISHED->value)
            ->whereNull('booking_id')->whereDoesntHave('booking')->whereDoesntHave('trainingSession')
            ->where('starts_at', $booking->starts_at)->where('ends_at', $booking->ends_at)
            ->where(fn ($query) => $query->where('planned_booking_scope', $booking->scope->value)
                ->when($booking->scope === VenueBookingScopeEnum::WHOLE, fn ($q) => $q->orWhereNull('planned_booking_scope')))
            ->with('organizerActor.user')->orderBy('id')->limit(50)->get()
            ->filter(function (Event $event) use ($record, $viewer): bool {
                $owner = $event->organizerActor?->user?->canonical();
                return $owner !== null && $owner->id !== $viewer->id && $this->isReady($owner)
                    && ! $this->blocks->blockedBetween($viewer, $owner)
                    && ($record->renter_kind !== 'user' || in_array((int) $record->renter_user_id, $owner->identityIds(), true));
            })->map(fn (Event $event) => ['id' => $event->id, 'title' => $event->title])->values()->all();
        return ['venue' => $venue, 'court' => $court, 'recordKey' => $key, 'version' => $version, 'booking' => $booking, 'events' => $events];
    }

    /** The representative proposes an exact existing booking to a public event organizer. */
    public function fromRepresentative(User $issuer, int $venueId, int $courtId, string $recordKey, int $version, int $eventId): AccountInvitation
    {
        abort_unless($this->enabled(), 404);
        return DB::transaction(function () use ($issuer, $venueId, $courtId, $recordKey, $version, $eventId) {
            $venue = Venue::query()->lockForUpdate()->findOrFail($venueId);
            $court = $venue->courts()->lockForUpdate()->findOrFail($courtId);
            $issuer = $this->ready($issuer);
            $this->assertRepresentative($issuer, $court);
            $event = Event::query()->where('visibility', EventVisibilityEnum::PUBLIC->value)
                ->where('status', EventStatusEnum::PUBLISHED->value)->lockForUpdate()->findOrFail($eventId);
            $this->assertEvent($event, $court);
            $owner = $this->organizer($event);
            $this->assertPair($issuer, $owner);
            [$record, $booking] = $this->booking($court, $event, $owner, $recordKey, $version);
            return $this->issue($event, $issuer, $owner, 'representative', $record, $booking);
        }, 3);
    }

    /** Organizer requests confirmation without seeing any private rental records. */
    public function fromOrganizer(User $issuer, int $eventId, User $representative): AccountInvitation
    {
        abort_unless($this->enabled(), 404);
        $issuer = $this->ready($issuer);
        $reference = $this->links->events($issuer)->findOrFail($eventId);
        return DB::transaction(function () use ($issuer, $reference, $representative) {
            $venue = Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
            $court = $venue->courts()->lockForUpdate()->findOrFail($reference->venue_court_id);
            $event = $this->links->events($issuer)->lockForUpdate()->findOrFail($reference->id);
            $this->assertEvent($event, $court);
            $issuer = $this->organizer($event);
            $representative = $this->ready($representative);
            $this->assertRepresentative($representative, $court);
            $this->assertPair($issuer, $representative);
            return $this->issue($event, $issuer, $representative, 'organizer');
        }, 3);
    }

    public function respond(AccountInvitation $invitation, User $user, string $decision, ?string $recordKey = null, ?int $version = null): AccountInvitation
    {
        abort_unless($this->enabled() && $invitation->isExternalRentalEventLink(), 404);
        $user = $this->ready($user);
        $issuerAction = $decision === 'revoke';
        abort_unless(in_array($decision, ['accept', 'decline', 'interested', 'revoke'], true)
            && $user->isSameIdentity((int) ($issuerAction ? $invitation->created_by_user_id : $invitation->recipient_user_id)), 403);
        if ($decision !== 'accept') {
            return DB::transaction(function () use ($invitation, $user, $decision, $issuerAction) {
                $row = AccountInvitation::query()->externalRentalEventLink()->lockForUpdate()->findOrFail($invitation->id);
                abort_unless($user->isSameIdentity((int) ($issuerAction ? $row->created_by_user_id : $row->recipient_user_id)), 403);
                if (($decision === 'decline' && $row->status === 'declined') || ($decision === 'revoke' && $row->status === 'revoked')) {
                    return $row;
                }
                abort_unless($row->canManageLink() && ! $row->isExpired(), 410);
                if ($decision === 'interested') {
                    $this->lifecycle->markInterested($row);
                } else {
                    $row->forceFill($issuerAction ? ['status' => 'revoked', 'revoked_at' => now()]
                        : ['status' => 'declined', 'declined_at' => now(), 'declined_by_user_id' => $user->id])->save();
                    $this->lifecycle->event($row, $row->status, ['user_id' => $user->id]);
                }
                return $row->refresh();
            }, 3);
        }

        // Even a replay of a successful decision must be addressed to the same recipient.
        if ($invitation->status === 'completed') {
            return $invitation;
        }
        $snapshot = $this->snapshot($invitation);
        return DB::transaction(function () use ($invitation, $user, $snapshot, $recordKey, $version) {
            $venue = Venue::query()->lockForUpdate()->findOrFail($snapshot['venue_id']);
            $court = $venue->courts()->lockForUpdate()->findOrFail($snapshot['court_id']);
            $event = Event::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $row = AccountInvitation::query()->externalRentalEventLink()->lockForUpdate()->findOrFail($invitation->id);
            abort_unless($user->isSameIdentity((int) $row->recipient_user_id), 403);
            if ($row->status === 'completed') {
                return $row;
            }
            abort_unless($row->canManageLink() && ! $row->isExpired(), 410);
            $this->assertEvent($event, $court);
            abort_unless($this->eventSnapshot($event) == $snapshot['event'], 409, 'Параметры мероприятия изменились.');
            $issuer = $this->ready(User::query()->findOrFail($row->created_by_user_id));
            $recipient = $this->ready($user);
            $owner = $this->organizer($event);
            $this->assertPair($issuer, $recipient);
            if ($snapshot['direction'] === 'representative') {
                abort_unless($recipient->id === $owner->id, 403);
                $this->assertRepresentative($issuer, $court);
                $recordKey = $snapshot['record_key'];
                $version = $snapshot['booking_version'];
            } else {
                abort_unless($snapshot['direction'] === 'organizer' && $issuer->id === $owner->id, 403);
                $this->assertRepresentative($recipient, $court);
            }
            abort_unless(is_string($recordKey) && Str::isUuid($recordKey) && is_int($version) && $version > 0, 422, 'Выберите подтверждённую внешнюю аренду.');
            [$record, $booking] = $this->booking($court, $event, $owner, $recordKey, $version);
            $this->links->attachConsentedExternal($event, $booking, $row->id);
            $row->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
            $this->lifecycle->event($row, 'accepted', ['recipient_user_id' => $recipient->id, 'venue_booking_id' => $booking->id]);
            return $this->lifecycle->complete($row);
        }, 3);
    }

    public function context(AccountInvitation $row, User $viewer): array
    {
        abort_unless($row->isExternalRentalEventLink()
            && ($viewer->isSameIdentity((int) $row->recipient_user_id) || $viewer->isSameIdentity((int) $row->created_by_user_id)), 403);
        $data = $this->snapshot($row);
        $venue = Venue::query()->find($data['venue_id']);
        $court = $venue?->courts()->find($data['court_id']);
        $candidates = [];
        if ($data['direction'] === 'organizer' && $viewer->isSameIdentity((int) $row->recipient_user_id)
            && $row->canManageLink() && ! $row->isExpired() && $court !== null) {
            $actor = $this->actors->resolve($viewer, null);
            if ($actor !== null && $this->access->canEditCourtSchedule($viewer, $court, $actor)
                && $this->commercial->allowsForCourt($viewer, $court, VenuePermissionEnum::VIEW_BOOKING_REQUESTS)
                && $this->commercial->allowsForCourt($viewer, $court, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS)) {
                $event = Event::query()->find($row->scope_id);
                if ($event !== null && $this->eventSnapshot($event) == $data['event'] && $event->booking_id === null) {
                    $owner = $event->organizerActor?->user?->canonical();
                    if ($owner !== null) {
                        $records = VenueExternalRentalRecord::query()
                            ->where(fn ($query) => $query->where('renter_kind', '!=', 'user')
                                ->orWhereIn('renter_user_id', $owner->identityIds()))
                            ->whereHas('booking', fn ($query) => $query->where('flow', VenueExternalRentalRecords::FLOW)
                                ->where('venue_id', $court->venue_id)->where('venue_court_id', $court->id)
                                ->where('status', VenueBookingStatusEnum::CONFIRMED->value)->whereNull('event_id')
                                ->where('starts_at', $event->starts_at)->where('ends_at', $event->ends_at)
                                ->where('starts_at', '>', now())
                                ->where('scope', ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE)->value))
                            ->with('booking')->limit(20)->get();
                        $candidates = $records->map(fn ($record) => [
                            'key' => $record->record_key, 'version' => $record->booking->optimistic_version,
                            'label' => 'Запись №'.$record->booking->id,
                        ])->all();
                    }
                }
            }
        }
        $event = Event::query()->find($row->scope_id);
        $eventTitle = $event !== null && ($event->organizerActor()->whereIn('user_id', $viewer->identityIds())->exists()
            || ($event->visibility === EventVisibilityEnum::PUBLIC && $event->status === EventStatusEnum::PUBLISHED))
            ? $event->title : null;
        return ['direction' => $data['direction'], 'event_title' => $eventTitle, 'venue' => $venue?->name, 'court' => $court?->publicName(),
            'starts_at' => $data['event']['starts_at'], 'ends_at' => $data['event']['ends_at'],
            'scope' => $data['event']['scope'], 'candidates' => $candidates];
    }

    /** Minimal immutable context. Do not copy renter details, private notes or money. */
    private function issue(Event $event, User $issuer, User $recipient, string $direction, ?VenueExternalRentalRecord $record = null, ?VenueBooking $booking = null): AccountInvitation
    {
        $snapshot = ['direction' => $direction, 'venue_id' => (int) $event->venue_id, 'court_id' => (int) $event->venue_court_id,
            'event' => $this->eventSnapshot($event), 'record_key' => $record?->record_key, 'booking_version' => $booking?->optimistic_version];
        $pending = AccountInvitation::query()->externalRentalEventLink()->where('scope_id', $event->id)
            ->whereIn('created_by_user_id', $issuer->identityIds())->whereIn('recipient_user_id', $recipient->identityIds())
            ->where('status', 'pending')->where('expires_at', '>', now())->lockForUpdate()->get();
        foreach ($pending as $previous) {
            if ($this->snapshot($previous) == $snapshot) {
                return $previous;
            }
            // Stale proposals must not remain actionable after a changed context.
            $previous->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($previous, 'revoked', ['reason' => 'context_changed']);
        }
        $row = AccountInvitation::query()->create([
            'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', random_bytes(32)),
            'category' => 'user', 'purpose' => 'external_rental_event_link', 'scope_type' => 'event',
            'scope_id' => $event->id, 'recipient_mode' => 'canonical_user', 'recipient_user_id' => $recipient->id,
            'contact_type' => null, 'contact_value' => null, 'role' => null,
            'title' => 'Привязка аренды к мероприятию', 'status' => 'pending', 'progress' => 'created',
            'created_by_user_id' => $issuer->id, 'expires_at' => now()->addDays(7)->min($event->starts_at),
        ]);
        $this->lifecycle->event($row, 'created', $snapshot);
        $notice = app(CreateUserNotificationHandler::class)->handle(new CreateUserNotificationDTO(
            userId: $recipient->id, type: UserNotificationTypeEnum::SYSTEM,
            title: 'Привязка аренды к мероприятию', body: 'Вам поступило предложение связать существующую аренду и мероприятие.',
            actionUrl: route('account.invitations.show', $row->public_id, absolute: false), actionText: 'Рассмотреть',
            payload: ['source' => 'external_rental.event_link', 'invitation_id' => $row->id, 'delivery_channels' => ['in_app']],
        ), true);
        $row->forceFill(['sent_at' => now(), 'progress' => 'sent'])->save();
        $this->lifecycle->event($row, 'sent', ['channel' => 'in_app', 'notification_id' => $notice->id]);
        return $row;
    }

    private function snapshot(AccountInvitation $row): array
    {
        $data = $row->events()->where('event', 'created')->first()?->details;
        abort_unless(is_array($data) && isset($data['venue_id'], $data['court_id'], $data['event'], $data['direction']), 409);
        return $data;
    }

    private function eventSnapshot(Event $event): array
    {
        return ['venue_id' => (int) $event->venue_id, 'court_id' => (int) $event->venue_court_id,
            'starts_at' => $event->starts_at?->utc()->toIso8601String(), 'ends_at' => $event->ends_at?->utc()->toIso8601String(),
            'scope' => ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE)->value,
            'organizer_actor_id' => (int) $event->organizer_actor_id];
    }

    private function assertEvent(Event $event, VenueCourt $court): void
    {
        abort_unless((int) $event->venue_id === (int) $court->venue_id && (int) $event->venue_court_id === (int) $court->id
            && $event->starts_at?->isFuture() && $event->ends_at?->greaterThan($event->starts_at)
            && in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)
            && $event->booking_id === null && ! $event->booking()->exists() && ! $event->trainingSession()->exists(), 409);
    }

    private function organizer(Event $event): User
    {
        return $this->ready($event->organizerActor()->with('user')->firstOrFail()->user ?? abort(403));
    }

    private function ready(User $user): User
    {
        $user = $user->canonical()->fresh();
        abort_unless($user !== null && $this->isReady($user), 403);
        return $user;
    }

    private function isReady(User $user): bool
    {
        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user);
    }

    private function assertPair(User $issuer, User $recipient): void
    {
        abort_unless($issuer->id !== $recipient->id && ! $this->blocks->blockedBetween($issuer, $recipient), 403);
    }

    private function assertRepresentative(User $user, VenueCourt $court): void
    {
        abort_unless($this->canRepresent($user, $court), 403);
    }

    private function canRepresent(User $user, VenueCourt $court): bool
    {
        $actor = $this->actors->resolve($user, null);
        return $actor !== null && $this->access->canEditCourtSchedule($user, $court, $actor)
            && $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_BOOKING_REQUESTS)
            && $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS);
    }

    private function booking(VenueCourt $court, Event $event, User $owner, string $key, int $version): array
    {
        $record = VenueExternalRentalRecord::query()->where('record_key', $key)
            ->whereHas('booking', fn ($query) => $query->where('flow', VenueExternalRentalRecords::FLOW)
                ->where('venue_id', $court->venue_id)->where('venue_court_id', $court->id))
            ->lockForUpdate()->firstOrFail();
        $booking = $record->booking()->lockForUpdate()->firstOrFail();
        abort_unless($booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->starts_at->isFuture()
            && $booking->optimistic_version === $version && $booking->event_id === null
            && ! Event::withTrashed()->where('booking_id', $booking->id)->exists()
            && $this->links->matches($event, $booking)
            && ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE) === $booking->scope, 409);
        // No third-party rental can be claimed merely by matching time and place.
        abort_unless($record->renter_kind !== 'user' || in_array((int) $record->renter_user_id, $owner->identityIds(), true), 409);
        return [$record, $booking];
    }
}

