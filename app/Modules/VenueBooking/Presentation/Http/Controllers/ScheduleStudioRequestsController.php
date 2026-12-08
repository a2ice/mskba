<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Queries\GetScheduleStudioRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ScheduleStudioRequestsController extends Controller
{
    public function __invoke(Request $request, Venue $venue, CurrentActorResolver $actors,
        GetScheduleStudioRequests $query): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'integer', 'between:0,1439'],
            'end' => ['required', 'integer', 'between:1,1440', 'gt:start'],
        ]);
        if ($request->routeIs('backoffice.venues.schedule-studio.*')) {
            abort_unless($request->user() !== null
                && app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows($request->user(), $venue), 403);
        }
        $actor = $actors->resolveForRequest($request);
        abort_unless($request->user() !== null && $actor !== null, 403);
        $court = isset($input['court_id']) ? $venue->courts()->whereKey($input['court_id'])->firstOrFail() : null;

        return response()->json($query->handle($venue, $court, $actor, $input['date'],
            (int) $input['start'], (int) $input['end']))->header('Cache-Control', 'private, no-store');
    }
}
