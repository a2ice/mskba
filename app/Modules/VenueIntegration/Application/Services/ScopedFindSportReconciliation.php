<?php

namespace App\Modules\VenueIntegration\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueIntegration\Domain\Models\ExternalAvailabilitySnapshot;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compatibility bridge: immutable composite on the existing native grid.
 * Global freshness NEVER advances on partial application. Full importer
 * remains authoritative for new coverage, geometry and rental policy.
 */
final class ScopedFindSportReconciliation
{
    public const PARSER = 'findsport-scoped-v1';
    public const CAMPUS_PARSER = 'campus-scoped-v1';

    private function key($row): string
    {
        return $row->starts_at->utc()->toIso8601String();
    }

    public static function importedExceptions(string $date, Collection $rows): array
    {
        $runs = [];
        foreach ($rows as $row) {
            if ($row->status !== 'available') {
                continue;
            }
            $start = $row->starts_at->setTimezone('Europe/Moscow')->format('H:i');
            $end = $row->ends_at->setTimezone('Europe/Moscow')->format('H:i');
            $end = $end === '00:00' ? '23:59' : $end;
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last]['ends_at'] === $start) {
                $runs[$last]['ends_at'] = $end;
            } else {
                $runs[] = ['date' => $date, 'is_closed' => false, 'starts_at' => $start, 'ends_at' => $end];
            }
        }
        return $runs === [] ? [['date' => $date, 'is_closed' => true]] : $runs;
    }

    public function plan(VenueCourtExternalScheduleImport $import, VenueCourt $court, array $candidate, array $model, array $rows): array
    {
        $base = $import->snapshot;
        $observed = CarbonImmutable::parse($candidate['observed_at']);
        $lastObserved = CarbonImmutable::parse(data_get($base->diagnostic, 'latest_observed_at', $base->observed_at));
        $freshness = min($base->freshness_ttl_seconds, config('venue_integrations.public_schedule_refresh_enabled', false) ? FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS : PHP_INT_MAX);
        if (! in_array($base->provider, ['FindSport', 'Campus'], true)
            || ! $base->complete || ! $candidate['complete']
            || $observed->addSeconds($freshness)->lt(now()) || $observed->lt($lastObserved)
            || $candidate['step_minutes'] !== $base->step_minutes || $candidate['minimum_minutes'] !== $base->minimum_minutes
            || $model['step'] % $base->step_minutes !== 0 || $model['currency'] !== 'RUB') {
            return [];
        }
        $schedule = $court->schedule()->first();
        if ($schedule === null) {
            return [];
        }
        $old = $base->slots()->orderBy('starts_at')->get()->groupBy(fn ($row) => $row->local_date->toDateString());
        $incoming = collect($candidate['rows'])->map(fn ($row) => (object) [
            ...$row, 'starts_at' => CarbonImmutable::parse($row['starts_at']), 'ends_at' => CarbonImmutable::parse($row['ends_at']),
        ])->keyBy(fn ($row) => $this->key($row));
        $prices = $court->calendarSlotPrices()->whereBetween('date', [$model['from'], $model['to']])->get()
            ->keyBy(fn ($row) => $row->date->toDateString().'|'.substr($row->starts_at, 0, 5));
        $cells = collect($model['days'])->flatMap(fn ($day) => collect($day['slots'])->mapWithKeys(fn ($cell) => [$day['date'].'|'.$cell['start'] => $cell])->all());
        $validDates = [];
        $plan = [];
        foreach ($rows as $row) {
            if ((! $row['changed'] && ! ($row['refresh_needed'] ?? false)) || $row['protected'] || ! in_array($row['incoming']['status'], ['available','booked','unavailable'], true)
                || $row['incoming']['price_minor'] === null || $row['previous_source']['price_minor'] === null) {
                continue;
            }
            $date = $row['date'];
            $day = $old->get($date, collect());
            if (! array_key_exists($date, $validDates)) {
                $existing = collect($schedule->exceptions ?? [])->where('date', $date)->values()->all();
                // Legacy exceptions have no source provenance. Require the exact
                // imported free runs, never overwrite a separately edited day.
                $validDates[$date] = $day->isNotEmpty() && $existing == self::importedExceptions($date, $day);
            }
            if (! $validDates[$date]) {
                continue;
            }
            $start = CarbonImmutable::parse($date, 'Europe/Moscow')->startOfDay()->addMinutes($row['start']);
            $end = $start->addMinutes($model['step']);
            if ($start->lt(now())) {
                continue;
            }
            $cell = $cells->get($date.'|'.$row['start']);
            if ($row['incoming']['status'] === 'available' && (! $cell['hours_open_allowed'] || $row['incoming']['price_minor'] <= 0)) {
                continue;
            }
            $price = $prices->get($date.'|'.$start->format('H:i'));
            if ($price === null || $price->whole_price_per_step_minor === null || (int) $price->whole_price_per_step_minor !== $row['previous_source']['price_minor']
                || $price->half_price_per_step_minor !== null) {
                continue;
            }
            $parts = $day->filter(fn ($slot) => $slot->starts_at->lt($end) && $slot->ends_at->gt($start))->values();
            if ($parts->isEmpty() || ! $parts->first()->starts_at->equalTo($start) || ! $parts->last()->ends_at->equalTo($end)) {
                continue;
            }
            $replacement = [];
            foreach ($parts as $part) {
                $new = $incoming->get($this->key($part));
                if ($new === null || ! $new->ends_at->equalTo($part->ends_at) || ! $new->day_complete
                    || ! in_array($new->status, ['available','booked','unavailable'], true)
                    || ($new->status === 'available' && ($new->price_minor === null || $new->price_minor <= 0))) {
                    continue 2;
                }
                $replacement[$this->key($part)] = ['status' => $new->status, 'price_minor' => $new->price_minor];
            }
            $plan[] = ['date' => $date, 'start' => $row['start'], 'end' => $row['end'], 'price_id' => $price->id,
                'price_minor' => $row['incoming']['price_minor'], 'parts' => $replacement];
        }
        return $plan;
    }

    /** Caller owns court/venue/import locks and recomputed the exact plan. */
    public function apply(VenueCourtExternalScheduleImport $import, VenueCourt $court, User $user, array $candidate, array $plan): ExternalAvailabilitySnapshot
    {
        $base = $import->snapshot;
        $observed = CarbonImmutable::parse($candidate['observed_at'])->utc()->toIso8601String();
        $parts = [];
        foreach ($plan as $cell) {
            $parts += $cell['parts'];
        }
        $provenance = data_get($base->diagnostic, 'scoped_observations', []);
        $records = [];
        $days = [];
        foreach ($base->slots()->orderBy('starts_at')->get() as $row) {
            $key = $this->key($row);
            $date = $row->local_date->toDateString();
            $next = ['status' => $row->status, 'price_minor' => $row->price_minor];
            if (isset($parts[$key])) {
                $next = $parts[$key];
                $provenance[$key] = $observed;
            }
            $record = ['local_date' => $date, 'starts_at' => $key, 'ends_at' => $row->ends_at->utc()->toIso8601String(),
                ...$next, 'currency' => $row->currency, 'price_unit_minutes' => $row->price_unit_minutes, 'day_complete' => $row->day_complete];
            $records[] = $record;
            $days[$date][] = (object) [...$record, 'starts_at' => $row->starts_at, 'ends_at' => $row->ends_at];
        }
        $diagnostics = [];
        foreach ($days as $date => $day) {
            $counts = array_fill_keys(['available','booked','unavailable','unknown'], 0);
            foreach ($day as $row) {
                $counts[$row->status]++;
            }
            $diagnostics[$date] = ['complete' => $counts['unknown'] === 0, 'counts' => $counts];
        }
        $checksum = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        $key = hash('sha256', json_encode([$base->id, $observed, $checksum, $plan], JSON_THROW_ON_ERROR));
        $snapshot = ExternalAvailabilitySnapshot::query()->create([
            ...$base->only(['venue_integration_source_id','venue_id','venue_court_id','external_court_id','provider','timezone','currency',
                'step_minutes','minimum_minutes','freshness_ttl_seconds','complete','observed_at','coverage_start_at','coverage_end_at']),
            'created_by_user_id' => $user->id, 'parser_version' => $base->provider === 'Campus' ? self::CAMPUS_PARSER : self::PARSER, 'checksum' => $checksum, 'snapshot_key' => $key,
            'diagnostic' => ['kind' => 'scoped_reconciliation', 'base_snapshot_id' => $base->id,
                'latest_observed_at' => $observed, 'scoped_observations' => $provenance, 'days' => $diagnostics],
        ]);
        foreach (array_chunk($records, 150) as $chunk) {
            DB::table('external_availability_slots')->insert(array_map(fn ($row) => [...$row, 'external_availability_snapshot_id' => $snapshot->id], $chunk));
        }
        $schedule = $court->schedule()->firstOrFail();
        $dates = array_values(array_unique(array_column($plan, 'date')));
        $exceptions = collect($schedule->exceptions ?? [])->reject(fn ($row) => in_array($row['date'], $dates, true))->values()->all();
        foreach ($dates as $date) {
            array_push($exceptions, ...self::importedExceptions($date, collect($days[$date])));
        }
        $schedule->update(['exceptions' => $exceptions]);
        foreach ($plan as $cell) {
            $court->calendarSlotPrices()->whereKey($cell['price_id'])->update(['whole_price_per_step_minor' => $cell['price_minor']]);
        }
        $import->update(['external_availability_snapshot_id' => $snapshot->id, 'applied_by_user_id' => $user->id, 'applied_at' => now()]);
        DB::table('venue_integration_audit_events')->insert([
            'venue_integration_id' => $import->source->venue_integration_id, 'venue_integration_source_id' => $import->source->id,
            'actor_user_id' => $user->id, 'action' => 'source.scoped_snapshot_applied',
            'changes' => json_encode(['old_snapshot_id' => $base->id, 'new_snapshot_id' => $snapshot->id, 'cells' => $plan], JSON_THROW_ON_ERROR),
            'metadata' => json_encode(['execution' => 'schedule_studio_confirmed', 'observed_at' => $observed], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
        app(\App\Modules\VenueBooking\Application\Services\ExternalClaimSourceReconciliation::class)->applied($snapshot, $plan);
        return $snapshot;
    }
}
