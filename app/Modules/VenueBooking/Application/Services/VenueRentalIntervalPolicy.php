<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Venue\Application\Services\EffectiveCourtPolicy;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;

/** Shared rental geometry and policy checks; no occupancy decision or quote. */
final readonly class VenueRentalIntervalPolicy
{
    public function __construct(private FeatureFlags $features, private EffectiveCourtPolicy $effectivePolicies) {}

    public function validate(Venue $venue, CarbonImmutable $startsAt, int $durationMinutes,
        VenueBookingScopeEnum $scope, ?VenueCourt $court = null): array
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $court ??= $venue->primaryCourt()->first() ?? $venue->courts()->first();
        if ($court === null || $court->venue_id !== $venue->id || $court->trashed()) {
            throw new VenueBookingPolicyException('Выбранный зал недоступен.');
        }

        $policy = VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)
            ->where('active_marker', true)
            ->first();

        if ($policy === null || ! $policy->is_enabled) {
            throw new VenueBookingPolicyException('Аренда этой площадки сейчас недоступна.');
        }
        $effective = $this->effectivePolicies->resolve($venue, $court, $policy);
        if (! $effective['rental_enabled']) {
            throw new VenueBookingPolicyException('Аренда выбранного зала сейчас недоступна.');
        }

        $venueStep = (int) $policy->time_step_minutes;
        $courtStep = (int) $effective['time_step_minutes'];
        $minimumDuration = (int) $effective['minimum_duration_minutes'];
        $maximumDuration = (int) $effective['maximum_duration_minutes'];
        if ($courtStep < 5 || $courtStep > 240 || $venueStep < 1 || $courtStep % $venueStep !== 0
            || $minimumDuration < 15 || $maximumDuration < $minimumDuration
            || $maximumDuration > 1440 || $minimumDuration % $courtStep !== 0) {
            throw new VenueBookingPolicyException('Ограничения аренды зала несовместимы с условиями площадки.');
        }

        $timezone = $venue->schedule()->value('timezone') ?: config('app.timezone', 'Europe/Moscow');
        $localStart = $startsAt->setTimezone($timezone)->startOfMinute();
        $now = CarbonImmutable::now($timezone);

        if ($localStart->lessThan($now->addMinutes((int) $effective['minimum_lead_time_minutes']))) {
            throw new VenueBookingPolicyException('Не соблюдён минимальный срок до начала аренды.');
        }

        if ($localStart->greaterThan($now->addDays((int) $effective['maximum_advance_days']))) {
            throw new VenueBookingPolicyException('Дата выходит за допустимый горизонт бронирования.');
        }

        $minutesFromDayStart = $localStart->hour * 60 + $localStart->minute;
        if ($minutesFromDayStart % $courtStep !== 0) {
            throw new VenueBookingPolicyException('Начало аренды должно соответствовать шагу времени политики.');
        }

        if ($durationMinutes < $minimumDuration || $durationMinutes > $maximumDuration
            || $durationMinutes % $courtStep !== 0) {
            throw new VenueBookingPolicyException('Длительность не соответствует ограничениям политики.');
        }

        if ($scope === VenueBookingScopeEnum::WHOLE && ! $court->allows_whole) {
            throw new VenueBookingPolicyException('Аренда всего выбранного зала отключена.');
        }

        if ($scope !== VenueBookingScopeEnum::WHOLE && (! $court->supports_halves || ! $court->allows_halves)) {
            throw new VenueBookingPolicyException('Раздельная аренда выбранного зала отключена.');
        }

        $normalizedStart = $localStart->utc();
        $endsAt = $normalizedStart->addMinutes($durationMinutes);
        $databaseTimezone = (string) config('app.timezone', 'UTC');

        return compact('court', 'policy', 'effective', 'venueStep', 'courtStep',
            'minimumDuration', 'maximumDuration', 'timezone', 'localStart', 'normalizedStart', 'endsAt', 'databaseTimezone');
    }
}
