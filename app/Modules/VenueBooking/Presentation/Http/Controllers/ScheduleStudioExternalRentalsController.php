<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\VenueExternalRentalRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ScheduleStudioExternalRentalsController extends Controller
{
    public function linkCandidates(Request $request, Venue $venue, string $record,
        \App\Modules\VenueBooking\Application\Services\ExternalRentalEventLinkInvitations $invitations): \Illuminate\Http\Response
    {
        $data = $request->validate(['court_id' => ['required', 'integer', 'min:1'], 'version' => ['required', 'integer', 'min:1']]);
        $user = $request->user()?->canonical() ?? abort(403);
        abort_unless(app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app', 404);
        return \App\Presentation\Theming\ThemeResolver::page('events.external-rental-link',
            $invitations->representativeCandidates($user, $venue, (int) $data['court_id'], $record, (int) $data['version']))
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function proposeLink(Request $request, Venue $venue, string $record,
        \App\Modules\VenueBooking\Application\Services\ExternalRentalEventLinkInvitations $invitations): \Illuminate\Http\RedirectResponse|JsonResponse
    {
        $data = $request->validate(['court_id' => ['required', 'integer', 'min:1'], 'version' => ['required', 'integer', 'min:1'],
            'event_id' => ['required', 'integer', 'min:1']]);
        $user = $request->user()?->canonical() ?? abort(403);
        $row = $invitations->fromRepresentative($user, $venue->id, (int) $data['court_id'], $record, (int) $data['version'], (int) $data['event_id']);
        return $request->expectsJson()
            ? response()->json(['invitation_id' => $row->public_id], 201)->header('Cache-Control', 'private, no-store')
            : redirect()->route('account.invitations.show', $row->public_id)->with('status', 'Предложение отправлено организатору.');
    }

    public function index(Request $request, Venue $venue, CurrentActorResolver $actors,
        VenueExternalRentalRecords $records): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'integer', 'between:0,1439'],
            'end' => ['required', 'integer', 'between:1,1440', 'gt:start'],
        ]);
        $actor = $actors->resolveForRequest($request);
        abort_unless($request->user() !== null && $actor !== null, 403);
        return response()->json($records->list($venue, (int) $input['court_id'], $actor,
            $input['date'], (int) $input['start'], (int) $input['end'], $request->routeIs('backoffice.venues.schedule-studio.*')))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Venue $venue, CurrentActorResolver $actors,
        VenueExternalRentalRecords $records): JsonResponse
    {
        $input = $request->validate([
            'court_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', Rule::in(['record', 'update', 'cancel'])],
            'record_key' => ['required', 'uuid'],
            'record_version' => ['required_unless:operation,record', 'nullable', 'integer', 'min:1'],
            'reason' => ['required_if:operation,cancel', 'nullable', 'string', 'max:2000'],
            'cancel_confirmed' => ['accepted_if:operation,cancel'],
            'detach_event' => ['sometimes', 'boolean'],
            'detach_event_confirmed' => ['accepted_if:detach_event,true,1'],
        ]);
        $actor = $actors->resolveForRequest($request);
        abort_unless($request->user() !== null && $actor !== null, 403);
        $courtId = (int) $input['court_id'];
        $key = $input['record_key'];
        $backoffice = $request->routeIs('backoffice.venues.schedule-studio.*');
        $result = match ($input['operation']) {
            'record' => $records->record($venue, $courtId, $actor, $request->all(), $backoffice),
            'update' => $records->update($venue, $courtId, $actor, $key, (int) $input['record_version'], $request->all(), $backoffice),
            'cancel' => $records->cancel($venue, $courtId, $actor, $key, (int) $input['record_version'], $input['reason'], $request->boolean('detach_event'), $backoffice),
        };
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
