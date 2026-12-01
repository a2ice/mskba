<?php

namespace App\Modules\Venue\Application\UseCases;

use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\VenueBooking;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Location\Application\Services\AddressDisplayFormatter;
use App\Modules\Venue\Application\DTO\VenueSearchResultDTO;
use App\Modules\Venue\Application\Services\VenueSearchCache;
use App\Modules\Venue\Application\Services\VenueCourtDiscoveryAccess;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final readonly class SearchVenuesHandler
{
    public function __construct(
        private ListVenuesHandler $listVenues,
        private VenueSearchCache $cache,
        private VenueEventAvailability $availability,
        private AddressDisplayFormatter $addressFormatter,
    ) {}

    /**
     * @return array<int, VenueSearchResultDTO>
     */
    public function handle(
        ?User $user,
        ?Actor $actor,
        ?string $query = null,
        ?int $venueId = null,
        ?string $city = null,
        ?string $street = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $radiusKm = null,
        ?VenueTypeEnum $type = null,
        ?VenueStatusEnum $status = null,
        ?int $metroStationId = null,
        ?bool $requiresPayment = null,
        ?bool $requiresBookingApproval = null,
        bool $confirmedOnly = false,
        ?VenueOperationalStatusEnum $operationalStatus = null,
        ?CarbonImmutable $startsAt = null,
        ?int $durationMinutes = null,
        VenueBookingScopeEnum $bookingScope = VenueBookingScopeEnum::WHOLE,
        int $limit = 20,
        bool $requirePublishedCourt = false,
    ): array {
        $parameters = [
            'query' => mb_strtolower(trim((string) $query)),
            'venue_id' => $venueId,
            'city' => mb_strtolower(trim((string) $city)),
            'street' => mb_strtolower(trim((string) $street)),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius_km' => $radiusKm,
            'type' => $type?->value,
            'status' => $status?->value,
            'metro_station_id' => $metroStationId,
            'requires_payment' => $requiresPayment,
            'requires_booking_approval' => $requiresBookingApproval,
            'confirmed_only' => $confirmedOnly,
            'operational_status' => $operationalStatus?->value,
            'starts_at' => $startsAt?->toIso8601String(),
            'duration_minutes' => $durationMinutes,
            'booking_scope' => $bookingScope->value,
            'limit' => max(1, min($limit, 200)),
            'require_published_court' => $requirePublishedCourt,
        ];

        $resolve = fn (): array => $this->resolve($user, $actor, $parameters);
        $documents = $confirmedOnly
            ? $this->cache->rememberResult($parameters, $resolve)
            : $resolve();

        return array_map(
            fn (array $venue): VenueSearchResultDTO => new VenueSearchResultDTO(
                id: $venue['id'],
                name: $venue['name'],
                alias: $venue['alias'],
                type: $venue['type'],
                status: $venue['status'],
                statusSlug: $venue['status_slug'],
                operationalStatus: $venue['operational_status'],
                requiresPayment: $venue['requires_payment'],
                requiresBookingApproval: $venue['requires_booking_approval'],
                shortDescription: $venue['short_description'],
                rawAddress: $venue['raw_address'],
                displayAddress: $this->addressFormatter->format($venue['raw_address']),
                latitude: $venue['latitude'],
                longitude: $venue['longitude'],
                metroStations: $venue['metro_stations'],
                tags: $venue['tags'],
                courtAccess: $venue['court_access'] ?? [],
                matchedCourt: $venue['matched_court'] ?? null,
            ),
            $documents,
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function resolve(?User $user, ?Actor $actor, array $parameters): array
    {
        $venues = collect($this->cache->documents());
        $environment = VenueTypeEnum::tryFrom((string) ($parameters['type'] ?? ''))?->discoveryEnvironment();

        $zoneMode = $environment !== null || $parameters['requires_payment'] !== null || $parameters['requires_booking_approval'] !== null;
        $timeSearch = $parameters['starts_at'] !== null && $parameters['duration_minutes'] !== null;

        if ($parameters['confirmed_only']) {
            $venues = $venues->where('status_slug', VenueStatusEnum::CONFIRMED->value)
                ->where('is_published', true);
        } else {
            $visibleIds = collect($this->listVenues->handle($user, $actor))->pluck('id')->all();
            $venues = $venues->whereIn('id', $visibleIds);
        }

        $venues = $venues
            ->when($parameters['require_published_court'] || $timeSearch, fn (Collection $items) => $items->filter(
                fn (array $venue): bool => ($venue['court_count'] ?? 0) === 0 || ($venue['published_court_count'] ?? 0) > 0))
            ->when($parameters['venue_id'], fn (Collection $items, int $value) => $items->where('id', $value))
            ->when($parameters['city'] !== '', fn (Collection $items) => $items->where('city', $parameters['city']))
            ->when($parameters['street'] !== '', fn (Collection $items) => $items->where('street', $parameters['street']))
            ->when($parameters['type'], fn (Collection $items, string $value) => $environment === null
                ? $items->where('type_slug', $value)
                : $items->filter(fn (array $venue): bool =>
                    in_array($environment->value, $venue['court_environments'] ?? [], true)))
            ->when($parameters['status'], fn (Collection $items, string $value) => $items->where('status_slug', $value))
            ->when(! $zoneMode && $parameters['operational_status'], fn (Collection $items) => $items->where('operational_status', $parameters['operational_status']))
            ->when($parameters['metro_station_id'], fn (Collection $items, int $value) => $items->filter(
                fn (array $venue): bool => in_array($value, $venue['metro_station_ids'], true),
            ))
            // Catalogue searches include closed courts; availability searches retain open-only eligibility.
            ->map(function (array $venue) use ($parameters, $environment, $zoneMode, $timeSearch): array {
                if (! $timeSearch) {
                    $venue['court_access'] = $venue['catalog_court_access'] ?? $venue['court_access'];
                }
                $venue['matched_court'] = $zoneMode ? VenueCourtDiscoveryAccess::select(
                    $venue['court_access'],
                    $environment?->value,
                    $parameters['requires_payment'],
                    $parameters['requires_booking_approval'],
                    $parameters['operational_status'],
                ) : null;

                return $venue;
            })
            ->filter(fn (array $venue): bool => ! $zoneMode || $venue['matched_court'] !== null)
            ->when($parameters['query'] !== '', fn (Collection $items) => $items->filter(
                fn (array $venue): bool => str_contains($venue['search_text'], $parameters['query']),
            ));

        $hasRadius = $parameters['latitude'] !== null
            && $parameters['longitude'] !== null
            && $parameters['radius_km'] !== null;

        if ($hasRadius) {
            $latitude = (float) $parameters['latitude'];
            $longitude = (float) $parameters['longitude'];
            $radiusMeters = (float) $parameters['radius_km'] * 1000;

            $venues = $venues
                ->map(function (array $venue) use ($latitude, $longitude): array {
                    $venue['distance_meters'] = $this->distanceMeters(
                        $latitude,
                        $longitude,
                        isset($venue['latitude']) ? (float) $venue['latitude'] : null,
                        isset($venue['longitude']) ? (float) $venue['longitude'] : null,
                    );

                    return $venue;
                })
                ->filter(fn (array $venue): bool => $venue['distance_meters'] !== null
                    && $venue['distance_meters'] <= $radiusMeters);
        }

        if ($parameters['starts_at'] !== null && $parameters['duration_minutes'] !== null) {
            $startsAt = CarbonImmutable::parse($parameters['starts_at']);
            $endsAt = $startsAt->addMinutes($parameters['duration_minutes']);
            $models = Venue::query()
                ->with(['schedule.intervals', 'schedule.exceptions.intervals', 'courts'])
                ->whereIn('id', $venues->pluck('id')->all())
                ->get()
                ->keyBy('id');
            $bookingScope = VenueBookingScopeEnum::from($parameters['booking_scope']);
            $occupiedVenueIds = VenueBooking::query()
                ->whereIn('venue_id', $models->keys()->all())
                ->whereIn('status', VenueBookingStatusEnum::occupyingValues())
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->where(function ($query) use ($bookingScope): void {
                    $query->whereNull('scope')->orWhereIn('scope', $bookingScope->conflictingValues());
                })
                ->pluck('venue_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $venues = $venues->filter(function (array $document) use ($models, $occupiedVenueIds, $startsAt, $endsAt, $bookingScope): bool {
                $venue = $models->get($document['id']);

                if ($venue === null) {
                    return false;
                }

                // Preserve the established venue-wide search for venues without
                // hidden courts. For mixed visibility only a published court can
                // satisfy the request; bookings on hidden halls do not block it.
                $visibleCourts = $venue->courts->where('is_published', true);
                if ($visibleCourts->count() !== $venue->courts->count()) {
                    $eligibleIds = collect(array_merge(
                        $document['court_access']['free'] ?? [],
                        $document['court_access']['paid'] ?? [],
                        $document['court_access']['unknown'] ?? [],
                    ))->pluck('court_id');
                    foreach ($visibleCourts->whereIn('id', $eligibleIds) as $court) {
                        if (isset($document['matched_court']) && (int) $document['matched_court']['court_id'] !== (int) $court->id) {
                            continue;
                        }
                        try {
                            $this->availability->assertAvailable($venue, $startsAt, $endsAt, scope: $bookingScope, court: $court);
                            return true;
                        } catch (InvalidArgumentException) {
                            continue;
                        }
                    }

                    return false;
                }

                if (in_array($document['id'], $occupiedVenueIds, true)) {
                    return false;
                }

                try {
                    $this->availability->assertAvailable(
                        $venue,
                        $startsAt,
                        $endsAt,
                        checkBookings: false,
                        scope: $bookingScope,
                    );

                    return true;
                } catch (InvalidArgumentException) {
                    return false;
                }
            });
        }

        $venues = $hasRadius
            ? $venues->sortBy('distance_meters')
            : $venues->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        return $venues
            ->take($parameters['limit'])
            ->values()
            ->all();
    }

    private function distanceMeters(
        float $latA,
        float $lonA,
        ?float $latB,
        ?float $lonB,
    ): ?int {
        if ($latB === null || $lonB === null) {
            return null;
        }

        $earthRadius = 6_371_000;
        $latDelta = deg2rad($latB - $latA);
        $lonDelta = deg2rad($lonB - $lonA);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($latA)) * cos(deg2rad($latB)) * sin($lonDelta / 2) ** 2;

        return (int) round($earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
