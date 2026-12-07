<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\VenueBooking\Domain\Models\VenueBookingQuote;
use InvalidArgumentException;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh;
use App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Presentation\Theming\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class VenueRentalQuoteController extends Controller
{
    public function show(Request $request, Venue $venue): Response
    {
        abort_unless($venue->isPubliclyVisible(), 404);
        $policy = VenueBookingPolicy::query()
            ->where('venue_id', $venue->id)
            ->where('active_marker', true)
            ->where('is_enabled', true)
            ->firstOrFail();
        $court = $this->resolveCourt($venue, (string) $request->query('court', ''));

        return ThemeResolver::page('venues.rental-quote', [
            'venue' => $venue,
            'policy' => $policy,
            'court' => $court,
            'courts' => $venue->courts()->published()->get(),
            'quote' => null,
        ]);
    }

    /** Resume a non-occupying request after authentication without posting a booking. */
    public function prepareRequest(Request $request, Venue $venue): Response
    {
        [$submitted, $court, $interval] = $this->validateInquiry($request, $venue);
        $policy = $interval['policy'];
        return ThemeResolver::page('venues.rental-quote', [
            'venue' => $venue,
            'policy' => $policy,
            'court' => $court,
            'inquiryOnly' => true,
            'publicManager' => app(\App\Modules\Venue\Application\Services\PublicVenueManagerContacts::class)->forVenue($venue),
            'courts' => $venue->courts()->published()->get(),
            'quote' => null,
            'submitted' => $submitted,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Guest explicitly submits a question; keep its private payload in the session. */
    public function stageInquiry(Request $request, Venue $venue): RedirectResponse
    {
        abort_if($request->user() !== null, 409);
        [$data, $court, $interval] = $this->validateInquiry($request, $venue);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:4000']]);
        $token = (string) \Illuminate\Support\Str::uuid();
        $request->session()->put('rental.inquiry_intent', [
            'token' => $token, 'venue_id' => $venue->id, 'expires_at' => now()->addHour()->timestamp,
            'payload' => [...$data, 'note' => $note['note'] ?? null, 'idempotency_key' => $token],
        ]);
        $resume = route('venues.pre-requests.resume', [$venue->id, $token]);
        app(\App\Modules\Identity\Presentation\Http\Support\SafeAuthenticationRedirectResolver::class)
            ->rememberIntended($request, $resume);
        return $request->input('next') === 'register'
            ? redirect()->route('venues.pre-requests.registration', [$venue->id, $token])
            : redirect()->route('login');
    }

    private function validateInquiry(Request $request, Venue $venue): array
    {
        abort_unless($venue->isPubliclyVisible(), 404);
        $submitted = $request->validate([
            'venue_court_id' => ['required', 'integer', Rule::exists('venue_courts', 'id')->where('venue_id', $venue->id)->whereNull('deleted_at')],
            'starts_at' => ['required', 'date'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'scope' => ['required', Rule::enum(VenueBookingScopeEnum::class)],
        ]);
        $court = $venue->courts()->published()->findOrFail($submitted['venue_court_id']);
        try {
            $interval = app(\App\Modules\VenueBooking\Application\Services\VenueRentalIntervalPolicy::class)->validate(
                $venue, CarbonImmutable::parse($submitted['starts_at'], $venue->schedule()->value('timezone') ?: config('app.timezone')),
                (int) $submitted['duration_minutes'], VenueBookingScopeEnum::from($submitted['scope']), $court,
            );
            app(VenueEventAvailability::class)->assertInquiryAllowed($venue,
                $interval['normalizedStart']->setTimezone($interval['databaseTimezone']),
                $interval['endsAt']->setTimezone($interval['databaseTimezone']),
                VenueBookingScopeEnum::from($submitted['scope']), $court);
        } catch (VenueBookingPolicyException|InvalidArgumentException $exception) {
            abort(409, $exception->getMessage());
        }
        return [$submitted, $court, $interval];
    }

    public function quote(
        Request $request,
        Venue $venue,
        QuoteVenueBookingHandler $quotes,
        FindSportOnDemandRefresh $refresh,
    ): JsonResponse|Response|RedirectResponse {
        abort_unless($venue->isPubliclyVisible(), 404);
        $validated = $request->validate([
            'venue_court_id' => [
                'nullable',
                'integer',
                Rule::exists('venue_courts', 'id')->where(fn ($query) => $query
                    ->where('venue_id', $venue->id)
                    ->whereNull('deleted_at')),
            ],
            'coupon_code' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'starts_at' => ['required', 'date'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'scope' => ['required', Rule::enum(VenueBookingScopeEnum::class)],
        ]);
        $court = isset($validated['venue_court_id'])
            ? VenueCourt::query()->where('venue_id', $venue->id)->published()->findOrFail((int) $validated['venue_court_id'])
            : $this->resolveCourt($venue, '');

        if ($venue->occupancy_requires_confirmation) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Занятость уточняется. Отправьте запрос на аренду.', 'code' => 'RENTAL_REQUEST_REQUIRED'], 422);
            }
            return redirect()->route('venues.pre-requests.prepare', [
                'venue' => $venue->id,
                'venue_court_id' => $court->id,
                'starts_at' => $validated['starts_at'],
                'duration_minutes' => $validated['duration_minutes'],
                'scope' => $validated['scope'],
            ]);
        }

        try {
            // An open day dialog can cross FindSport's 5-minute freshness
            // boundary before the visitor submits. Recheck/refresh through
            // the same guarded source lock as the day API, then let the
            // canonical quote availability service make the final decision.
            $refresh->forCourt($court);
            $timezone = $venue->schedule()->value('timezone') ?: config('app.timezone', 'Europe/Moscow');
            $quote = $quotes->handle(
                $venue,
                CarbonImmutable::parse($validated['starts_at'], $timezone),
                (int) $validated['duration_minutes'],
                VenueBookingScopeEnum::from($validated['scope']),
                $request->user(),
                $court,
                $validated['coupon_code'] ?? null,
            );
        } catch (VenueBookingPolicyException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage(), 'code' => 'QUOTE_UNAVAILABLE'], 422);
            }

            return ThemeResolver::page('venues.rental-quote', [
                'venue' => $venue,
                'policy' => VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first(),
                'court' => $court,
                'courts' => $venue->courts()->published()->get(),
                'quote' => null,
                'submitted' => $validated,
                'error' => ['code' => 422, 'message' => $exception->getMessage()],
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'quote_id' => $quote->publicId,
                'policy_version_id' => $quote->policyVersionId,
                'policy_version' => $quote->policyVersion,
                'venue_court_id' => $court->id,
                'venue_court_name' => $court->name,
                'scope' => $quote->scope->value,
                'starts_at' => $quote->startsAt->toIso8601String(),
                'ends_at' => $quote->endsAt->toIso8601String(),
                'amount_minor' => $quote->amountMinor,
                'personal_discount' => $quote->personalDiscount === null ? null : [
                    'original_amount_minor' => $quote->personalDiscount['original_amount_minor'],
                    'discount_minor' => $quote->personalDiscount['discount_minor'],
                    'final_amount_minor' => $quote->amountMinor,
                    'reason' => $quote->personalDiscount['reason'],
                ],
                'currency' => $quote->currency,
                'requires_payment' => $quote->requiresPayment,
                'hold_duration_minutes' => $quote->holdDurationMinutes,
                'payment_window_minutes' => $quote->paymentWindowMinutes,
                'valid_until' => $quote->validUntil->toIso8601String(),
            ])->header('Cache-Control', 'private, no-store');
        }

        return ThemeResolver::page('venues.rental-quote', [
            'venue' => $venue,
            'policy' => VenueBookingPolicy::query()->findOrFail($quote->policyVersionId),
            'court' => $court,
            'courts' => $venue->courts()->published()->get(),
            'quote' => $quote,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Read-only status for an existing price quote. The random quote UUID is
     * the capability; only availability and expiration are returned. No
     * applicant, payment, or other booking details are disclosed.
     */
    public function status(
        Request $request,
        Venue $venue,
        VenueEventAvailability $availability,
        FindSportOnDemandRefresh $refresh,
    ): JsonResponse {
        abort_unless($venue->isPubliclyVisible(), 404);
        $input = $request->validate(['quote_id' => ['required', 'uuid']]);
        $quote = VenueBookingQuote::query()
            ->where('venue_id', $venue->id)->where('public_id', $input['quote_id'])
            ->firstOrFail();
        $court = $venue->courts()->published()->find($quote->venue_court_id);
        if ($court === null || $court->trashed()) {
            return response()->json(['available' => false, 'reason' => 'unavailable']);
        }
        if (! $quote->valid_until->isFuture()) {
            return response()->json(['available' => false, 'reason' => 'expired']);
        }

        // Refresh the approved source through the same guarded, shared
        // FindSport lock. A failed refresh never turns a stale slot into free.
        $refresh->forCourt($court);

        try {
            $availability->assertAvailable(
                $venue,
                CarbonImmutable::instance($quote->starts_at)->setTimezone((string) config('app.timezone', 'UTC')),
                CarbonImmutable::instance($quote->ends_at)->setTimezone((string) config('app.timezone', 'UTC')),
                scope: $quote->scope,
                court: $court,
                allowEndAtMidnight: true,
            );
        } catch (InvalidArgumentException) {
            return response()->json(['available' => false, 'reason' => 'unavailable']);
        }

        return response()->json(['available' => true, 'reason' => null]);
    }

    private function resolveCourt(Venue $venue, string $identifier): VenueCourt
    {
        if ($identifier !== '') {
            return VenueCourt::query()
                ->where('venue_id', $venue->id)
                ->whereRouteIdentifier($identifier)
                ->published()
                ->firstOrFail();
        }

        return $venue->primaryCourt()->published()->first() ?? $venue->courts()->published()->firstOrFail();
    }
}
