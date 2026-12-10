<?php

namespace App\Modules\VenueBooking\Application\UseCases;

use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\DTO\VenueBookingQuoteDTO;
use App\Modules\VenueBooking\Application\Services\VenueSlotPricing;
use App\Modules\VenueBooking\Application\Services\VenueRentalIntervalPolicy;
use App\Modules\VenueBooking\Application\Services\VenuePersonalPricing;
use App\Modules\VenueBooking\Application\Services\VenuePricingRuleEvaluator;
use App\Modules\VenueBooking\Application\Services\VenueCommissionCalculator;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Models\VenueBookingQuote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class QuoteVenueBookingHandler
{
    public function __construct(
        private VenueEventAvailability $availability,
        private VenueSlotPricing $pricing,
        private VenuePricingRuleEvaluator $rules,
        private VenueCommissionCalculator $commissions,
        private VenueRentalIntervalPolicy $intervalPolicy,
        private VenuePersonalPricing $personalPricing,
    ) {}

    public function handle(
        Venue $venue,
        CarbonImmutable $startsAt,
        int $durationMinutes,
        VenueBookingScopeEnum $scope,
        ?User $user = null,
        ?VenueCourt $court = null,
        ?string $couponCode = null,
    ): VenueBookingQuoteDTO {
        return $this->calculate($venue, $startsAt, $durationMinutes, $scope, $user, $court, $couponCode, true);
    }

    /** Same current price and availability, without issuing a usable quote. */
    public function preview(Venue $venue, CarbonImmutable $startsAt, int $durationMinutes,
        VenueBookingScopeEnum $scope, ?User $user = null, ?VenueCourt $court = null): array
    {
        $result = $this->calculate($venue, $startsAt, $durationMinutes, $scope, $user, $court, null, false);
        return ['amount_minor' => $result->amountMinor, 'currency' => $result->currency,
            'starts_at' => $result->startsAt->toIso8601String(), 'ends_at' => $result->endsAt->toIso8601String()];
    }

    private function calculate(Venue $venue, CarbonImmutable $startsAt, int $durationMinutes,
        VenueBookingScopeEnum $scope, ?User $user, ?VenueCourt $court, ?string $couponCode, bool $persist): VenueBookingQuoteDTO
    {
        ['court' => $court, 'policy' => $policy, 'effective' => $effective,
            'venueStep' => $venueStep, 'courtStep' => $courtStep,
            'minimumDuration' => $minimumDuration, 'maximumDuration' => $maximumDuration,
            'timezone' => $timezone, 'localStart' => $localStart,
            'normalizedStart' => $normalizedStart, 'endsAt' => $endsAt,
            'databaseTimezone' => $databaseTimezone] = $this->intervalPolicy->validate(
                $venue, $startsAt, $durationMinutes, $scope, $court,
            );

        try {
            $this->availability->assertAvailable(
                $venue,
                $normalizedStart->setTimezone($databaseTimezone),
                $endsAt->setTimezone($databaseTimezone),
                scope: $scope,
                court: $court,
                allowEndAtMidnight: true,
            );
        } catch (InvalidArgumentException $exception) {
            throw new VenueBookingPolicyException($exception->getMessage(), previous: $exception);
        }

        $priceColumn = $scope === VenueBookingScopeEnum::WHOLE
            ? 'whole_price_per_step_minor'
            : 'half_price_per_step_minor';
        $courtBase = $court->{$priceColumn};
        $fallbackPricePerStep = ! $effective['requires_payment'] ? 0
            : (int) ($courtBase ?? ((int) $policy->{$priceColumn} * intdiv($courtStep, $venueStep)));
        $commissionContext = $this->commissions->prepare($venue, $court);
        $campusDirect = $commissionContext['campus_direct'] ?? false;
        if ($campusDirect) {
            // Imported Campus prices must never be replaced by a local venue
            // minimum, a discount or a manually configured tariff.
            $import = app(\App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability::class)->activeFor($court);
            $snapshot = $import?->snapshot;
            if ($scope !== VenueBookingScopeEnum::WHOLE || $snapshot?->provider !== 'Campus' || $policy->currency !== 'RUB') {
                throw new VenueBookingPolicyException('Для Campus недоступен выбранный формат аренды.');
            }
            $rows = $snapshot->slots()->where('starts_at', '<', $endsAt->utc()->toIso8601String())
                ->where('ends_at', '>', $localStart->utc()->toIso8601String())->orderBy('starts_at')->get();
            $prices = [];
            for ($offset = 0; $offset < $durationMinutes; $offset += $courtStep) {
                $start = $localStart->addMinutes($offset);
                $cell = \App\Modules\VenueIntegration\Application\Services\FindSportGrid::project($rows, $start, $start->addMinutes($courtStep));
                if ($cell['status'] !== 'available' || $cell['price_minor'] === null || $cell['price_minor'] <= 0) {
                    throw new VenueBookingPolicyException('Нет подтверждённой стоимости аренды Campus.');
                }
                $prices[] = $cell['price_minor'];
            }
            $price = ['amount_minor' => array_sum($prices), 'prices_per_step_minor' => $prices, 'uses_custom_prices' => true];
        } else {
            $price = $this->pricing->calculate($venue, $policy, $localStart, $durationMinutes, $scope, $court, $effective);
        }
        if ($effective['requires_payment'] && in_array(0, $price['prices_per_step_minor'], true)) {
            throw new VenueBookingPolicyException('Для каждого платного интервала аренды должна быть задана положительная цена.');
        }
        $paymentWindow = $effective['requires_payment']
            ? ((int) ($policy->payment_window_minutes ?: 15))
            : null;
        $steps = count($price['prices_per_step_minor']);
        $rulePricing = $campusDirect ? ['total_minor' => $price['amount_minor'], 'adjustments' => []] : $this->rules->evaluate(
            $venue, $court, $localStart, $durationMinutes, $courtStep, $scope,
            $price['amount_minor'],
        );
        $commissionBreakdown = $this->commissions->calculate(
            $venue, $court, $rulePricing['total_minor'], $policy->currency, $commissionContext,
        );
        $amountMinor = $commissionBreakdown['total_minor'];
        if ($effective['requires_payment'] && $amountMinor <= 0) {
            throw new VenueBookingPolicyException('Тарифное условие не может обнулить обязательную оплату.');
        }
        $personalDiscount = $campusDirect ? null : $this->personalPricing->evaluate(
            $venue, $court, $user, $localStart, $durationMinutes, $scope,
            $amountMinor, $policy->currency, $couponCode,
        );
        $amountMinor = $personalDiscount['final_amount_minor'] ?? $amountMinor;
        $generatedAt = CarbonImmutable::now('UTC');
        $validUntil = $generatedAt->addMinutes($policy->quote_validity_minutes);
        $publicId = (string) Str::uuid();
        $snapshot = [
            'schema_version' => $personalDiscount === null ? 4 : 5,
            'policy' => [
                'id' => $policy->id,
                'version' => $policy->version,
                'allows_whole' => $policy->allows_whole,
                'allows_halves' => $policy->allows_halves,
                'time_step_minutes' => $courtStep,
                'venue_time_step_minutes' => $venueStep,
                'minimum_duration_minutes' => $minimumDuration,
                'maximum_duration_minutes' => $maximumDuration,
                'minimum_lead_time_minutes' => (int) $effective['minimum_lead_time_minutes'],
                'maximum_advance_days' => (int) $effective['maximum_advance_days'],
                'requires_payment' => $effective['requires_payment'],
                'requires_booking' => $effective['requires_booking'],
                'requires_booking_approval' => $effective['requires_booking_approval'],
                'court_rental_enabled' => $effective['rental_enabled'],
                'hold_duration_minutes' => $policy->hold_duration_minutes,
                // One authoritative policy value; external provider is merely the evidence source.
                'external_hold_required' => (bool) config('features.venue_rental.external_holds', false)
                    && ($policy->external_hold_required
                        || \App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport::query()
                            ->where('venue_court_id', $court->id)->exists()),
                'hold_verification_method' => $policy->hold_verification_method,
                'hold_verified_at' => $policy->hold_verified_at?->toIso8601String(),
                'invoice_workflow' => (bool) config('features.venue_rental.invoices', false)
                    && (bool) $effective['requires_payment'],
                'buyer_postpay_allowed' => $policy->buyer_postpay_allowed,
                'agent_portal_postpay_allowed' => $policy->agent_portal_postpay_allowed,
                'portal_venue_postpay_allowed' => $policy->portal_venue_postpay_allowed,
                'agent_portal_self_attestation_allowed' => $policy->agent_portal_self_attestation_allowed,
                'allows_hold_extension' => $policy->allows_hold_extension,
                'maximum_hold_extension_minutes' => $policy->maximum_hold_extension_minutes,
                'payment_window_minutes' => $paymentWindow,
                'cancellation_before_minutes' => $policy->cancellation_before_minutes,
            ],
            'request' => [
                'venue_id' => $venue->id,
                'venue_court_id' => $court->id,
                'venue_court_name' => $court->name,
                'venue_court_alias' => $court->alias,
                'court_hoops_count' => $court->hoops_count,
                'court_surface_type' => $court->surface_type?->value,
                'court_allows_whole' => $court->allows_whole,
                'court_allows_halves' => $court->allows_halves,
                'scope' => $scope->value,
                'starts_at' => $normalizedStart->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
                'timezone' => $timezone,
            ],
            'pricing' => [
                'formula' => $rulePricing['adjustments'] !== []
                    ? 'apply_published_rules(sum(prices_per_step_minor))'
                    : ($price['uses_custom_prices'] ? 'sum(prices_per_step_minor)' : 'steps * price_per_step_minor'),
                'steps' => $steps,
                'price_per_step_minor' => (int) $fallbackPricePerStep,
                'prices_per_step_minor' => $price['prices_per_step_minor'],
                'uses_custom_prices' => $price['uses_custom_prices'],
                'amount_minor' => $amountMinor,
                'base_amount_minor' => $price['amount_minor'],
                'subtotal_after_rules_minor' => $rulePricing['total_minor'],
                'commissions' => $commissionBreakdown,
                ...($personalDiscount === null ? [] : ['personal_discount' => $personalDiscount]),
                'rule_adjustments' => $rulePricing['adjustments'],
                'currency' => $policy->currency,
                'court_id' => $court->id,
                'venue_step_minutes' => $venueStep,
                'court_step_minutes' => $courtStep,
            ],
            'generated_at' => $generatedAt->toIso8601String(),
            'valid_until' => $validUntil->toIso8601String(),
        ];

        if ($persist) {
            VenueBookingQuote::query()->create([
                'public_id' => $publicId,
                'venue_id' => $venue->id,
                'venue_court_id' => $court->id,
                'policy_version_id' => $policy->id,
                'quoted_for_user_id' => $user?->canonical()->id,
                'scope' => $scope,
                'starts_at' => $normalizedStart->setTimezone($databaseTimezone),
                'ends_at' => $endsAt->setTimezone($databaseTimezone),
                'amount_minor' => $amountMinor,
                'currency' => $policy->currency,
                'hold_duration_minutes' => $policy->hold_duration_minutes,
                'payment_window_minutes' => $paymentWindow,
                'requires_payment' => $effective['requires_payment'],
                'snapshot' => $snapshot,
                'valid_until' => $validUntil->setTimezone($databaseTimezone),
            ]);
        }

        return new VenueBookingQuoteDTO(
            publicId: $publicId,
            policyVersionId: $policy->id,
            policyVersion: $policy->version,
            scope: $scope,
            startsAt: $normalizedStart,
            endsAt: $endsAt,
            amountMinor: $amountMinor,
            currency: $policy->currency,
            requiresPayment: $effective['requires_payment'],
            holdDurationMinutes: $policy->hold_duration_minutes,
            paymentWindowMinutes: $paymentWindow,
            validUntil: $validUntil,
            commissionBreakdown: $commissionBreakdown,
            personalDiscount: $personalDiscount,
        );
    }
}
