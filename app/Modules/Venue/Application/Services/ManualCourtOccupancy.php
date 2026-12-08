<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Facts about occupancy, never opening hours, a quote or a booking. */
final class ManualCourtOccupancy
{
    public function rows(VenueCourt $court, string $date): Collection
    {
        return $this->query($court, $date)->orderBy('start_minute')->get();
    }

    /** Request-local data for a bounded calendar projection. */
    public function rowsForRange(VenueCourt $court, string $from, string $to): Collection
    {
        return DB::table('venue_manual_occupancy')->where('venue_court_id', $court->id)
            ->whereBetween('date', [$from, $to])->orderBy('start_minute')->get()
            ->groupBy(fn ($row) => substr((string) $row->date, 0, 10));
    }

    private function query(VenueCourt $court, string $date)
    {
        return DB::table('venue_manual_occupancy')->where('venue_court_id', $court->id)->where('date', $date);
    }

    /** A partial or contradictory fact is not a confirmation of the whole slot. */
    public function project(Collection $rows, int $from, int $to): array
    {
        if ($from < 0 || $to > 1440 || $from >= $to) {
            return ['status' => 'unknown', 'facts' => [], 'observed_at' => null];
        }
        $overlap = $rows->filter(fn ($row) => $row->start_minute < $to && $row->end_minute > $from);
        $facts = $overlap->map(fn ($row) => [
                'start' => max($from, (int) $row->start_minute),
                'end' => min($to, (int) $row->end_minute),
                'status' => $row->status,
                'observed_at' => CarbonImmutable::parse($row->observed_at, config('app.timezone'))->utc()->toIso8601String(),
            ])->values()->all();
        $gaps = app(RentalOccupancyEvidence::class)->gaps($overlap, $from, $to);
        $statuses = array_unique(array_column($facts, 'status'));
        $state = match (true) {
            in_array('booked', $statuses, true) => 'booked',
            in_array('unknown', $statuses, true) => 'unknown',
            $gaps === [] && $statuses === ['available'] => 'available',
            default => null,
        };
        return ['status' => $state, 'facts' => $facts,
            'observed_at' => $facts === [] ? null : min(array_column($facts, 'observed_at'))];
    }

    /** Caller holds the venue and court locks; preserve provenance outside selection. */
    public function write(VenueCourt $court, array $cells, string $status, int $userId): int
    {
        if (! in_array($status, ['available', 'booked', 'unknown', 'clear'], true)) {
            throw new InvalidArgumentException('Некорректный статус занятости.');
        }
        $count = 0;
        $observed = now()->format('Y-m-d H:i:s');
        foreach (collect($cells)->groupBy('date') as $date => $dayCells) {
            $minutes = [];
            foreach ($this->rows($court, $date) as $row) {
                for ($i = (int) $row->start_minute; $i < (int) $row->end_minute; $i++) {
                    $minutes[$i] = ['status' => $row->status, 'observed_at' => $row->observed_at,
                        'observed_by_user_id' => $row->observed_by_user_id];
                }
            }
            $changed = false;
            foreach ($dayCells as $cell) {
                $cellChanged = false;
                for ($i = $cell['start']; $i < $cell['end']; $i++) {
                    $next = $status === 'clear' ? null : ['status' => $status, 'observed_at' => $observed,
                        'observed_by_user_id' => $userId];
                    if (($minutes[$i] ?? null) === $next) {
                        continue;
                    }
                    $cellChanged = true;
                    if ($next === null) {
                        unset($minutes[$i]);
                    } else {
                        $minutes[$i] = $next;
                    }
                }
                if ($cellChanged) {
                    $count++;
                    $changed = true;
                }
            }
            if (! $changed) {
                continue;
            }
            $this->query($court, $date)->delete();
            $records = [];
            for ($start = 0; $start < 1440;) {
                if (! isset($minutes[$start])) {
                    $start++;
                    continue;
                }
                $end = $start + 1;
                while ($end < 1440 && ($minutes[$end] ?? null) === $minutes[$start]) {
                    $end++;
                }
                $records[] = ['venue_court_id' => $court->id, 'date' => $date,
                    'start_minute' => $start, 'end_minute' => $end, ...$minutes[$start]];
                $start = $end;
            }
            foreach (array_chunk($records, 100) as $chunk) {
                DB::table('venue_manual_occupancy')->insert($chunk);
            }
        }
        return $count;
    }

    /** Manual busy blocks all scopes. Explicit unknown allows inquiry only. */
    public function assertNotBlocked(VenueCourt $court, CarbonImmutable $start, CarbonImmutable $end, bool $inquiry): void
    {
        $day = $start->toDateString();
        $from = $start->hour * 60 + $start->minute;
        $to = $end->toDateString() === $day ? $end->hour * 60 + $end->minute : 1440;
        // Availability also supports sub-minute event times; round end outward.
        if ($end->toDateString() === $day && ($end->second || $end->microsecond)) {
            $to++;
        }
        $rows = $this->rows($court, $day)->filter(fn ($row) => $row->start_minute < $to && $row->end_minute > $from);
        $state = $rows->contains('status', 'booked') ? 'booked' : ($rows->contains('status', 'unknown') ? 'unknown' : null);
        if ($state === 'booked') {
            throw new InvalidArgumentException('Выбранное время занято по данным площадки.');
        }
        if (! $inquiry && $state === 'unknown') {
            throw new InvalidArgumentException('Занятость выбранного времени требует уточнения.');
        }
    }
}
