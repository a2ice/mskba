<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Coordination\Domain\Models\VenueRentalCoordination;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Application\Services\VenueUserRestrictionService;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Enums\VenueUserRestrictionTypeEnum;
use App\Modules\VenueBooking\Application\Queries\GetBookingDetails;
use App\Modules\VenueBooking\Application\Services\RentalCancellationAssessment;
use App\Modules\VenueBooking\Application\Services\VenueBookingActionState;
use App\Modules\VenueBooking\Application\Services\VenueBookingAuthorization;
use App\Modules\VenueBooking\Application\UseCases\AcceptVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\CancelVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\ConfirmVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\GetContributionSummaryHandler;
use App\Modules\VenueBooking\Application\UseCases\RejectVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RequestVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingConflictException;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingConversation;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class VenueBookingController extends Controller
{
    public function __construct(private readonly GetBookingDetails $details) {}

    public function store(
        Request $request,
        CurrentActorResolver $actors,
        RequestVenueBookingHandler $bookings,
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate(['quote_id' => ['required', 'uuid']]);
        [$idempotencyKey, $correlationId] = $this->commandIdentifiers($request);

        try {
            $booking = $bookings->handle($actors->resolveForRequest($request), $validated['quote_id'], $idempotencyKey, $correlationId);
        } catch (VenueBookingTransitionException $exception) {
            return $this->error($request, $exception);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'booking_id' => $booking->public_id,
                'status' => $booking->status->value,
                'status_label' => $booking->status->label(),
                'details_url' => route('account.venue-bookings.show', $booking),
                'status_url' => route('account.venue-bookings.status', $booking),
            ], 201);
        }

        return redirect()->route('account.venue-bookings.show', $booking)->with('status', 'Заявка на аренду отправлена.');
    }

    public function show(
        Request $request,
        VenueBooking $venueBooking,
        CurrentActorResolver $actors,
        VenueBookingAuthorization $authorization,
        VenueBookingActionState $actions,
        GetContributionSummaryHandler $contributions,
        VenueCommercialAccess $commercialAccess,
        VenueUserRestrictionService $restrictions,
    ): JsonResponse|Response {
        $venueBooking->load(['venue', 'venueInterest.event', 'event', 'eventIntent', 'requester', 'transitions.actor.user', 'attendanceRounds.responses.user', 'extensionRequests.requestedByActor.user', 'extensionRequests.reviewedByActor.user', 'paymentAttempt', 'externalHold', 'invoices']);
        $actor = $actors->resolveForRequest($request);

        try {
            $authorization->assertCanView($actor, $venueBooking, $venueBooking->venue);
        } catch (VenueBookingTransitionException $exception) {
            abort($exception->errorCode === 'BOOKING_FORBIDDEN' ? 403 : 409, $exception->getMessage());
        }

        $actionState = $actions->for($venueBooking, $actor);
        $detailsPayload = $this->details->handle($venueBooking, $actor);
        if ($request->expectsJson()) {
            return response()->json($detailsPayload);
        }

        $attendanceRound = $venueBooking->attendanceRounds->sortByDesc('id')->first();
        $rentalCoordination = VenueRentalCoordination::query()
            ->with('participants.user')
            ->where('venue_booking_id', $venueBooking->id)
            ->first();
        $conversation = null;
        $conversationUnread = (int) data_get($detailsPayload, 'conversation.unread_count', 0);
        $contributionSummary = null;
        if (config('features.venue_rental.contributions')) {
            try {
                $contributionSummary = $contributions->handle($venueBooking, $actor, $request->route()?->getName());
            } catch (VenueBookingTransitionException) {
                // Commercial viewers do not automatically receive participant contribution data.
            }
        }
        if (config('features.venue_rental.conversations')) {
            $conversation = VenueBookingConversation::query()
                ->with(['messages' => fn ($query) => $query->with('authorActor.user')->latest('id')->limit(30), 'readMarkers'])
                ->where($venueBooking->conversationLookup())
                ->first();
            if ($actor->user?->hasSystemRole(UserSystemRoleEnum::SUPERADMIN)) {
                AuditLog::query()->create([
                    'actor_id' => $actor->id, 'auditable_type' => VenueBooking::class,
                    'auditable_id' => $venueBooking->id, 'event' => 'conversation_viewed_for_support',
                    'old_values' => [], 'new_values' => [], 'metadata' => ['route' => $request->route()?->getName()],
                ]);
            }
        }
        $currentUser = $request->user()?->canonical();
        $isRequester = $currentUser?->id === $venueBooking->requester?->canonical()->id;
        $isAdministrator = $currentUser !== null
            && $currentUser->isConfirmed()
            && $currentUser->system_role->atLeast(UserSystemRoleEnum::ADMIN);
        $rentalRequesterRestriction = null;
        if ($isAdministrator && $venueBooking->requester !== null) {
            $rentalRequesterRestriction = $restrictions->active(
                $venueBooking->venue,
                $venueBooking->requester,
                VenueUserRestrictionTypeEnum::RENTAL_REQUEST,
            );
        }

        $canViewPayment = $isRequester || ($actor->user !== null
            && ($commercialAccess->allows($actor->user, $venueBooking->venue, VenuePermissionEnum::VIEW_PAYMENTS)
                || ($venueBooking->venue_court_id !== null
                    && ($court = \App\Modules\Venue\Domain\Models\VenueCourt::query()
                        ->where('venue_id', $venueBooking->venue_id)->find($venueBooking->venue_court_id)) !== null
                    && $commercialAccess->allowsForCourt($actor->user, $court, VenuePermissionEnum::VIEW_PAYMENTS))));
        $canApproveExtensions = false;
        $canRejectExtensions = false;
        $canConfirmPayment = false;
        try {
            $authorization->assertCanConfirmBooking($actor, $venueBooking->venue, $venueBooking);
            $canApproveExtensions = true;
        } catch (VenueBookingTransitionException) {
        }
        try {
            $authorization->assertCanRejectBooking($actor, $venueBooking->venue, $venueBooking);
            $canRejectExtensions = true;
        } catch (VenueBookingTransitionException) {
        }
        try {
            $authorization->assertCanConfirmPayment($actor, $venueBooking->venue, $venueBooking);
            $canConfirmPayment = true;
        } catch (VenueBookingTransitionException) {
        }

        $usesInvoices = (bool) data_get($venueBooking->quote_snapshot, 'policy.invoice_workflow', false);
        $usesExternalHold = (bool) data_get($venueBooking->quote_snapshot, 'policy.external_hold_required', false);
        $invoiceManager = app(\App\Modules\VenueBooking\Application\Services\VenueRentalInvoiceManager::class);
        $canInvoicePortal = $usesInvoices && $invoiceManager->canManagePortal($actor);
        $canIssueBuyerInvoice = $usesInvoices && $invoiceManager->canReceiveBuyer($venueBooking, $actor);
        $canConfirmExternalHold = false;
        if ($usesExternalHold
            && $venueBooking->status === \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::REQUESTED) {
            try {
                $authorization->assertCanConfirmBooking($actor, $venueBooking->venue, $venueBooking);
                $canConfirmExternalHold = true;
            } catch (VenueBookingTransitionException) {
            }
        }
        $invoiceAgentUserId = data_get($venueBooking->quote_snapshot, 'pricing.commissions.agent.user_id');
        $visibleInvoices = $usesInvoices
            ? $venueBooking->invoices->filter(static function ($invoice) use (
                $isRequester, $canIssueBuyerInvoice, $canInvoicePortal, $actor, $invoiceAgentUserId,
            ): bool {
                return match ($invoice->kind) {
                    'buyer' => $isRequester || $canIssueBuyerInvoice || $canInvoicePortal,
                    'agent_portal' => $canInvoicePortal
                        || ($invoiceAgentUserId !== null && (int) $invoiceAgentUserId === (int) $actor->user_id),
                    'portal_venue' => $canInvoicePortal,
                    default => false,
                };
            })->values() : collect();

        return ThemeResolver::page('venue-bookings.show', [
            'booking' => $venueBooking,
            'actions' => $actionState,
            'attendanceRound' => $attendanceRound,
            'attendanceCandidates' => $rentalCoordination?->participants->whereNull('left_at')->values() ?? collect(),
            'isRequester' => $isRequester,
            'isAdministrator' => $isAdministrator,
            'rentalRequesterRestriction' => $rentalRequesterRestriction,
            'canApproveExtensions' => $canApproveExtensions,
            'canRejectExtensions' => $canRejectExtensions,
            'canConfirmPayment' => $canConfirmPayment,
            'canViewPayment' => $canViewPayment,
            'usesInvoices' => $usesInvoices,
            'usesExternalHold' => $usesExternalHold,
            'canIssueBuyerInvoice' => $canIssueBuyerInvoice,
            'canInvoicePortal' => $canInvoicePortal,
            'canConfirmExternalHold' => $canConfirmExternalHold,
            'visibleInvoices' => $visibleInvoices,
            'invoiceCardViewer' => $actor,
            'invoiceTemplates' => $canIssueBuyerInvoice ? $invoiceManager->applicableTemplates($venueBooking, $actor) : collect(),
            'invoicePaymentProfiles' => $canIssueBuyerInvoice
                ? \App\Modules\VenueBooking\Domain\Models\VenueRentalPaymentProfile::query()
                    ->where('owner_user_id', $actor->user_id)
                    ->where('venue_id', $venueBooking->venue_id)->latest('id')->get() : collect(),
            'conversation' => $conversation,
            'conversationUnread' => $conversationUnread,
            'contributionSummary' => $contributionSummary,
            'interestLink' => $venueBooking->venueInterest !== null
                && $currentUser !== null
                && app(\App\Modules\Event\Application\Services\EventVenueInterestService::class)
                    ->canParticipateInThread($currentUser, $venueBooking->venueInterest)
                ? route('events.interests.show', [
                    'event' => $venueBooking->venueInterest->event->routeIdentifier(),
                    'interest' => $venueBooking->venueInterest->id,
                ]) : null,
        ]);
    }

    public function status(
        Request $request,
        VenueBooking $venueBooking,
        CurrentActorResolver $actors,
        VenueBookingAuthorization $authorization,
    ): JsonResponse {
        $venueBooking->loadMissing(['venue', 'requester.profile.activeAvatar', 'event', 'paymentAttempt', 'extensionRequests']);
        $actor = $actors->resolveForRequest($request);

        try {
            $authorization->assertCanView($actor, $venueBooking, $venueBooking->venue);

            return response()->json($this->details->handle($venueBooking, $actor));
        } catch (VenueBookingTransitionException $exception) {
            return response()->json([
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'BOOKING_FORBIDDEN' ? 403 : 409);
        }
    }

    public function accept(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, AcceptVenueBookingHandler $handler): JsonResponse|RedirectResponse
    {
        [$key, $correlation] = $this->commandIdentifiers($request);
        $actor = $actors->resolveForRequest($request);

        return $this->command($request, $venueBooking, $actor, fn () => $handler->handle($venueBooking->id, $actor, $this->version($request), $key, $correlation), 'Заявка принята, слот удерживается.');
    }

    public function reject(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, RejectVenueBookingHandler $handler): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        [$key, $correlation] = $this->commandIdentifiers($request);
        $actor = $actors->resolveForRequest($request);

        return $this->command($request, $venueBooking, $actor, fn () => $handler->handle($venueBooking->id, $actor, $validated['reason'] ?? null, $this->version($request), $key, $correlation), 'Заявка отклонена.');
    }

    public function cancellationAssessment(
        Request $request,
        VenueBooking $venueBooking,
        CurrentActorResolver $actors,
        RentalCancellationAssessment $assessment,
    ): JsonResponse {
        $validated = $request->validate(['version' => ['nullable', 'integer', 'min:1']]);

        try {
            $result = $assessment->handle(
                $venueBooking->id,
                $actors->resolveForRequest($request),
                isset($validated['version']) ? (int) $validated['version'] : null,
            );
        } catch (VenueBookingTransitionException $exception) {
            return response()->json([
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'BOOKING_FORBIDDEN' ? 403 : 409)
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function cancel(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, CancelVenueBookingHandler $handler): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        [$key, $correlation] = $this->commandIdentifiers($request);
        $actor = $actors->resolveForRequest($request);

        return $this->command($request, $venueBooking, $actor, fn () => $handler->handle($venueBooking->id, $actor, $validated['reason'] ?? null, $this->version($request), $key, $correlation), 'Бронь отменена.');
    }

    public function confirm(Request $request, VenueBooking $venueBooking, CurrentActorResolver $actors, ConfirmVenueBookingHandler $handler): JsonResponse|RedirectResponse
    {
        [$key, $correlation] = $this->commandIdentifiers($request);
        $actor = $actors->resolveForRequest($request);

        return $this->command($request, $venueBooking, $actor, fn () => $handler->handle($venueBooking->id, $actor, $this->version($request), $key, $correlation), 'Бронь подтверждена.');
    }

    /** @param callable(): VenueBooking $callback */
    private function command(Request $request, VenueBooking $reference, Actor $actor, callable $callback, string $message): JsonResponse|RedirectResponse
    {
        try {
            $booking = $callback();
        } catch (VenueBookingTransitionException $exception) {
            return $this->error($request, $exception, $reference, $actor);
        }

        if ($request->expectsJson()) {
            return response()->json($this->details->handle($booking, $actor));
        }

        return back()->with('status', $message);
    }

    private function error(Request $request, VenueBookingTransitionException $exception, ?VenueBooking $booking = null, ?Actor $actor = null): JsonResponse|RedirectResponse
    {
        $status = $exception->errorCode === 'BOOKING_FORBIDDEN' ? 403 : 409;

        if ($request->expectsJson()) {
            $payload = [
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'suggested_starts_at' => $exception instanceof VenueBookingConflictException
                    ? $exception->suggestedStartsAt
                    : [],
            ];
            if ($exception->errorCode === 'BOOKING_VERSION_CONFLICT' && $booking !== null && $actor !== null) {
                $payload['current_state'] = $this->details->handle($booking->fresh(), $actor);
            }

            return response()->json($payload, $status);
        }

        return back()->withInput()->with('error', $exception->getMessage());
    }

    private function version(Request $request): ?int
    {
        $value = $request->input('version');

        return $value === null ? null : (int) $value;
    }

    /** @return array{string, string|null} */
    private function commandIdentifiers(Request $request): array
    {
        $key = $request->header('Idempotency-Key', $request->input('idempotency_key'));
        validator(['key' => $key], ['key' => ['required', 'uuid']])->validate();
        $correlation = $request->header('X-Correlation-ID', $request->input('correlation_id'));
        validator(['correlation' => $correlation], ['correlation' => ['nullable', 'uuid']])->validate();

        return [(string) $key, $correlation === null ? null : (string) $correlation];
    }
}
