<?php

namespace App\Modules\Venue\Application\Services;

final class CourtGuestClock
{
    // One balance per court. Only the newest visit can control this clock.
    public static function advance(?array $clock, string $visit, string $op, int $now, int $limit): array
    {
        if ($op === 'enter' && (!$clock || ($clock['until'] !== null && $now >= $clock['until']))) {
            $clock = [
                'remaining' => max(30000, min(300000, $limit)), 'since' => null,
                'until' => null, 'bonus' => false, 'paused' => [], 'visit' => $visit,
            ];
        }
        if (!$clock || ($op !== 'enter' && $visit !== $clock['visit'])) {
            throw new \DomainException('Inactive court visit');
        }

        if ($clock['since'] !== null) {
            $deadline = $clock['since'] + $clock['remaining'];
            $clock['remaining'] = max(0, $deadline - $now);
            if (!$clock['remaining']) {
                $clock['until'] = $deadline + 1800000;
                if ($op === 'enter' && $now >= $clock['until']) {
                    return self::advance(null, $visit, $op, $now, $limit);
                }
            }
        }
        if ($op === 'enter') {
            $clock['visit'] = $visit;
            $clock['paused'] = [];
            $clock['bonus'] = false;
        }
        if ($clock['remaining'] > 0) {
            if ($op === 'near' && !$clock['bonus'] && $clock['remaining'] < 30000) {
                $clock['bonus'] = true;
                $clock['remaining'] += 30000;
            }
            if ($op === 'flyer' || $op === 'dialog') {
                $clock['paused'][$op] = true;
            }
            if ($op === 'put') {
                unset($clock['paused']['flyer']);
            }
            if ($op === 'end_dialog') {
                unset($clock['paused']['dialog']);
            }
            if ($op === 'caught' && !$clock['paused'] && $clock['remaining'] <= 15000) {
                $clock['remaining'] = 0;
                $clock['until'] = $now + 1800000;
            }
        }
        $clock['since'] = $op === 'exit' || $clock['paused'] || !$clock['remaining'] ? null : $now;
        return $clock;
    }
}
