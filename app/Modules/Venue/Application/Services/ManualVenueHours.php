<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Date-local, minute-boundary overlays independent of the rental grid step.
 * Native schedules and imported snapshots remain untouched.
 */
final class ManualVenueHours
{
    public function rows(Venue $venue, ?VenueCourt $court, string $date): Collection
    {
        return $this->query($venue, $court, $date)->orderBy('start_minute')->get();
    }

    /** Request-local data for a bounded calendar projection. */
    public function rowsForRange(Venue $venue, ?VenueCourt $court, string $from, string $to): Collection
    {
        return DB::table('venue_manual_hours_overrides')->where('venue_id', $venue->id)
            ->when($court === null, fn ($q) => $q->whereNull('venue_court_id'),
                fn ($q) => $q->where('venue_court_id', $court->id))
            ->whereBetween('date', [$from, $to])->orderBy('start_minute')->get()
            ->groupBy(fn ($row) => substr((string) $row->date, 0, 10));
    }

    private function query(Venue $venue, ?VenueCourt $court, string $date)
    {
        return DB::table('venue_manual_hours_overrides')->where('venue_id', $venue->id)
            ->when($court === null, fn ($q) => $q->whereNull('venue_court_id'),
                fn ($q) => $q->where('venue_court_id', $court->id))->where('date', $date);
    }

    /** Caller holds the same venue/court locks as the native importer. */
    public function write(Venue $venue, ?VenueCourt $court, array $slots, string $operation, int $userId): int
    {
        $byDate = collect($slots)->groupBy('date');
        $count = 0;
        foreach ($byDate as $date => $cells) {
            $old = $this->rows($venue, $court, $date);
            // Three-state minute map: absent (inherit), explicit open, explicit closed.
            $minutes = [];
            foreach ($old as $row) {
                for ($i = (int) $row->start_minute; $i < (int) $row->end_minute; $i++) {
                    $minutes[$i] = (bool) $row->is_open;
                }
            }
            $changed = false;
            foreach ($cells as $cell) {
                $cellChanged = false;
                for ($i = $cell['start']; $i < $cell['end']; $i++) {
                    $next = $operation === 'clear' ? null : $operation === 'open';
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
            $this->query($venue, $court, $date)->delete();
            $records = [];
            for ($start = 0; $start < 1440;) {
                if (! array_key_exists($start, $minutes)) {
                    $start++;
                    continue;
                }
                $end = $start + 1;
                while ($end < 1440 && ($minutes[$end] ?? null) === $minutes[$start]) {
                    $end++;
                }
                $records[] = [
                    'venue_id' => $venue->id, 'venue_court_id' => $court?->id, 'date' => $date,
                    'start_minute' => $start, 'end_minute' => $end, 'is_open' => $minutes[$start],
                    'updated_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ];
                $start = $end;
            }
            foreach (array_chunk($records, 100) as $chunk) {
                DB::table('venue_manual_hours_overrides')->insert($chunk);
            }
        }
        return $count;
    }

    /** Compose a known day, preserving all unselected minutes. Unknown base
     * with persisted edits fails closed until an explicit native day exists.
     */
    public function compose(?Collection $base, Collection $rows, ?Collection $openLimit = null): ?Collection
    {
        if ($rows->isEmpty()) {
            return $base;
        }
        $minutes = array_fill(0, 1440, false);
        if ($base === null) {
            return collect();
        }
        foreach ($base as $interval) {
            $from = self::minute((string) $interval->starts_at);
            $to = self::minute(VenueScheduleClock::end((string) $interval->ends_at));
            for ($i = $from; $i < $to; $i++) {
                $minutes[$i] = true;
            }
        }
        $limit = null;
        if ($openLimit !== null) {
            $limit = array_fill(0, 1440, false);
            foreach ($openLimit as $interval) {
                $from = self::minute((string) $interval->starts_at);
                $to = self::minute(VenueScheduleClock::end((string) $interval->ends_at));
                for ($i = $from; $i < $to; $i++) {
                    $limit[$i] = true;
                }
            }
        }
        foreach ($rows as $row) {
            for ($i = (int) $row->start_minute; $i < (int) $row->end_minute; $i++) {
                $minutes[$i] = (bool) $row->is_open && ($limit === null || $limit[$i]);
            }
        }
        $result = collect();
        for ($start = 0; $start < 1440;) {
            if (! $minutes[$start]) {
                $start++;
                continue;
            }
            $end = $start + 1;
            while ($end < 1440 && $minutes[$end]) {
                $end++;
            }
            $result->push((object) ['starts_at' => self::clock($start), 'ends_at' => self::clock($end)]);
            $start = $end;
        }
        return $result;
    }

    private static function minute(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
