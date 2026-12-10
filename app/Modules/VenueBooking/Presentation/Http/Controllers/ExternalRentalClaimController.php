<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExternalRentalClaimController extends Controller
{
    public function __construct(private readonly VenueExternalRentalClaims $service, private readonly CurrentActorResolver $actors) {}

    private function actor(Request $request): Actor
    {
        $actor = $this->actors->resolveForRequest($request);
        abort_unless($actor !== null && $actor->user !== null, 403);
        return $actor;
    }

    public function store(Request $request, Venue $venue): JsonResponse
    {
        $actor = $this->actor($request);
        $claim = $this->service->create($actor, $venue, $request->all());
        return response()->json($this->service->describe($claim, $actor), 201)->header('Cache-Control', 'private, no-store');
    }

    public function storeForEvent(Request $request, string $event): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['event_version' => ['required','integer','min:1'], 'adopt_schedule' => ['required','boolean']]);
        $item = \App\Modules\Event\Domain\Models\Event::query()->whereRouteIdentifier($event)
            ->whereHas('organizerActor', fn ($query) => $query->whereIn('user_id', $actor->user->canonical()->identityIds()))->firstOrFail();
        $venue = $item->venue ?? abort(409);
        if ($request->boolean('own_booking')) {
            $interval = $request->validate([
                'venue_court_id' => ['required','integer','min:1'], 'starts_at' => ['required','date_format:Y-m-d\TH:i'],
                'duration_minutes' => ['required','integer','min:1','max:1440'],
                'scope' => ['required', \Illuminate\Validation\Rule::enum(\App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::class)],
            ]);
            $linked = app(\App\Modules\VenueBooking\Application\Services\LinkExistingEventBooking::class)->attachOwnedInterval(
                $item, $actor, (int) $data['event_version'], (int) $interval['venue_court_id'],
                \Carbon\CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $interval['starts_at'], config('app.timezone')),
                (int) $interval['duration_minutes'], \App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::from($interval['scope']), $request->boolean('adopt_schedule'));
            return response()->json(['event_url' => route('events.show',$linked->routeIdentifier()),'booking_id' => $linked->booking_id], 200)->header('Cache-Control', 'private, no-store');
        }
        $claim = $this->service->create($actor, $venue, $request->all(), $item, (int) $data['event_version'], $request->boolean('adopt_schedule'));
        return response()->json($this->service->describe($claim, $actor) + ['event_url' => route('events.show', $item->routeIdentifier())], 201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, VenueExternalRentalClaim $claim): JsonResponse
    {
        return response()->json($this->service->describe($claim, $this->actor($request)))->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, VenueExternalRentalClaim $claim): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request);
        $this->service->side($claim, $actor);
        try {
            $updated = $this->service->review($claim, $actor, $request->all());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if (! $request->expectsJson() && in_array($exception->getStatusCode(), [409, 422, 503], true)) {
                return redirect()->route('account.rental-conversations.show', $claim->chain->edges()->firstOrFail())
                    ->withErrors(['claim' => $exception->getMessage() ?: 'Не удалось сохранить заявку.']);
            }
            throw $exception;
        }
        return $this->responseFor($request, $updated, $actor);
    }

    public function upload(Request $request, VenueExternalRentalClaim $claim): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            return $this->responseFor($request, $this->service->uploadChatFile($claim, $actor, $request->all()), $actor);
        } catch (\App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], $exception->errorCode === 'RENTAL_CONVERSATION_FORBIDDEN' ? 403 : 409);
            }
            abort_if($exception->errorCode === 'RENTAL_CONVERSATION_FORBIDDEN', 403);
            return redirect()->route('account.rental-conversations.show', $claim->chain->edges()->firstOrFail())->withErrors(['claim' => $exception->getMessage()]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if (! $request->expectsJson() && in_array($exception->getStatusCode(), [409, 422, 503], true)) {
                return redirect()->route('account.rental-conversations.show', $claim->chain->edges()->firstOrFail())->withErrors(['claim' => $exception->getMessage() ?: 'Не удалось сохранить документ.']);
            }
            throw $exception;
        }
    }

    private function responseFor(Request $request, VenueExternalRentalClaim $claim, Actor $actor): JsonResponse|RedirectResponse
    {
        $data = $this->service->describe($claim, $actor);
        return $request->expectsJson()
            ? response()->json($data)->header('Cache-Control', 'private, no-store')
            : redirect()->route('account.rental-conversations.show', $claim->chain->edges()->firstOrFail());
    }

    public function link(Request $request, VenueExternalRentalClaim $claim): \Illuminate\Http\Response
    {
        return \App\Presentation\Theming\ThemeResolver::page('events.external-claim-link', app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvents::class)->candidates($claim, $this->actor($request)))
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function saveLink(Request $request, VenueExternalRentalClaim $claim): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request);
        try {
            $updated = app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvents::class)->save($claim, $actor, $request->all());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if (! $request->expectsJson() && in_array($exception->getStatusCode(), [409, 422], true)) {
                return redirect()->route('account.venue-bookings.index')->with('error', $exception->getMessage() ?: 'Связь изменилась. Обновите заявку.');
            }
            throw $exception;
        }
        if ($request->expectsJson()) return response()->json($this->service->describe($updated, $actor))->header('Cache-Control', 'private, no-store');
        if ($request->input('action') === 'create') {
            $event = $updated->plannedEvent ?? $updated->record?->booking?->event;
            if ($event !== null) return redirect()->route('events.show', $event->routeIdentifier());
        }
        return redirect()->route('account.venue-bookings.index');
    }

    public function moderation(Request $request): \Illuminate\Http\Response
    {
        return \App\Presentation\Theming\ThemeResolver::page('venue-bookings.external-claim-moderation',
            app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimHandover::class)->listing($this->actor($request)))
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function handover(Request $request, VenueExternalRentalClaim $claim): JsonResponse|RedirectResponse
    {
        app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimHandover::class)->transfer($claim, $this->actor($request), $request->all());
        return $request->expectsJson() ? response()->json(['status' => 'transferred'])->header('Cache-Control', 'private, no-store')
            : redirect()->route('account.external-rental-claims.moderation')->with('status', 'Заявка передана сотруднику.');
    }

    public function download(Request $request, VenueExternalRentalClaim $claim, string $file): StreamedResponse
    {
        $document = $this->service->file($claim, $this->actor($request), $file);
        abort_unless(Storage::disk('local')->exists($document->path), 404);
        return Storage::disk('local')->download($document->path, $document->name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
