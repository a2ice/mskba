<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\VenueBooking\Application\Services\VenuePersonalPricing;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use Carbon\CarbonImmutable;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Venue\Application\Services\PublicVenueDaySchedule;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class VenueScheduleDayController extends Controller
{
    public function __invoke(Request $request, Venue $venue, PublicVenueDaySchedule $days): JsonResponse
    {
        $isAdmin = $request->user()?->hasSystemRole(UserSystemRoleEnum::SUPERADMIN) ?? false;
        $viewerActor = app(CurrentActorResolver::class)->resolveForRequest($request);
        $mayPreview = app(VenueAccessResolver::class)->canManage(
            $request->user(), $venue, $viewerActor,
        );
        abort_unless($venue->isPubliclyVisible() || $mayPreview
            || ($venue->is_published && $isAdmin), 404);

        $data = $request->validate([
            'claim_details' => ['sometimes', 'boolean'],
            'coupon_code' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'date' => ['required', 'date_format:Y-m-d'],
            'calendar_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date', 'prohibits:search_until,preview_start,preview_duration_minutes,coupon_code'],
            'search_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
            'search_from_time' => ['required_with:search_until', 'nullable', 'date_format:H:i'],
            'search_to_time' => ['required_with:search_until', 'nullable', 'date_format:H:i'],
            'price_preview_only' => ['sometimes', 'boolean'],
            'scope' => ['sometimes', Rule::enum(VenueBookingScopeEnum::class)],
            'preview_start' => ['nullable', 'date_format:H:i', 'required_with:preview_duration_minutes'],
            'preview_duration_minutes' => ['nullable', 'integer', 'min:30', 'max:1440', 'required_with:preview_start'],
            'venue_court_id' => ['nullable', 'integer',
                Rule::exists('venue_courts', 'id')->where(fn ($query) =>
                    $query->where('venue_id', $venue->id)->whereNull('deleted_at')),
            ],
        ]);

        $court = isset($data['venue_court_id'])
            ? VenueCourt::query()->where('venue_id', $venue->id)->published()->findOrFail((int) $data['venue_court_id'])
            : ($venue->primaryCourt()->published()->first() ?? $venue->courts()->published()->firstOrFail());

        try {
            $scope = VenueBookingScopeEnum::from($data['scope'] ?? 'whole');
            if (isset($data['scope']) && ! $court->allowsScope($scope === VenueBookingScopeEnum::WHOLE)) {
                throw new InvalidArgumentException('Выбранный вариант аренды зала недоступен.');
            }
            if (isset($data['calendar_until'])) {
                $first = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], config('app.timezone'));
                $last = CarbonImmutable::createFromFormat('!Y-m-d', $data['calendar_until'], config('app.timezone'));
                if ($first->lt(CarbonImmutable::now(config('app.timezone'))->startOfDay())
                    || $last->gt($days->maximumDisplayDate($venue, $court)) || $first->diffInDays($last) > 8) {
                    throw new InvalidArgumentException('Выбери корректный диапазон не более девяти дней в пределах доступного периода.');
                }
                $refresh = $days->refreshForCourt($venue, $court);
                $pricing = $days->prepareCalendarPricing($venue, $court, $first, $last);
                $claims = $request->boolean('claim_details') && ! $request->boolean('price_preview_only')
                    ? app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::class)->calendarDetails($viewerActor, $venue, $court, $first, $last, $scope) : [];
                $calendar = [];
                for ($day = $first; $day->lte($last); $day = $day->addDay()) {
                    $result = $days->forDate($venue, $court, $day->toDateString(), null, null,
                        $request->user(), $viewerActor, $request->boolean('price_preview_only'), $scope, $refresh, $pricing);
                    // The browsing projection contains no private booking details,
                    // identifiers or links; these require a fresh single-day read.
                    $privateClaims = $request->boolean('claim_details');
                    $result['slots'] = array_map(static function (array $slot) use ($privateClaims): array {
                        $group = $slot['booking_group'];
                        $event = $group['event'] ?? null;
                        $publicEvent = ($event['public'] ?? false) === true
                            ? array_intersect_key($event, array_flip(['public', 'title', 'description', 'type', 'status', 'url', 'confirmed_count', 'max_participants']))
                                + ['participation' => array_intersect_key($event['participation'] ?? [], array_flip(['can_join', 'can_tentative', 'state']))]
                            : null;
                        return array_intersect_key($slot, array_flip(['starts_at', 'ends_at', 'status', 'selectable', 'future', 'stale', 'inquiry_allowed', 'external_claim_allowed', 'price_minor']))
                            + ($privateClaims ? ['owned_rental_allowed' => $slot['owned_rental_allowed']] : [])
                            + ['booking_group' => $group === null ? null : ['key' => $group['key'], 'event' => $publicEvent]];
                    }, $result['slots']);
                    if ($request->boolean('claim_details')) $result['external_claims'] = $claims[$day->toDateString()] ?? [];
                    $calendar[] = $result;
                }

                return response()->json(['days' => $calendar, 'venue_court_id' => $court->id, 'scope' => $scope->value])
                    ->header('Cache-Control', 'private, no-store');
            }
            // One bounded request per court. Return only the data needed to
            // summarize the search; detailed booking information is fetched
            // separately by the existing day dialog.
            if (isset($data['search_until'])) {
                $first = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], config('app.timezone'));
                $last = CarbonImmutable::createFromFormat('!Y-m-d', $data['search_until'], config('app.timezone'));
                $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
                $endClock = $data['search_to_time'] === '23:59' ? '24:00' : $data['search_to_time'];
                if ($first->lessThan($today) || $last->greaterThan($days->maximumDisplayDate($venue, $court))
                    || $first->diffInDays($last) > 8
                    || ($first->equalTo($last) && $data['search_from_time'] >= $endClock)
                    || isset($data['preview_start'])) {
                    throw new InvalidArgumentException('Выбери корректный диапазон не более девяти дней в пределах доступного периода.');
                }
                $refresh = $days->refreshForCourt($venue, $court);
                $pricing = $days->prepareCalendarPricing($venue, $court, $first, $last);
                $searchDays = [];
                for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
                    $dayResult = $days->forDate($venue, $court, $day->toDateString(), null, null,
                        $request->user(), $viewerActor, $request->boolean('price_preview_only'), $scope, $refresh, $pricing);
                    $lower = $day->equalTo($first) ? $data['search_from_time'] : '00:00';
                    $upper = $day->equalTo($last) ? $endClock : '24:00';
                    $slots = [];
                    foreach ($dayResult['slots'] as $slot) {
                        if ($slot['starts_at'] >= $lower && $slot['ends_at'] <= $upper) {
                            $slots[] = array_intersect_key($slot, array_flip(['starts_at', 'ends_at', 'status', 'selectable', 'stale', 'inquiry_allowed']));
                        }
                    }
                    $searchDays[] = array_intersect_key($dayResult, array_flip(['date', 'step_minutes',
                        'minimum_minutes', 'maximum_minutes', 'booking_enabled', 'price_preview_enabled', 'stale', 'freshness_mode', 'refresh_state', 'occupancy_requires_confirmation']))
                        + ['slots' => $slots];
                }

                return response()->json(['days' => $searchDays, 'venue_court_id' => $court->id, 'scope' => $scope->value])
                    ->header('Cache-Control', 'private, no-store');
            }
            $result = $days->forDate(
                $venue, $court, $data['date'],
                $data['preview_start'] ?? null, isset($data['preview_duration_minutes']) ? (int) $data['preview_duration_minutes'] : null,
                $request->user(), $viewerActor, $request->boolean('price_preview_only'), $scope,
            );
            if ($request->boolean('claim_details') && ! $request->boolean('price_preview_only')) {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], config('app.timezone'));
                $result['external_claims'] = app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::class)->calendarDetails($viewerActor, $venue, $court, $date, $date, $scope)[$data['date']] ?? [];
            }
            if ($result['price_preview'] !== null) {
                $baseline = $result['price_preview']['total_minor'];
                $personal = app(VenuePersonalPricing::class)->evaluate(
                    $venue, $court, $request->user(),
                    CarbonImmutable::parse($data['date'].' '.$data['preview_start'], $result['timezone']),
                    (int) $data['preview_duration_minutes'], $scope,
                    $baseline, $result['currency'] ?? $venue->bookingPolicyCurrency(), $data['coupon_code'] ?? null,
                );
                $result['price_preview'] = [
                    'total_minor' => $personal['final_amount_minor'] ?? $baseline,
                    'personal_discount' => $personal === null ? null : [
                        'original_amount_minor' => $baseline, 'reason' => $personal['reason'],
                    ],
                ];
            }
            foreach ($result['slots'] as &$slot) {
                unset($slot['pricing_breakdown'], $slot['base_price_minor']);
            }
            unset($slot);
            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (InvalidArgumentException|VenueBookingPolicyException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422)
                ->header('Cache-Control', 'no-store');
        }
    }
}
