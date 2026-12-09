<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus as Status;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim as Claim;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use App\Modules\VenueIntegration\Domain\Models\ExternalAvailabilitySnapshot;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Occupancy is corroboration, not a provider booking ID or proof of ownership. */
final class ExternalClaimSourceReconciliation
{
    public const BOOKED = 'booked';
    public const DISCREPANCY = 'discrepancy';
    public const UNKNOWN = 'unknown';
    public const CHANGED = 'source_changed';

    public static function label(?string $state): ?string
    {
        return match ($state) {
            self::BOOKED => 'По последней сверке интервал занят в источнике',
            self::DISCREPANCY => 'Занятость в источнике изменилась. Требуется сверка.',
            self::UNKNOWN => 'Источник не подтверждает весь интервал. Требуется сверка.',
            self::CHANGED => 'Источник расписания изменился. Требуется сверка.',
            default => null,
        };
    }

    /** Called with venue/court locks in the confirmation transaction. */
    public function initialize(Claim $claim, VenueCourt $court): void
    {
        $snapshot = app(AppliedImportedCourtAvailability::class)->activeFor($court)?->snapshot;
        if ($snapshot === null) return;
        $claim->source_id = $snapshot->venue_integration_source_id;
        $claim->source_snapshot_id = $snapshot->id;
        $claim->source_check_state = $this->state($claim, $snapshot);
    }

    private function state(Claim $claim, ExternalAvailabilitySnapshot $snapshot): string
    {
        if ((int) $claim->source_id !== (int) $snapshot->venue_integration_source_id
            || $snapshot->timezone !== config('app.timezone')) return self::CHANGED;
        $start = $claim->starts_at;
        $end = $claim->ends_at;
        $slots = $snapshot->slots()->where('starts_at', '<', $end->utc()->toIso8601String())
            ->where('ends_at', '>', $start->utc()->toIso8601String())->orderBy('starts_at')->get();
        $facts = $slots->map(fn ($row) => [
            'start' => $row->starts_at->getTimestamp(), 'end' => $row->ends_at->getTimestamp(),
            'status' => $row->status, 'fresh' => (bool) $row->day_complete && ! $snapshot->slotIsStale($row),
        ]);
        if (ExternalRentalClaimEvidence::covers($facts, $start->getTimestamp(), $end->getTimestamp())) return self::BOOKED;
        // A fresh explicit contrary observation matters even for partial coverage.
        if ($facts->contains(fn ($fact) => $fact['fresh'] && in_array($fact['status'], ['available', 'unavailable'], true))) return self::DISCREPANCY;
        return self::UNKNOWN;
    }

    /** Only an applied snapshot may change the diagnostic. Never release a booking. */
    public function applied(ExternalAvailabilitySnapshot $snapshot, ?array $changedIntervals = null): void
    {
        if (DB::transactionLevel() === 0) throw new LogicException('Source reconciliation requires the import transaction.');
        $claims = Claim::query()->where('venue_id', $snapshot->venue_id)->where('venue_court_id', $snapshot->venue_court_id)
            ->where('status', Status::CONFIRMED->value)->whereNotNull('source_id')->where('ends_at', '>', now())
            ->whereHas('record.booking', fn ($query) => $query->where('status', 'confirmed'))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($claims as $claim) {
            if ((int) $claim->source_snapshot_id === (int) $snapshot->id) continue;
            if ($changedIntervals !== null && ! collect($changedIntervals)->contains(function (array $cell) use ($claim): bool {
                $start = \Carbon\CarbonImmutable::parse($cell['date'], 'Europe/Moscow')->startOfDay();
                return $start->addMinutes($cell['start'])->lt($claim->ends_at)
                    && $start->addMinutes($cell['end'])->gt($claim->starts_at);
            })) continue;
            $prior = ExternalAvailabilitySnapshot::query()->find($claim->source_snapshot_id);
            // Do not clear warnings based on a delayed or replayed older observation.
            if ($prior && (int) $prior->venue_integration_source_id === (int) $snapshot->venue_integration_source_id
                && \Carbon\CarbonImmutable::parse(data_get($snapshot->diagnostic, 'latest_observed_at', $snapshot->observed_at))
                    ->lt(\Carbon\CarbonImmutable::parse(data_get($prior->diagnostic, 'latest_observed_at', $prior->observed_at)))) continue;
            $old = $claim->source_check_state;
            $state = $this->state($claim, $snapshot);
            $claim->forceFill(['source_snapshot_id' => $snapshot->id, 'source_check_state' => $state])->save();
            if ($old !== $state) {
                app(VenueExternalRentalClaims::class)->recordSourceCheck($claim, $old);
            }
        }
    }
}
