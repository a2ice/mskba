<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\VenueBooking\Application\Services\LinkExistingEventBooking;
use App\Modules\VenueBooking\Application\Services\ExternalRentalEventLinkInvitations;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;

final class ExistingEventBookingLinkController extends Controller
{
    public function fromEvent(Request $request, string $event, LinkExistingEventBooking $links): Response
    {
        $user = $this->user($request);
        $item = $links->events($user)->whereRouteIdentifier($event)->firstOrFail();
        abort_if($item->booking_id !== null || $item->booking()->exists(), 409);
        $bookings = $links->bookingsForEvent($user, $item)->whereNull('event_id')
            ->whereNotIn('id', Event::withTrashed()->whereNotNull('booking_id')->select('booking_id'))
            ->with(['venue.schedule', 'court'])->orderBy('starts_at')->paginate(15);
        return ThemeResolver::page('events.booking-link', ['linkEvent' => $item, 'linkBooking' => null, 'candidates' => $bookings,
            'canRequestExternalLink' => app(ExternalRentalEventLinkInvitations::class)->recipientFor($item, $user) !== null])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function requestExternal(Request $request, string $event, LinkExistingEventBooking $links,
        ExternalRentalEventLinkInvitations $invitations): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $item = $links->events($user)->whereRouteIdentifier($event)->firstOrFail();
        $recipient = $invitations->recipientFor($item, $user);
        abort_unless($recipient !== null, 409, 'Нет доступного представителя для согласования.');
        $row = $invitations->fromOrganizer($user, $item->id, $recipient);
        return $request->expectsJson()
            ? response()->json(['invitation_id' => $row->public_id], 201)->header('Cache-Control', 'private, no-store')
            : redirect()->route('account.invitations.show', $row->public_id)->with('status', 'Запрос отправлен представителю площадки.');
    }

    public function fromBooking(Request $request, VenueBooking $venueBooking, LinkExistingEventBooking $links): Response
    {
        $user = $this->user($request);
        $booking = $links->bookings($user)->whereNull('event_id')->findOrFail($venueBooking->id);
        abort_if(Event::withTrashed()->where('booking_id', $booking->id)->exists(), 409);
        $events = $links->events($user)->whereNull('booking_id')->whereDoesntHave('booking')->whereDoesntHave('trainingSession')
            ->with(['venue.schedule', 'court'])->latest('updated_at')->paginate(15);
        return ThemeResolver::page('events.booking-link', ['linkEvent' => null, 'linkBooking' => $booking, 'candidates' => $events])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function attachFromEvent(Request $request, string $event, LinkExistingEventBooking $links): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['booking_id' => ['required', 'integer'], 'adopt_schedule' => ['sometimes', 'boolean']]);
        $item = $links->events($user)->whereRouteIdentifier($event)->firstOrFail();
        $linked = $links->handle($user, $item->id, (int) $data['booking_id'], $request->boolean('adopt_schedule'));
        return $this->result($request, $linked, route('events.show', $linked->routeIdentifier()));
    }

    public function detachExternal(Request $request, string $event, LinkExistingEventBooking $links,
        \App\Modules\Identity\Application\Services\CurrentActorResolver $actors): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'booking_id' => ['required', 'integer', 'min:1'],
            'booking_version' => ['required', 'integer', 'min:1'],
            'detach_confirmed' => ['accepted'],
        ]);
        $item = Event::query()->whereRouteIdentifier($event)
            ->whereHas('organizerActor', fn ($query) => $query->whereIn('user_id', $user->identityIds()))->firstOrFail();
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $detached = $links->detachExternal($user, $actor, $item->id, (int) $data['booking_id'], (int) $data['booking_version']);
        return $request->expectsJson()
            ? response()->json(['event_id' => $detached->id, 'booking_id' => null])->header('Cache-Control', 'private, no-store')
            : redirect()->route('events.show', $detached->routeIdentifier())->with('status', 'Связь снята. Внешняя аренда сохранена.');
    }

    public function detachRental(Request $request, string $event, LinkExistingEventBooking $links,
        \App\Modules\Identity\Application\Services\CurrentActorResolver $actors): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'booking_id' => ['required', 'integer', 'min:1'],
            'booking_version' => ['required', 'integer', 'min:1'],
            'detach_confirmed' => ['accepted'],
        ]);
        $item = Event::query()->whereRouteIdentifier($event)
            ->whereHas('organizerActor', fn ($query) => $query->whereIn('user_id', $user->identityIds()))->firstOrFail();
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $detached = $links->detachRental($user, $actor, $item->id, (int) $data['booking_id'], (int) $data['booking_version']);

        return $request->expectsJson()
            ? response()->json(['event_id' => $detached->id, 'booking_id' => null])->header('Cache-Control', 'private, no-store')
            : redirect()->route('events.show', $detached->routeIdentifier())->with('status', 'Связь снята. Аренда сохранена.');
    }

    public function attachFromBooking(Request $request, VenueBooking $venueBooking, LinkExistingEventBooking $links): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['event_id' => ['required', 'integer'], 'adopt_schedule' => ['sometimes', 'boolean']]);
        $linked = $links->handle($user, (int) $data['event_id'], $venueBooking->id, $request->boolean('adopt_schedule'));
        return $this->result($request, $linked, route('account.venue-bookings.show', $venueBooking));
    }

    public function createDraft(Request $request, VenueBooking $venueBooking, LinkExistingEventBooking $links): Response
    {
        $user = $this->user($request);
        $booking = $links->bookings($user)->whereNull('event_id')->findOrFail($venueBooking->id);
        abort_if(Event::withTrashed()->where('booking_id', $booking->id)->exists(), 409);
        return ThemeResolver::page('events.booking-create-draft', ['booking' => $booking])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function storeDraft(Request $request, VenueBooking $venueBooking, LinkExistingEventBooking $links,
        \App\Modules\Identity\Application\Services\CurrentActorResolver $actors,
        \App\Modules\Event\Application\UseCases\CreateEventHandler $create): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $permission = \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::CREATE_EVENT;
        abort_if($user->operationalPermissions()->where('permission', $permission->value)->where('is_allowed', false)->exists(), 403);
        app(VerifiedContactOperationalPermissionGranter::class)->grantMissing($user);
        abort_unless(app(\App\Modules\Identity\Application\Services\UserOperationalPermissionChecker::class)->allows($user, $permission), 403);
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'type' => ['required', \Illuminate\Validation\Rule::in(\App\Modules\Event\Domain\Enums\EventTypeEnum::creatableValues())],
            'event_request_id' => ['required', 'uuid'],
        ]);
        $reference = $links->bookings($user)->findOrFail($venueBooking->id);
        $event = \Illuminate\Support\Facades\DB::transaction(function () use ($reference, $links, $user, $actor, $data, $create): Event {
            \App\Modules\Venue\Domain\Models\Venue::query()->whereKey($reference->venue_id)->lockForUpdate()->firstOrFail();
            $booking = $links->bookings($user)->lockForUpdate()->findOrFail($reference->id);
            abort_unless($booking->venue_id === $reference->venue_id, 409);
            if ($booking->event_id !== null) {
                $existing = Event::query()->whereKey($booking->event_id)->where('creation_key', $data['event_request_id'])
                    ->where('draft_first', true)->where('booking_id', $booking->id)->first();
                if ($existing !== null && $existing->organizerActor?->user?->canonical()->id === $user->id) {
                    return $existing;
                }
                abort(409, 'К аренде уже привязано мероприятие.');
            }
            abort_if(Event::withTrashed()->where('booking_id', $booking->id)->exists(), 409);
            // Do not repurpose an existing event created by another flow.
            abort_if(Event::withTrashed()->where('creation_key', $data['event_request_id'])->exists(), 409);
            $event = $create->handle($actor, [...$data,
                'draft_first' => true, 'event_first_funnel' => true,
                'visibility' => 'public', 'is_paid' => false,
                'venue_id' => $booking->venue_id, 'venue_court_id' => $booking->venue_court_id,
                'starts_at' => $booking->starts_at->toIso8601String(),
                'duration_minutes' => (int) $booking->starts_at->diffInMinutes($booking->ends_at),
                'booking_scope' => $booking->scope?->value ?? 'whole',
            ]);
            return $links->handle($user, $event->id, $booking->id, true);
        }, 3);
        return $this->result($request, $event, route('events.show', $event->routeIdentifier()));
    }

    private function user(Request $request): \App\Modules\Identity\Domain\Models\User
    {
        $user = $request->user()?->canonical();
        abort_unless($user !== null && ! $user->isBlocked() && ! $user->trashed()
            && app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user), 403);
        return $user;
    }

    private function result(Request $request, Event $event, string $url): RedirectResponse|JsonResponse
    {
        return $request->expectsJson()
            ? response()->json(['event_id' => $event->id, 'booking_id' => $event->booking_id])
            : redirect()->to($url)->with('status', 'Мероприятие и аренда связаны.');
    }
}
