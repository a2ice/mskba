<?php

namespace App\Modules\VenueBooking\Application\UseCases;

use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\Venue\Application\Services\EffectiveCourtPolicy;
use App\Modules\VenueBooking\Application\DTO\VenueBookingQuoteDTO;
use App\Modules\VenueBooking\Application\Services\VenueSlotPricing;
use App\Modules\VenueBooking\Application\Services\VenuePersonalPricing;
use App\Modules\VenueBooking\Application\Services\VenuePricingRuleEvaluator;
use App\Modules\VenueBooking\Application\Services\VenueCommissionCalculator;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\VenueBooking\Domain\Models\VenueBookingQuote;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class QuoteVenueBookingHandler
{
    public function __construct(
        private VenueEventAvailability $availability,
        private FeatureFlags $features,
        private VenueSlotPricing $pricing,
        private VenuePricingRuleEvaluator $rules,
        private VenueCommissionCalculator $commissions,
        private EffectiveCourtPolicy $effectivePolicies,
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
        bool $allowHiddenCourtForExistingRequest = false,
    ): VenueBookingQuoteDTO {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $court ??= $venue->preferredPublishedCourt();
        if ($court === null || $court->venue_id !== $venue->id || $court->trashed()
            || (! $allowHiddenCourtForExistingRequest && ! $court->is_published)) {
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
        $price = $this->pricing->calculate($venue, $policy, $localStart, $durationMinutes, $scope, $court, $effective);
        if ($effective['requires_payment'] && in_array(0, $price['prices_per_step_minor'], true)) {
            throw new VenueBookingPolicyException('Для каждого платного интервала аренды должна быть задана положительная цена.');
        }
        $paymentWindow = $effective['requires_payment']
            ? ((int) ($policy->payment_window_minutes ?: 15))
            : null;
        $steps = count($price['prices_per_step_minor']);
        $rulePricing = $this->rules->evaluate(
            $venue, $court, $localStart, $durationMinutes, $courtStep, $scope,
            $price['amount_minor'],
        );
        $commissionBreakdown = $this->commissions->calculate(
            $venue, $court, $rulePricing['total_minor'], $policy->currency,
        );
        $amountMinor = $commissionBreakdown['total_minor'];
        if ($effective['requires_payment'] && $amountMinor <= 0) {
            throw new VenueBookingPolicyException('Тарифное условие не может обнулить обязательную оплату.');
        }
        $personalDiscount = $this->personalPricing->evaluate(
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
