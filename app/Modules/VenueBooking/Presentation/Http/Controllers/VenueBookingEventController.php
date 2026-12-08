<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\VenueBooking\Application\UseCases\CreateEventFromConfirmedVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RescheduleBookedEventHandler;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class VenueBookingEventController extends Controller
{
    public function create(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors): Response
    {
        $actor = $actors->resolveForRequest($request);
        // Match the existing event-creation handler's requester authorization.
        abort_unless($actor !== null && $actor->user_id !== null
            && (int) $actor->user_id === (int) $venueBooking->requester_user_id, 403);
        abort_unless(
            $venueBooking->flow === 'rental'
            && $venueBooking->status === VenueBookingStatusEnum::CONFIRMED
            && $venueBooking->starts_at->isFuture(),
            409,
            'Мероприятие можно создать только до начала подтверждённой брони.',
        );
        abort_if(
            $venueBooking->event_id !== null
                || Event::query()->where('booking_id', $venueBooking->id)->exists(),
            409,
            'К этому бронированию уже привязано мероприятие.',
        );

        $venueBooking->loadMissing(['venue.schedule', 'court']);

        return ThemeResolver::page('venue-bookings.event-create', [
            'booking' => $venueBooking,
            'types' => EventTypeEnum::creatable(),
            'visibilities' => EventVisibilityEnum::cases(),
        ]);
    }

    public function store(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, CreateEventFromConfirmedVenueBookingHandler $handler): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(EventTypeEnum::creatableValues())],
            'visibility' => ['required', Rule::enum(EventVisibilityEnum::class)],
            'description' => ['nullable', 'string', 'max:10000'],
            'max_participants' => ['nullable', 'integer', 'min:2', 'max:1000'],
            'emergency_reason' => ['nullable', 'string', 'max:2000'],
            ...\App\Modules\Event\Application\Services\EventParticipationPricing::inclusionRules(),
        ]);
        try {
            $actor = $actors->resolveForRequest($request);
            $user = $actor?->user?->canonical();
            abort_if($user === null || $user->isBlocked() || $user->trashed(), 403);
            if (! app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)) {
                throw new VenueBookingTransitionException('Для создания мероприятия необходимо иметь подтверждённый контакт', 'CONTACT_REQUIRED');
            }
            $event = $handler->handle($venueBooking->id, $actor, $data);
        } catch (VenueBookingTransitionException $exception) {
            $status = match ($exception->errorCode) {
                'BOOKING_FORBIDDEN' => 403,
                'CONTACT_REQUIRED' => 422,
                default => 409,
            };

            return $request->expectsJson()
                ? response()->json(['code' => $exception->errorCode, 'message' => $exception->getMessage()], $status)
                : back()->withInput()->with('error', $exception->getMessage());
        }

        return $request->expectsJson()
            ? response()->json(['event_id' => $event->id, 'event_url' => route('events.show', $event->routeIdentifier()), 'booking_id' => $venueBooking->public_id], 201)
            : redirect()->route('events.show', $event->routeIdentifier())->with('status', 'Мероприятие создано из подтверждённой брони.');
    }

    public function reschedule(Request $request, VenueBooking $venueBooking, Event $event, CurrentActorResolver $actors, RescheduleBookedEventHandler $handler): JsonResponse|RedirectResponse
    {
        $actor = $actors->resolveForRequest($request);
        abort_unless($actor !== null && $actor->user !== null, 403);
        try {
            $handler->rejectDirectMove($venueBooking->id, $event->id, $actor);
        } catch (VenueBookingTransitionException $exception) {
            $status = $exception->errorCode === 'BOOKING_FORBIDDEN' ? 403 : 409;

            return $request->expectsJson()
                ? response()->json(['code' => $exception->errorCode, 'message' => $exception->getMessage()], $status)
                : redirect()->route('account.venue-bookings.show', $venueBooking)->with('error', $exception->getMessage());
        }
    }
}
