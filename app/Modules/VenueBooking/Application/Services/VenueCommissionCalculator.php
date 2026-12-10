<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCommissionPolicy;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\Venue\Domain\Models\VenueCourtCommissionPolicy;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;

/**
 * COMMISSION SOURCE: price after published tariff rules.
 * Portal and selected-agent surcharges are independently calculated from the
 * same subtotal (never compounded); they are NOT evidence of received money.
 * No fee on free venues, and no implicit fee from staff memberships.
 */
final class VenueCommissionCalculator
{
    /**
     * @return array{
     *   provider_amount_minor:int,portal_fee_minor:int,agent_fee_minor:int,
     *   total_minor:int,basis:string,portal:array<string,mixed>,agent:array<string,mixed>|null
     * }
     */
    public function calculate(Venue $venue, VenueCourt $court, int $subtotalMinor, string $currency, ?array $context = null): array
    {
        if ($subtotalMinor < 0 || $subtotalMinor > 1000000000000) {
            throw new VenueBookingPolicyException('Некорректная исходная стоимость аренды.');
        }

        $context ??= $this->prepare($venue, $court);
        ['resolved' => $resolved, 'venuePolicy' => $venuePolicy, 'courtPolicy' => $courtPolicy, 'assignment' => $assignment] = $context;
        $global = $resolved['policy'];

        $portal = [
            'source' => $resolved['source'],
            'policy_id' => $global?->id,
            'version' => $global?->version ?? 0,
            'mode' => $global?->mode ?? 'none',
            'value' => $global?->value ?? 0,
            'currency' => $global?->currency ?? 'RUB',
        ];

        if ($venuePolicy?->mode_override !== null) {
            $portal = [
                'source' => 'venue',
                'policy_id' => $venuePolicy->id,
                'version' => $venuePolicy->version,
                'mode' => $venuePolicy->mode_override,
                'value' => $venuePolicy->value_override ?? 0,
                'currency' => $venuePolicy->currency,
            ];
        }
        if ($courtPolicy?->mode_override !== null) {
            $portal = [
                'source' => 'court',
                'policy_id' => $courtPolicy->id,
                'version' => $courtPolicy->version,
                'mode' => $courtPolicy->mode_override,
                'value' => $courtPolicy->value_override ?? 0,
                'currency' => $courtPolicy->currency,
            ];
        }

        $allFeesDisabled = (bool) ($venuePolicy?->disable_all_commissions ?? false);
        $allFeesSource = $allFeesDisabled ? 'venue' : 'default';
        if ($courtPolicy?->disable_all_commissions_override !== null) {
            $allFeesDisabled = (bool) $courtPolicy->disable_all_commissions_override;
            $allFeesSource = 'court';
        }

        // Campus imported rates are a direct provider price. No portal or
        // agent surcharge; preserve the saved policies for other sources.
        if (($context['campus_direct'] ?? false) === true) {
            $allFeesDisabled = true;
            $allFeesSource = 'campus_direct';
        }

        $portalFee = $allFeesDisabled ? 0 : $this->fee($subtotalMinor, $currency, $portal);
        $agent = null;
        $agentFee = 0;

        if (! $allFeesDisabled && $venuePolicy?->selected_agent_id !== null) {
            if ($assignment !== null && (int) $assignment->venue_id === (int) $venue->id
                && $assignment->is_active && $assignment->user !== null
                && $assignment->user->isConfirmed() && ! $assignment->user->isBlocked()
                && ! $assignment->user->trashed()) {
                $agent = [
                    'assignment_id' => $assignment->id,
                    'user_id' => $assignment->user_id,
                    'version' => $assignment->version,
                    'mode' => $assignment->mode,
                    'value' => $assignment->value,
                    'currency' => $assignment->currency,
                ];
                $agentFee = $this->fee($subtotalMinor, $currency, $agent);
            }
        }

        $total = $subtotalMinor + $portalFee + $agentFee;
        if ($total > 1000000000000) {
            throw new VenueBookingPolicyException('Итоговая стоимость с комиссиями превышает допустимую.');
        }

        return [
            'provider_amount_minor' => $subtotalMinor,
            'portal_fee_minor' => $portalFee,
            'agent_fee_minor' => $agentFee,
            'total_minor' => $total,
            'basis' => 'price_after_tariff_rules',
            'portal' => $portal,
            'agent' => $agent,
            'all_fees' => [
                'disabled' => $allFeesDisabled,
                'source' => $allFeesSource,
                'venue_policy_version' => $venuePolicy?->version,
                'court_policy_version' => $courtPolicy?->version,
            ],
        ];
    }

    /** Reuse one policy read across the cells of a read-only day projection. */
    public function prepare(Venue $venue, VenueCourt $court): array
    {
        $resolved = PortalCommissionScopes::resolve('venue', 'rental');
        $venuePolicy = VenueCommissionPolicy::query()->where('venue_id', $venue->id)->first();
        $courtPolicy = VenueCourtCommissionPolicy::query()
            ->where('venue_id', $venue->id)->where('venue_court_id', $court->id)->first();

        $assignment = $venuePolicy?->selected_agent_id !== null
            ? $venuePolicy->selectedAgent()->with('user')->first() : null;

        $campus_direct = \App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport::query()
            ->where('venue_id', $venue->id)->where('venue_court_id', $court->id)
            ->whereHas('snapshot', fn ($query) => $query->where('provider', 'Campus'))->exists();

        return compact('resolved', 'venuePolicy', 'courtPolicy', 'assignment', 'campus_direct');
    }

    /** @param array<string,mixed> $rule */
    private function fee(int $amount, string $currency, array $rule): int
    {
        if ($amount === 0 || $rule['mode'] === 'none') {
            return 0;
        }
        if ($rule['mode'] === 'fixed') {
            if ($rule['currency'] !== $currency) {
                throw new VenueBookingPolicyException('Валюта фиксированной комиссии не совпадает с валютой аренды.');
            }

            return (int) $rule['value'];
        }
        if ($rule['mode'] === 'percent') {
            return intdiv($amount * (int) $rule['value'] + 5000, 10000);
        }

        throw new VenueBookingPolicyException('Неизвестный способ расчёта комиссии.');
    }
}
