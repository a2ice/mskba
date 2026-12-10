<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Application\Services\ManagementScheduleProjection;
use App\Modules\Venue\Application\Services\BackofficeScheduleAccess;
use App\Modules\Venue\Application\Services\ManagementScheduleHoursCommand;
use App\Modules\Venue\Application\Services\ManagementScheduleOccupancyCommand;
use App\Modules\Venue\Application\Services\ManagementScheduleTariffCommand;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ManagementScheduleController extends Controller
{
    public function bookingWorkspace(Request $request, Venue $venue, \App\Modules\Venue\Application\Services\BookingScheduleAccess $access): \Illuminate\Http\Response
    {
        abort_unless($request->user() !== null && app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app', 403);
        $targets = $access->targets($request->user(), $venue);
        abort_if($targets === [], 403);

        return \App\Presentation\Theming\ThemeResolver::page('venues.booking-schedule', [
            'venue' => $venue, 'bookingScheduleTargets' => $targets,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request, Venue $venue, VenueAccessResolver $access, VenueCommercialAccess $commercial,
        CurrentActorResolver $actors, ManagementScheduleProjection $projection): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['nullable','integer','min:1'],
            'from' => ['required','date_format:Y-m-d'],
            'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
        ]);
        $court = isset($input['court_id']) ? $venue->courts()->whereKey($input['court_id'])->firstOrFail() : null;
        $user = $request->user();
        abort_unless($user !== null, 403);
        $actor = $actors->resolveForRequest($request);
        $hours = $court === null ? $access->canEditSchedule($user, $venue, $actor) : $access->canEditCourtSchedule($user, $court, $actor);
        $prices = $court === null ? $commercial->allows($user, $venue, VenuePermissionEnum::MANAGE_BOOKING_POLICY)
            : $commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY);
        $backoffice = $request->routeIs('backoffice.venues.schedule-studio.*');
        if ($backoffice) {
            abort_unless(app(BackofficeScheduleAccess::class)->allows($user, $venue), 403);
            $hours = $prices = true;
        }
        $bookingRead = ! $request->routeIs('backoffice.venues.schedule-studio.*')
            && app(\App\Modules\Venue\Application\Services\BookingScheduleAccess::class)->allows($user, $venue, $court);
        abort_unless($hours || $prices || $bookingRead, 403);
        $data = $projection->read($venue, $court, $input['from'], $input['to'], $hours, $prices);
        $data['external_records_allowed'] = config('features.venue_rental.rental_flow', false) && $court !== null
            && app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalRecords::class)->canView($user, $court, $backoffice);
        $data['integration_preview_allowed'] = $court !== null && $data['integration'] !== null
            && \App\Modules\VenueIntegration\Application\Services\ScheduleProvider::anyPreviewEnabled()
            && app(\App\Modules\VenueIntegration\Application\Services\ScheduleStudioIntegrationPreview::class)->can($user, $court, $actor, $backoffice);
        $data['requests_allowed'] = $actor !== null && app(\App\Modules\VenueBooking\Application\Queries\GetScheduleStudioRequests::class)->canDiscover($venue, $court, $actor);
        $counts = $actor === null ? null : app(\App\Modules\VenueBooking\Application\Queries\GetScheduleStudioRequests::class)
            ->inquiryCounts($venue, $court, $actor, $data);
        // Keep private viewer-specific counts outside the shared version hash.
        $data['inquiry_counts_available'] = $counts !== null;
        if ($counts !== null) {
            foreach ($data['days'] as &$day) {
                foreach ($day['slots'] as &$slot) {
                    $slot['inquiry_count'] = $counts[$day['date']][$slot['start']] ?? 0;
                }
                unset($slot);
            }
            unset($day);
        }
        return response()->json($data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function previewIntegration(Request $request, Venue $venue, CurrentActorResolver $actors,
        \App\Modules\VenueIntegration\Application\Services\ScheduleStudioIntegrationPreview $preview): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['required','integer','min:1'],
            'scope' => ['required',Rule::in(['cell','day','coverage'])],
            'date' => ['required_unless:scope,coverage','nullable','date_format:Y-m-d'],
            'start' => ['required_if:scope,cell','nullable','integer','between:0,1439'],
        ]);
        abort_unless($request->user() !== null, 403);
        $court = $venue->courts()->findOrFail($input['court_id']);
        return response()->json($preview->read($venue, $court, $request->user(), $actors->resolveForRequest($request), $input, $request->routeIs('backoffice.venues.schedule-studio.*')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function applyIntegration(Request $request, Venue $venue, CurrentActorResolver $actors,
        \App\Modules\VenueIntegration\Application\Services\ScheduleStudioIntegrationPreview $preview): JsonResponse
    {
        $input = $request->validate(['court_id' => ['required','integer','min:1'], 'preview_token' => ['required','uuid']]);
        abort_unless($request->user() !== null, 403);
        $court = $venue->courts()->findOrFail($input['court_id']);
        return response()->json($preview->apply($venue, $court, $request->user(), $actors->resolveForRequest($request), $input['preview_token'], $request->routeIs('backoffice.venues.schedule-studio.*')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function applyHours(Request $request, Venue $venue, CurrentActorResolver $actors,
        ManagementScheduleHoursCommand $command): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['nullable','integer','min:1'],
            'from' => ['required','date_format:Y-m-d'],
            'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
            'version' => ['required','regex:/^[a-f0-9]{64}$/'],
            'operation' => ['required',Rule::in(['open','closed','clear'])],
            'slots' => ['required','array','min:1','max:2000'],
            'slots.*' => ['required','array:date,start'],
            'slots.*.date' => ['required','date_format:Y-m-d'],
            'slots.*.start' => ['required','integer','between:0,1439'],
        ]);
        abort_unless($request->user() !== null, 403);
        return response()->json($command->apply($venue, isset($input['court_id']) ? (int) $input['court_id'] : null,
            $request->user(), $actors->resolveForRequest($request), $input, $request->routeIs('backoffice.venues.schedule-studio.*')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function applyOccupancy(Request $request, Venue $venue, CurrentActorResolver $actors,
        ManagementScheduleOccupancyCommand $command): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['required','integer','min:1'],
            'from' => ['required','date_format:Y-m-d'],
            'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
            'version' => ['required','regex:/^[a-f0-9]{64}$/'],
            'operation' => ['required',Rule::in(['available','booked','unknown','clear'])],
            'slots' => ['required','array','min:1','max:2000'],
            'slots.*' => ['required','array:date,start'],
            'slots.*.date' => ['required','date_format:Y-m-d'],
            'slots.*.start' => ['required','integer','between:0,1439'],
        ]);
        abort_unless($request->user() !== null, 403);
        return response()->json($command->apply($venue, (int) $input['court_id'],
            $request->user(), $actors->resolveForRequest($request), $input, $request->routeIs('backoffice.venues.schedule-studio.*')))
            ->header('Cache-Control', 'private, no-store');
    }

    public function applyTariff(Request $request, Venue $venue, CurrentActorResolver $actors,
        ManagementScheduleTariffCommand $command): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['nullable','integer','min:1'],
            'from' => ['required','date_format:Y-m-d'],
            'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
            'version' => ['required','regex:/^[a-f0-9]{64}$/'],
            'scope' => ['required',Rule::in(['whole','half'])],
            'operation' => ['required',Rule::in(['set','clear'])],
            'amount' => ['required_if:operation,set','nullable','string','max:32','regex:/^\\d+(?:[.,]\\d{1,3})?$/'],
            'slots' => ['required','array','min:1','max:2000'],
            'slots.*' => ['required','array:date,start'],
            'slots.*.date' => ['required','date_format:Y-m-d'],
            'slots.*.start' => ['required','integer','between:0,1439'],
        ]);
        abort_unless($request->user() !== null, 403);
        return response()->json($command->apply($venue, isset($input['court_id']) ? (int) $input['court_id'] : null,
            $request->user(), $actors->resolveForRequest($request), $input, $request->routeIs('backoffice.venues.schedule-studio.*')))
            ->header('Cache-Control', 'private, no-store');
    }
}
