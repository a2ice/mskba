<?php

namespace App\Modules\VenueIntegration\Infrastructure\Adapters;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Campus / Beinteam read-only wire format. No HTTP, persistence or booking.
 * The upstream calendar displays 30-minute cells, but its API prices
 * individual 15-minute intervals in rubles.
 */
final class CampusScheduleParser
{
    private const TIMEZONE = 'Europe/Moscow';
    private const STEP = 15;
    private const DAYS = 7;

    /**
     * Extract the fixed-host place ID from the actual BookingCalendar script.
     * Never use a URL supplied by that script directly as an HTTP destination.
     *
     * @return array{place_id: int, minimum_minutes: int}
     */
    public function identify(string $html): array
    {
        if (! preg_match_all('~new\s+BookingCalendar\.createCalendar\s*\(\s*root\s*,\s*\{(.*?)\}\s*\)~s', $html, $widgets)
            || count($widgets[1]) !== 1) {
            throw new RuntimeException('Campus: expected exactly one booking calendar.');
        }

        $widget = $widgets[1][0];
        if (! preg_match_all('~\bgetSlotsUrl\s*:\s*([\'"])https://campus-crm\.beinteam\.ru/api/places/([1-9][0-9]{0,8})/booking-slots\1~', $widget, $urls)
            || count($urls[2]) !== 1
            || ! preg_match_all('~\bplaceId\s*:\s*([1-9][0-9]{0,8})\s*(?:,|$)~', $widget, $ids)
            || count($ids[1]) !== 1 || $urls[2][0] !== $ids[1][0]) {
            throw new RuntimeException('Campus: incompatible or mismatched place identity.');
        }

        // Section-specific inventory requires a separate mapping contract.
        if (! preg_match('~\bsections\s*:\s*\[([^\]]*)\]~s', $widget, $sections)
            || trim(preg_replace('~//[^\r\n]*~', '', $sections[1])) !== '') {
            throw new RuntimeException('Campus: section-specific calendars are not supported.');
        }

        // The observed 0.6.1 widget defaults to one hour. Unknown explicit
        // values must not silently fall back to that default.
        $minimum = 60;
        if (preg_match('~\bminOrderHour\s*:~', $widget)) {
            if (! preg_match('~\bminOrderHour\s*:\s*(\d+(?:\.\d+)?)\s*(?:,|$)~', $widget, $match)) {
                throw new RuntimeException('Campus: unsupported minimum rental duration.');
            }
            $minutes = (float) $match[1] * 60;
            if ($minutes < self::STEP || $minutes > 1440 || fmod($minutes, self::STEP) !== 0.0) {
                throw new RuntimeException('Campus: unsupported minimum rental duration.');
            }
            $minimum = (int) $minutes;
        } elseif (! str_contains($html, '/booking-calendar/bit-booking-calendar-0.6.1.umd.js')) {
            throw new RuntimeException('Campus: unknown widget version and minimum rental duration.');
        }

        return ['place_id' => (int) $ids[1][0], 'minimum_minutes' => $minimum];
    }

    /** Normalize one Moscow-local, half-open, seven-day API response. */
    public function parse(string $json, int $placeId, CarbonImmutable $startDate, int $minimumMinutes): array
    {
        if ($placeId < 1 || $minimumMinutes < self::STEP || $minimumMinutes > 1440
            || $minimumMinutes % self::STEP !== 0) {
            throw new RuntimeException('Campus: invalid place identity or minimum duration.');
        }

        $start = $startDate->setTimezone(self::TIMEZONE)->startOfDay();
        $end = $start->addDays(self::DAYS);
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! array_is_list($data) || count($data) > 672) {
            throw new RuntimeException('Campus: invalid weekly response.');
        }

        $indexed = [];
        foreach ($data as $entry) {
            $dt = is_array($entry) ? ($entry['dt'] ?? null) : null;
            if (! is_string($dt)
                || ! preg_match('~^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):(?:00|15|30|45):00\+03:00$~D', $dt)) {
                throw new RuntimeException('Campus: invalid slot timestamp.');
            }
            $time = CarbonImmutable::parse($dt);
            if ($time->format('Y-m-d\TH:i:sP') !== $dt || $time->lessThan($start) || ! $time->lessThan($end)
                || isset($indexed[$dt])) {
                throw new RuntimeException('Campus: duplicate, invalid or out-of-range slot.');
            }

            $available = $entry['is_available'] ?? null;
            $amount = $entry['amount'] ?? null;
            if (! is_bool($available) || ! array_key_exists('amount', $entry)
                || ($amount === null && $available)
                || ($amount !== null && ((! is_int($amount) && ! is_float($amount))
                    || ! is_finite((float) $amount) || $amount < 0 || $amount > 100_000_000))) {
                throw new RuntimeException('Campus: invalid availability or interval price.');
            }
            // Some halls return null for blocked/unpriced intervals. That is
            // confirmed unavailability, not a free tariff or a missing row.
            $minor = $amount === null ? null : round($amount * 100);
            if ($amount !== null && abs($amount * 100 - $minor) > 0.00001) {
                throw new RuntimeException('Campus: interval price is not representable in kopecks.');
            }
            $indexed[$dt] = [
                'status' => $available ? 'available' : 'unavailable',
                'price_minor' => $minor === null ? null : (int) $minor,
            ];
        }

        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $date = $start->addDays($i);
            $slots = [];
            $complete = true;
            for ($minute = 0; $minute < 1440; $minute += self::STEP) {
                $time = $date->addMinutes($minute);
                $row = $indexed[$time->format('Y-m-d\TH:i:sP')] ?? null;
                $complete = $complete && $row !== null;
                $slots[] = [
                    'time' => $time->format('H:i'),
                    'ends_at' => $time->addMinutes(self::STEP)->format('H:i'),
                    'status' => $row['status'] ?? 'unknown',
                    'price_minor' => $row['price_minor'] ?? null,
                ];
            }

            $counts = ['available' => 0, 'booked' => 0, 'unavailable' => 0, 'unknown' => 0];
            foreach ($slots as &$slot) {
                // Incomplete provider days cannot confirm bookable intervals.
                if (! $complete && $slot['status'] === 'available') {
                    $slot['status'] = 'unknown';
                }
                $counts[$slot['status']]++;
            }
            unset($slot);

            $days[] = [
                'date' => $date->toDateString(),
                'complete' => $complete,
                'slot_count' => count($slots),
                'counts' => $counts,
                'slots' => $slots,
            ];
        }

        return [
            'provider' => 'Campus',
            'external_id' => $placeId,
            'external_court_id' => (string) $placeId,
            'timezone' => self::TIMEZONE,
            'step_minutes' => self::STEP,
            'minimum_minutes' => $minimumMinutes,
            'price_currency' => 'RUB',
            'days' => $days,
            'notice' => 'Доступность Campus не является подтверждением брони. Причина недоступности источником не раскрывается.',
        ];
    }
}
