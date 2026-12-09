<?php

namespace App\Modules\VenueBooking\Application\Services;

/**
 * A public "booked" cell may only partially overlap an occupied fact.
 * A claim needs complete, non-contradictory coverage, not that display label.
 * This is evidence for moderation, never proof of renter identity.
 */
final class ExternalRentalClaimEvidence
{
    /** @param iterable<array{start:int,end:int,status:string,fresh:bool}> $facts */
    public static function covers(iterable $facts, int $start, int $end): bool
    {
        if ($end <= $start) {
            return false;
        }
        $ranges = [];
        foreach ($facts as $fact) {
            if ($fact['start'] >= $end || $fact['end'] <= $start) {
                continue;
            }
            if ($fact['end'] <= $fact['start'] || $fact['status'] !== 'booked' || $fact['fresh'] !== true) {
                return false;
            }
            $ranges[] = [max($start, $fact['start']), min($end, $fact['end'])];
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $cursor = $start;
        foreach ($ranges as [$from, $to]) {
            if ($from > $cursor) {
                return false;
            }
            $cursor = max($cursor, $to);
        }

        return $cursor === $end;
    }

    /**
     * Validate the exact geometry of a submitted interval against a newly
     * computed server day under the venue/court locks. The projection must not
     * be supplied by the requester or reconstructed from the browser cache.
     */
    public static function accepts(array $day, int $start, int $end): bool
    {
        $step = $day['step_minutes'] ?? null;
        if (! is_int($step) || $step < 1 || 1440 % $step !== 0
            || $start < 0 || $end > 1440 || $end <= $start
            || $start % $step !== 0 || $end % $step !== 0
            || ($day['booking_enabled'] ?? false) !== true
            || in_array($day['refresh_state'] ?? null, ['updating', 'failed', 'stale'], true)
            || (($day['freshness_mode'] ?? null) !== 'interval' && ($day['stale'] ?? true) !== false)) {
            return false;
        }
        $clock = static fn (int $minute): string => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
        $cells = [];
        foreach ($day['slots'] ?? [] as $slot) {
            $key = $slot['starts_at'] ?? '';
            if (isset($cells[$key])) {
                return false;
            }
            $cells[$key] = $slot;
        }
        for ($minute = $start; $minute < $end; $minute += $step) {
            $slot = $cells[$clock($minute)] ?? null;
            if (($slot['status'] ?? null) !== 'booked'
                || ($slot['external_claim_allowed'] ?? false) !== true
                || ($slot['stale'] ?? true) !== false
                || ($slot['ends_at'] ?? null) !== $clock($minute + $step)) {
                return false;
            }
        }

        return true;
    }
}
