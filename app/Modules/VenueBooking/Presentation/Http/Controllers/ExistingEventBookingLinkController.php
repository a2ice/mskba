<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter;
use App\Modules\VenueBooking\Application\Services\LinkExistingEventBooking;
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
        $bookings = $links->bookings($user)->whereNull('event_id')
            ->whereNotIn('id', Event::withTrashed()->whereNotNull('booking_id')->select('booking_id'))
            ->with(['venue.schedule', 'court'])->orderBy('starts_at')->paginate(15);
        return ThemeResolver::page('events.booking-link', ['linkEvent' => $item, 'linkBooking' => null, 'candidates' => $bookings])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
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

    public function attachFromBooking(Request $request, VenueBooking $venueBooking, LinkExistingEventBooking $links): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['event_id' => ['required', 'integer'], 'adopt_schedule' => ['sometimes', 'boolean']]);
        $linked = $links->handle($user, (int) $data['event_id'], $venueBooking->id, $request->boolean('adopt_schedule'));
        return $this->result($request, $linked, route('account.venue-bookings.show', $venueBooking));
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
