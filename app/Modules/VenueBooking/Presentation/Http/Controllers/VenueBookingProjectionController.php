<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Queries\GetBookingTimeline;
use App\Modules\VenueBooking\Application\Queries\GetVenueAvailability;
use App\Modules\VenueBooking\Application\Queries\ListOwnerBookingInbox;
use App\Modules\VenueBooking\Application\Queries\ListRequesterBookings;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Presentation\Theming\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class VenueBookingProjectionController extends Controller
{
    public function availability(Request $request, Venue $venue, GetVenueAvailability $query): JsonResponse
    {
        abort_unless($venue->isPubliclyVisible(), 404);
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'venue_court_id' => [
                'nullable',
                'integer',
                Rule::exists('venue_courts', 'id')->where(fn ($query) => $query
                    ->where('venue_id', $venue->id)
                    ->whereNull('deleted_at')),
            ],
        ]);
        $court = isset($validated['venue_court_id'])
            ? VenueCourt::query()->where('venue_id', $venue->id)->findOrFail((int) $validated['venue_court_id'])
            : null;

        try {
            return response()->json($query->handle(
                $venue,
                CarbonImmutable::parse($validated['from']),
                CarbonImmutable::parse($validated['to']),
                $court,
            ));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['code' => 'INVALID_AVAILABILITY_RANGE', 'message' => $exception->getMessage()], 422);
        }
    }

    public function requester(Request $request, CurrentActorResolver $actors, ListRequesterBookings $query): JsonResponse|Response
    {
        $actor = $actors->resolveForRequest($request);
        $personalTagFilter = \App\Modules\PersonalNotes\Presentation\Http\PersonalCatalogFilter::fromRequest($request);
        $projection = $query->handle($actor, (int) $request->integer('page', 1), (int) $request->integer('per_page', 20), $personalTagFilter->entityIds('venue_booking'));
        if (! $personalTagFilter->active()) $projection['external_claims'] = app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::class)->ownedPage($actor, (int) $request->integer('external_page', 1));

        return $this->bookingCatalogResponse($request, $projection, false, $personalTagFilter);
    }

    public function owner(Request $request, CurrentActorResolver $actors, ListOwnerBookingInbox $query): JsonResponse|Response
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'array', 'max:7'],
            'status.*' => [Rule::enum(VenueBookingStatusEnum::class)],
            'venue_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $personalTagFilter = \App\Modules\PersonalNotes\Presentation\Http\PersonalCatalogFilter::fromRequest($request);
        $projection = $query->handle(
            $actors->resolveForRequest($request), $validated['status'] ?? [],
            isset($validated['venue_id']) ? (int) $validated['venue_id'] : null,
            (int) ($validated['page'] ?? 1), (int) ($validated['per_page'] ?? 20),
            $personalTagFilter->entityIds('venue_booking'),
        );

        return $this->bookingCatalogResponse($request, $projection, true, $personalTagFilter);
    }

    private function bookingCatalogResponse(Request $request, array $projection, bool $ownerInbox, \App\Modules\PersonalNotes\Presentation\Http\PersonalCatalogFilter $personalTagFilter): JsonResponse|Response
    {
        if ($request->expectsJson()) {
            return $personalTagFilter->protect(response()->json($projection));
        }
        // The authorized projection still uses opaque public IDs. Resolve note keys only for the HTML cards.
        $noteIds = VenueBooking::query()->whereIn('public_id', array_column($projection['data'], 'booking_id'))
            ->pluck('id', 'public_id');
        return $personalTagFilter->protect(ThemeResolver::page('venue-bookings.index', compact('projection', 'ownerInbox', 'personalTagFilter', 'noteIds')));
    }

    public function timeline(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, GetBookingTimeline $query): JsonResponse
    {
        try {
            return response()->json($query->handle($venueBooking, $actors->resolveForRequest($request), (int) $request->integer('page', 1), (int) $request->integer('per_page', 30)));
        } catch (VenueBookingTransitionException $exception) {
            return response()->json(['code' => $exception->errorCode, 'message' => $exception->getMessage()], 403);
        }
    }
}
