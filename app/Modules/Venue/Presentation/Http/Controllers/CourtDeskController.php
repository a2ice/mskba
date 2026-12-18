<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Modules\Location\Application\Services\AddressDisplayFormatter;

use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Venue\Application\Services\EffectiveVenueHours;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CourtDeskController
{
    public function __invoke(Request $request, int $court, VenueAccessResolver $access, EffectiveVenueHours $hours): JsonResponse
    {
        $room = VenueCourt::query()->with('venue.location.address')->findOrFail($court);
        $venue = $room->venue;
        abort_unless($room->isPublished() && $venue && $access->canView($request->user(), $venue), 404);
        $address = $venue->location?->address;
        $today = CarbonImmutable::today(config('app.timezone'));
        $result = [
            'venue' => $venue->id, 'court' => $room->id, 'name' => $venue->name, 'room' => $room->name,
            'address' => app(AddressDisplayFormatter::class)->format(
                $address?->full_address ?: $venue->raw_address, $address?->city, $address?->street, $address?->building,
            ),
            'courtUrl' => route('venues.courts.show', [$venue->routeIdentifier(), $room->routeIdentifier()]),
            'venueUrl' => route('venues.show', $venue->routeIdentifier()),
            'scheduleUrl' => route('venues.schedule.day', $venue->id),
            'draftUrl' => route('events.drafts.store'),
            'favoriteUrl' => route('favorites.toggle'), 'statusUrl' => route('favorites.status'),
            'viewer' => $request->user()?->canonical()?->id,
            'today' => $today->toDateString(), 'zone' => config('app.timezone'),
            'types' => [], 'scopes' => [],
        ];
        foreach (EventTypeEnum::creatable() as $type) {
            $result['types'][$type->value] = $type->label();
        }
        foreach (VenueBookingScopeEnum::cases() as $scope) {
            if ($room->allowsScope($scope === VenueBookingScopeEnum::WHOLE)) {
                $result['scopes'][$scope->value] = $scope->label();
            }
        }
        if ($request->boolean('hours')) {
            $venue->load('schedule.intervals', 'schedule.exceptions.intervals');
            $room->load('schedule');
            $monday = $today->startOfWeek(1);
            $result['hours'] = [];
            for ($day = 0; $day < 7; $day++) {
                $intervals = $hours->intervals($venue, $room, $monday->addDays($day), false, false);
                $result['hours'][] = $intervals?->map(fn ($row) =>
                    substr($row->starts_at, 0, 5).'–'.substr($row->ends_at, 0, 5)
                )->values()->all();
            }
        }
        if ($request->boolean('nearby')) {
            $result['nearby'] = is_numeric($address?->latitude) && is_numeric($address?->longitude)
                ? $this->nearby($venue, (float) $address->latitude, (float) $address->longitude)
                : null;
        }
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    private function nearby(Venue $venue, float $lat, float $lng): array
    {
        // Great-circle distance in km, not travel time. Clamp round-off at identical coordinates.
        $distance = '6371 * acos(least(1.0, greatest(-1.0, sin(radians(?)) * sin(radians(a.latitude))
            + cos(radians(?)) * cos(radians(a.latitude)) * cos(radians(a.longitude - ?)))))';
        $bindings = [$lat, $lat, $lng];
        return Venue::query()->join('locations as l', 'l.id', '=', 'venues.location_id')
            ->join('addresses as a', 'a.id', '=', 'l.address_id')
            ->where('venues.id', '<>', $venue->id)->whereNull('venues.canonical_venue_id')
            ->where('venues.is_published', true)->where('venues.status', VenueStatusEnum::CONFIRMED->value)
            ->whereBetween('a.latitude', [$lat - 0.091, $lat + 0.091])->whereNotNull('a.longitude')
            ->select(['venues.id', 'venues.alias', 'venues.name', 'a.full_address', 'a.city', 'a.street', 'a.building'])
            ->selectRaw($distance.' as km', $bindings)->whereRaw($distance.' <= 10', $bindings)
            ->orderBy('km')->orderBy('venues.id')->limit(5)->get()
            ->map(fn (Venue $item) => [
                'name' => $item->name, 'address' => app(AddressDisplayFormatter::class)->format($item->full_address, $item->city, $item->street, $item->building),
                'km' => round((float) $item->km, 2), 'url' => route('venues.show', $item->routeIdentifier()),
            ])->all();
    }
}
