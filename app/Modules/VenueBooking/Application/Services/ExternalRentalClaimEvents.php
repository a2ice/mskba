<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Application\UseCases\CreateEventHandler;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\UserOperationalPermissionChecker;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus as Status;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim as Claim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** A preliminary reference never occupies time, satisfies a booking or publishes an event. */
final class ExternalRentalClaimEvents
{
    public function __construct(private VenueExternalRentalClaims $claims, private LinkExistingEventBooking $links) {}

    private function owner(Claim $claim, Actor $actor, bool $grant = false): User
    {
        abort_unless(config('features.venue_rental.booking_events') && $this->claims->side($claim, $actor) === 'from', 403);
        $user = $actor->user->canonical();
        $contacts = app(VerifiedContactOperationalPermissionGranter::class);
        abort_unless($contacts->hasVerifiedContact($user), 403);
        if ($grant) $contacts->grantMissing($user);
        abort_unless(app(UserOperationalPermissionChecker::class)->allows($user, UserOperationalPermissionEnum::CREATE_EVENT), 403);
        return $user;
    }

    /** Capture the organizer's explicit consent; moderation must not overwrite
     * an event edited while the claim was pending. Caller holds the venue lock. */
    public function contextForEvent(Event $event, Actor $actor, int $venueId, int $version, int $courtId,
        \Carbon\CarbonInterface $start, \Carbon\CarbonInterface $end, VenueBookingScopeEnum $scope, bool $adopt): array
    {
        $user = $actor->user?->canonical();
        abort_unless(config('features.venue_rental.booking_events') && $user && $user->isConfirmed()
            && !$user->isBlocked() && !$user->trashed() && !$user->isAnonymized()
            && app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)
            && $event->organizerActor()->whereIn('user_id', $user->identityIds())->exists(), 403);
        abort_unless((int) $event->venue_id === $venueId
            && $event->participation_confirmation_version === $version
            && in_array($event->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED], true)
            && !$event->isClosed() && !$event->hasEnded() && ($event->starts_at === null || $event->starts_at->isFuture())
            && $event->booking_id === null && !$event->booking()->exists() && !$event->trainingSession()->exists(), 409, 'Мероприятие изменилось или уже связано с арендой.');
        $same = (int) $event->venue_court_id === $courtId && $event->starts_at?->equalTo($start)
            && $event->ends_at?->equalTo($end) && ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE) === $scope;
        abort_unless($same || $adopt, 422, 'Подтвердите изменение даты, времени или зала мероприятия.');
        abort_if(Claim::query()->where('planned_event_id', $event->id)->exists(), 409, 'У мероприятия уже есть заявка на внешнюю аренду.');

        return ['snapshot' => $this->snapshot($event), 'adopt_schedule' => $adopt];
    }

    private function snapshot(Event $event): array
    {
        return [
            'version' => (int) $event->participation_confirmation_version,
            'venue_id' => (int) $event->venue_id, 'court_id' => $event->venue_court_id === null ? null : (int) $event->venue_court_id,
            'starts_at' => $event->starts_at?->copy()->utc()->toIso8601String(),
            'ends_at' => $event->ends_at?->copy()->utc()->toIso8601String(),
            'scope' => ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE)->value,
        ];
    }

    public function pendingForEvent(Event $event, ?User $viewer): ?array
    {
        if (!$viewer || !$event->exists || !$this->claims->available() || !config('features.venue_rental.booking_events')) return null;
        $viewer = $viewer->canonical();
        if (!$event->organizerActor()->whereIn('user_id', $viewer->identityIds())->exists()) return null;
        $claim = Claim::query()->where('planned_event_id', $event->id)->where('status', Status::PENDING->value)
            ->whereIn('requester_user_id', $viewer->identityIds())->with(['court','chain.edges'])->first();
        if (!$claim) return null;
        $edge = $claim->chain?->edges->first();
        if (!$edge || app(RentalConversationAccess::class)->side($edge, $viewer) !== 'from') return null;
        return ['claim' => $claim, 'url' => route('account.rental-conversations.show', $edge)];
    }

    public function eligible(Claim $claim): bool
    {
        if (! config('features.venue_rental.booking_events') || ! $claim->starts_at->isFuture()) return false;
        if ($claim->status === Status::PENDING) return true;
        $booking = $claim->record?->booking;
        return $claim->status === Status::CONFIRMED && $booking !== null
            && $booking->status === VenueBookingStatusEnum::CONFIRMED && $booking->event_id === null;
    }

    public function matches(Claim $claim, Event $event): bool
    {
        return $event->isPreparationDraft() && $event->booking_id === null && ! $event->booking()->exists()
            && ! $event->trainingSession()->exists()
            && (int) $event->venue_id === $claim->venue_id && (int) $event->venue_court_id === $claim->venue_court_id
            && $event->starts_at?->equalTo($claim->starts_at) && $event->ends_at?->equalTo($claim->ends_at)
            && ($event->planned_booking_scope ?? VenueBookingScopeEnum::WHOLE) === $claim->scope;
    }

    public function candidates(Claim $claim, Actor $actor): array
    {
        $user = $this->owner($claim, $actor);
        abort_unless($this->eligible($claim), 409);
        $events = $this->links->events($user)
            ->whereNull('booking_id')->whereDoesntHave('booking')->whereDoesntHave('trainingSession')
            ->where('venue_id', $claim->venue_id)->where('venue_court_id', $claim->venue_court_id)
            ->where('starts_at', $claim->starts_at)->where('ends_at', $claim->ends_at)
            ->where(fn ($query) => $query->where('planned_booking_scope', $claim->scope->value)
                ->when($claim->scope === VenueBookingScopeEnum::WHOLE, fn ($q) => $q->orWhereNull('planned_booking_scope')));
        if ($claim->status === Status::PENDING) {
            $events->where('status', EventStatusEnum::DRAFT->value)->where('draft_first', true)
                ->whereNotIn('id', Claim::query()->whereNotNull('planned_event_id')->where('id', '!=', $claim->id)->select('planned_event_id'));
        }
        $planned = $claim->plannedEvent;
        if ($planned && ! $planned->organizerActor()->whereIn('user_id', $user->identityIds())->exists()) $planned = null;
        return ['claim' => $claim, 'booking' => $claim->record?->booking, 'events' => $events->orderBy('id')->paginate(15), 'planned' => $planned,
            'canCreate' => $this->canCreate($claim), 'hasPlan' => $claim->planned_event_id !== null];
    }

    private function canCreate(Claim $claim): bool
    {
        $duration = (int) $claim->starts_at->diffInMinutes($claim->ends_at);
        return $duration >= 30 && $duration <= 480 && $duration % 30 === 0;
    }

    public function save(Claim $reference, Actor $actor, array $input): Claim
    {
        $user = $this->owner($reference, $actor, true);
        $data = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['attach', 'create', 'detach'])],
            'event_id' => ['required_if:action,attach', 'nullable', 'integer'],
            'title' => ['required_if:action,create', 'nullable', 'string', 'min:2', 'max:150'],
            'type' => ['required_if:action,create', 'nullable', Rule::in(EventTypeEnum::creatableValues())],
        ])->validate();
        return DB::transaction(function () use ($reference, $actor, $user, $data): Claim {
            Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
            $claim = Claim::query()->lockForUpdate()->findOrFail($reference->id);
            $user = $this->owner($claim, $actor);
            abort_unless($claim->version === (int) $data['version'] && $this->eligible($claim), 409, 'Заявка изменилась. Обновите страницу.');
            $previous = $claim->planned_event_id;
            abort_if($claim->planned_event_context !== null && $data['action'] !== 'detach', 409, 'Заявка связана с мероприятием.');
            if ($data['action'] === 'detach') {
                abort_unless($claim->status === Status::PENDING && $previous !== null, 409);
                $claim->planned_event_id = null;
                $claim->planned_event_context = null;
            } else {
                if ($data['action'] === 'create') {
                    abort_unless($previous === null && $this->canCreate($claim), 409, 'Для этого интервала нельзя создать черновик автоматически.');
                    $event = app(CreateEventHandler::class)->handle($actor, [
                        'title' => trim($data['title']), 'type' => $data['type'],
                        'visibility' => 'public', 'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
                        'venue_id' => $claim->venue_id, 'venue_court_id' => $claim->venue_court_id,
                        'starts_at' => $claim->starts_at->setTimezone(config('app.timezone'))->format('Y-m-d\\TH:i'),
                        'duration_minutes' => (int) $claim->starts_at->diffInMinutes($claim->ends_at),
                        'booking_scope' => $claim->scope->value,
                    ]);
                } else {
                    $event = $this->links->events($user)->lockForUpdate()->findOrFail($data['event_id']);
                }
                abort_unless($event->organizerActor()->whereIn('user_id', $user->identityIds())->exists(), 404);
                if ($claim->status === Status::PENDING) {
                    abort_unless($this->matches($claim, $event), 409, 'Место, время или вариант аренды не совпадает с черновиком.');
                    abort_if(Claim::query()->where('planned_event_id', $event->id)->where('id', '!=', $claim->id)->exists(), 409, 'Черновик уже связан с другой заявкой.');
                    $claim->planned_event_id = $event->id;
                } else {
                    $this->links->handle($user, $event->id, $claim->record->booking->id);
                    $claim->planned_event_id = null;
                }
            }
            $claim->version++;
            $claim->save();
            $this->claims->recordEventChange($claim, $actor, $previous);
            return $claim;
        });
    }

    /** Called under the venue and claim locks after the external record is verified. */
    public function complete(Claim $claim, VenueBooking $booking): bool
    {
        $eventId = $claim->planned_event_id;
        if ($eventId === null) return false;
        $context = $claim->planned_event_context;
        $claim->planned_event_id = null;
        $claim->planned_event_context = null;
        if (! config('features.venue_rental.booking_events')) return false;
        $event = Event::query()->lockForUpdate()->find($eventId);
        $user = User::query()->find($claim->requester_user_id);
        if ($context !== null) {
            if (!$event || !$user || $this->snapshot($event) != ($context['snapshot'] ?? null)
                || !$event->organizerActor()->whereIn('user_id', $user->identityIds())->exists()
                || !$user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
                || !app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)) return false;
            $creator = Actor::query()->find($claim->created_by_actor_id);
            return $creator !== null && $this->links->attachConfirmedSelection($event, $booking, $creator, (bool) ($context['adopt_schedule'] ?? false), true);
        }
        if (! $event || ! $user || ! $user->isConfirmed() || $user->isBlocked() || $user->isAnonymized()
            || ! $event->organizerActor()->whereIn('user_id', $user->identityIds())->exists()
            || ! $this->matches($claim, $event) || $booking->event_id !== null
            || ! app(UserOperationalPermissionChecker::class)->allows($user, UserOperationalPermissionEnum::CREATE_EVENT)
            || ! app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)) return false;
        // Already verified renter + exact schedule. Reuse normal independent link.
        $this->links->handle($user, $event->id, $booking->id);
        return true;
    }

    public function pendingForDraft(Event $event, ?User $viewer): ?array
    {
        if ($viewer === null || ! $event->exists || ! $event->isPreparationDraft()
            || ! $this->claims->available() || ! config('features.venue_rental.booking_events')) return null;
        $viewer = $viewer->canonical();
        $claim = Claim::query()->where('planned_event_id', $event->id)->where('status', Status::PENDING->value)
            ->whereIn('requester_user_id', $viewer->identityIds())->first();
        if (! $claim || ! $event->organizerActor()->whereIn('user_id', $viewer->identityIds())->exists()) return null;
        $edge = $claim->chain?->edges()->first();
        if (! $edge || app(RentalConversationAccess::class)->side($edge, $viewer) !== 'from') return null;
        return ['matches' => $this->matches($claim, $event), 'url' => route('account.external-rental-claims.link', $claim)];
    }
}
