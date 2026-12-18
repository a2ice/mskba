<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;

/** Shared event projection; no fabricated events or personalized fields. */
final class CourtLeafletContent
{
    public static function forCourt(VenueCourt $court, array $table): array
    {
        $mode = $table['flyer_mode'] ?? 'none';
        $events = $mode === 'events' ? CourtEventContent::forCourt($court) : [];
        return self::items($table, $events);
    }

    public static function items(array $table, array $events): array
    {
        if (($table['flyer_mode'] ?? 'none') === 'events') {
            $id = isset($table['flyer_event_id']) ? (int) $table['flyer_event_id'] : null;
            if ($id !== null) {
                $item = CourtEventContent::select($events, $id);
                $events = $item ? [$item] : [];
            }
            return array_values(array_map(fn ($event) => [
                'id' => (string) $event['id'], 'kind' => 'event',
                'title' => $event['title'], 'time' => $event['time'], 'timeVariants' => $event['timeVariants'] ?? [],
                'court' => $event['court'], 'text' => '',
            ], $events));
        }
        if (($table['flyer_mode'] ?? 'none') === 'text' && trim($table['flyer_title'] ?? '') !== '') {
            return [[
                'id' => 'custom', 'kind' => 'text', 'title' => trim($table['flyer_title']),
                'time' => '', 'court' => null, 'text' => trim($table['flyer_text'] ?? ''),
            ]];
        }
        return [];
    }
}
