<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Modules\Venue\Application\Services\CourtEventContent;
use App\Modules\Venue\Application\Services\CourtVisits;
use App\Modules\Venue\Application\Services\CourtGuestClock;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CourtVisitController
{
    public function __invoke(Request $request, int $court, CourtVisits $visits): JsonResponse
    {
        $item = VenueCourt::query()->with('venue')->findOrFail($court);
        abort_unless($item->isPublished() && $item->venue &&
            app(VenueAccessResolver::class)->canView($request->user(), $item->venue), 404);

        $data = $request->validate([
            'op' => 'required|in:enter,exit,flyer,dialog,going,declined,thinking,put,end_dialog,near,caught,sync',
            'visit' => 'required_unless:op,enter|uuid',
            'via' => 'required_if:op,enter,exit|in:court,venue_page,court_page,close',
            'event_id' => 'required_if:op,near,going,declined,thinking|integer|min:1',
        ]);
        abort_if($data['op'] === 'enter' && $data['via'] === 'close', 422);
        if (isset($data['event_id'])) {
            abort_unless(in_array((int) $data['event_id'], array_column(CourtEventContent::forCourt($item), 'id'), true), 422);
        }
        $op = $data['op'];
        $clockOnly = in_array($op, ['put', 'end_dialog', 'near', 'caught', 'sync'], true);
        $key = 'court_clocks.'.$court;
        $session = $request->session();
        $clock = $session->get($key);
        $guest = !$request->user();
        if ($guest && $op !== 'enter') {
            abort_unless(($clock['visit'] ?? null) === $data['visit'] &&
                $session->get('court_guest_visits.'.$data['visit'].'.exited_at', false) === null, 409);
        }
        $id = $clockOnly ? $data['visit'] : $visits->record($request, $court, $data);
        $result = ['visit' => $id, 'guest' => $guest];
        if ($guest) {
            $limit = (int) round(60000 * (float) ($item->visual_settings['guest_minutes'] ?? 1.5));
            $clock = CourtGuestClock::advance($clock, $id, $op, now()->getTimestampMs(), $limit);
            $session->put($key, $clock);
            $result += [
                'ms' => $clock['remaining'], 'paused' => (bool) $clock['paused'],
                'bonus' => $clock['bonus'], 'returnAt' => $clock['until'] === null ? null :
                    now(config('app.timezone'))->setTimestamp((int) ceil($clock['until'] / 1000))->format('H:i'),
            ];
        }
        return response()->json($result)
            ->header('Cache-Control', 'private, no-store');
    }
}
