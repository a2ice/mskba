<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Dashboard\Application\Providers\NeedsAttentionProvider;
use App\Modules\Dashboard\Application\Providers\VenueRentalInboxProvider;
use App\Modules\Dashboard\Infrastructure\Broadcasting\DashboardWidgetsInvalidatedBroadcast;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\VenueRentalPreRequests;
use App\Modules\VenueBooking\Application\UseCases\AcceptVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\CancelVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\ConfirmVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use App\Modules\VenueBooking\Application\UseCases\SendVenueBookingMessageHandler;
use App\Modules\VenueBooking\Domain\Enums\VenueRentalPreRequestStatus;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingConversation;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class VenueRentalPreRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.conversations', true);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-16 10:00:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_customer_creates_idempotent_non_occupying_pre_request_without_event_or_payment(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $key = (string) Str::uuid();
        $pre = $this->pre($venue, $actor, $key);
        $this->assertSame($pre->id, $this->pre($venue, $actor, $key)->id);
        $chain = \App\Modules\VenueBooking\Domain\Models\RentalConversationChain::query()
            ->where('pre_request_id', $pre->id)->sole();
        $this->assertNull($chain->venue_booking_id);
        $this->assertSame('customer', $chain->edges->first()->from_role);
        $this->assertDatabaseCount('rental_conversation_chains', 1);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('venue_booking_conversations', 1);
        $this->assertTrue(app(VenueRentalPreRequests::class)->can($owner, $pre, 'offer'));
        $this->assertHttpFailure(409, fn () => app(VenueRentalPreRequests::class)->create($actor, $venue,
            $venue->primaryCourt()->firstOrFail(), $pre->starts_at, 120, VenueBookingScopeEnum::WHOLE, $key));
        $this->assertDatabaseHas('user_notifications', ['user_id' => $owner->id, 'title' => 'Уточнение аренды']);
        $notificationCount = \App\Modules\Notification\Domain\Models\UserNotification::query()->count();
        app(VenueRentalPreRequests::class)->notifyMessage($pre->conversation->messages()->firstOrFail()->id);
        $this->assertSame($notificationCount, \App\Modules\Notification\Domain\Models\UserNotification::query()->count());
        $this->actingAs($customer)->get(route('account.venue-pre-requests.show', $pre))->assertOk();
    }

    public function test_schedule_studio_inquiry_with_unknown_price_does_not_create_quote_or_hold(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        // Existing zero tariff + a paid court means price is not yet defined.
        $court->update(['requires_payment' => true]);
        $start = CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Moscow');
        $this->actingAs($customer);
        $day = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), '2026-11-18');
        $cell = collect($day['slots'])->firstWhere('starts_at', '12:00');
        $this->assertSame('unknown', $cell['status']);
        $this->assertTrue($cell['inquiry_allowed']);
        $this->assertFalse($cell['selectable']);
        $this->assertNull($cell['price_minor']);
        $payload = ['venue_court_id' => $court->id, 'starts_at' => $start->toIso8601String(),
            'duration_minutes' => 60, 'scope' => 'whole', 'note' => 'Уточните стоимость.',
            'idempotency_key' => (string) Str::uuid()];
        $this->get(route('venues.pre-requests.prepare', ['venue' => $venue->id,
            'venue_court_id' => $court->id, 'starts_at' => $start->toIso8601String(), 'duration_minutes' => 60, 'scope' => 'whole']))
            ->assertOk()->assertSee('Уточнить аренду');
        $url = route('venues.pre-requests.store', $venue->id);
        $result = $this->postJson($url, $payload)->assertCreated()->json();
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('pre_request_id', $result['pre_request_id']);
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $owner->id, 'title' => 'Уточнение аренды']);
        $pre = VenueRentalPreRequest::query()->sole();
        $this->confirmFreeForOffer($pre, $representative);
        try {
            app(VenueRentalPreRequests::class)->offer($pre, $representative);
            $this->fail('A request must not weaken the ordinary quote price check.');
        } catch (\App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException $exception) {
            $this->assertStringContainsString('положительная цена', $exception->getMessage());
        }
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_public_calendar_uses_policy_horizon_but_never_invents_occupancy_beyond_source_window(): void
    {
        [, , $venue] = $this->venue();
        $court = $venue->primaryCourt()->firstOrFail();
        $service = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class);
        $today = CarbonImmutable::now('Europe/Moscow')->startOfDay();
        $later = $today->addDays(15)->toDateString();
        $this->assertSame($today->addDays(90)->toDateString(), $service->maximumDisplayDate($venue, $court)->toDateString());
        $day = $service->forDate($venue, $court, $later);
        $cell = collect($day['slots'])->firstWhere('starts_at', '12:00');
        $this->assertSame('unknown', $cell['status']);
        $this->assertFalse($cell['selectable']);
        $this->assertTrue($cell['inquiry_allowed']);
        $search = ['venue' => $venue->id, 'venue_court_id' => $court->id, 'date' => $later,
            'search_until' => $later, 'search_from_time' => '12:00', 'search_to_time' => '13:00'];
        $this->getJson(route('venues.schedule.day', $search))->assertOk()
            ->assertJsonPath('days.0.date', $later)
            ->assertJsonPath('days.0.slots.0.status', 'unknown')
            ->assertJsonPath('days.0.slots.0.selectable', false)
            ->assertJsonPath('days.0.slots.0.inquiry_allowed', true)
            ->assertJsonMissingPath('days.0.slots.0.booking_group');
        $calendar = ['venue' => $venue->id, 'venue_court_id' => $court->id, 'date' => $later,
            'calendar_until' => $today->addDays(23)->toDateString()];
        $batch = $this->getJson(route('venues.schedule.day', $calendar))->assertOk()
            ->assertJsonCount(9, 'days')->assertJsonPath('days.0.date', $later)
            ->assertJsonPath('days.8.date', $today->addDays(23)->toDateString())->json();
        $batchCell = collect($batch['days'][0]['slots'])->firstWhere('starts_at', '12:00');
        $this->assertSame('unknown', $batchCell['status']);
        $this->assertTrue($batchCell['inquiry_allowed']);
        $this->assertFalse($batchCell['selectable']);
        $this->assertArrayNotHasKey('pricing_breakdown', $batchCell);
        $this->getJson(route('venues.schedule.day', [...$calendar, 'calendar_until' => $today->addDays(24)->toDateString()]))->assertUnprocessable();
        $this->getJson(route('venues.schedule.day', [...$search, 'search_until' => $today->addDays(24)->toDateString()]))->assertUnprocessable();
        $this->getJson(route('venues.schedule.day', [...$search, 'date' => $today->addDays(91)->toDateString(),
            'search_until' => $today->addDays(91)->toDateString()]))->assertUnprocessable();
        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->get(route('venues.rental.show', $venue->id))->assertOk()
            ->assertSee('data-calendar-max-date="'.$today->addDays(90)->toDateString().'"', false)
            ->assertSee('data-to="'.$today->addDays(90)->toDateString().'"', false);
        $this->expectException(\InvalidArgumentException::class);
        $service->forDate($venue, $court, $today->addDays(91)->toDateString());
    }

    public function test_public_calendar_uses_exact_half_scope_and_half_tariff(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, $this->policyData(true));
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update(['requires_payment' => true, 'whole_price_per_step_minor' => 1000, 'half_price_per_step_minor' => 600]);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($court,
            [['date' => '2026-11-18', 'start' => 720, 'end' => 840]], 'available', $owner->id);
        $start = CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Moscow')->setTimezone(config('app.timezone'));
        foreach ([[VenueBookingScopeEnum::HALF_A, $start], [VenueBookingScopeEnum::WHOLE, $start->addHour()]] as [$scope, $time]) {
            VenueBooking::query()->create(['venue_id' => $venue->id, 'venue_court_id' => $court->id,
                'created_by_actor_id' => $actor->id, 'requester_user_id' => $customer->id,
                'status' => VenueBookingStatusEnum::CONFIRMED, 'scope' => $scope,
                'starts_at' => $time, 'ends_at' => $time->addHour()]);
        }
        $params = ['venue' => $venue->id, 'venue_court_id' => $court->id, 'date' => '2026-11-18'];
        foreach (['whole', 'half_a', 'half_b'] as $scope) {
            $day = $this->getJson(route('venues.schedule.day', [...$params, 'scope' => $scope]))
                ->assertOk()->assertJsonPath('scope', $scope)->assertJsonPath('booking_enabled', true)->json();
            $first = collect($day['slots'])->firstWhere('starts_at', '12:00');
            $second = collect($day['slots'])->firstWhere('starts_at', '13:00');
            $unknown = collect($day['slots'])->firstWhere('starts_at', '14:00');
            $this->assertSame($scope === 'half_b' ? 'available' : 'booked', $first['status']);
            $this->assertSame($scope === 'half_b', $first['selectable']);
            $this->assertSame($scope === 'whole' ? 1000 : 600, $first['price_minor']);
            $this->assertSame('booked', $second['status']);
            $this->assertFalse($second['selectable']);
            $this->assertSame('unknown', $unknown['status']);
            $this->assertFalse($unknown['selectable']);
            $this->assertTrue($unknown['inquiry_allowed']);
            if ($scope === 'half_b') {
                $this->assertNull($first['booking_group']);
            }
        }
        $this->getJson(route('venues.schedule.day', [...$params, 'scope' => 'invalid']))->assertUnprocessable();
        $court->update(['allows_halves' => false]);
        $this->getJson(route('venues.schedule.day', [...$params, 'scope' => 'half_b']))->assertUnprocessable();
        $this->getJson(route('venues.schedule.day', $params))->assertOk()->assertJsonPath('scope', 'whole');
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_portal_calendar_ignores_legacy_venue_timezone_and_keeps_end_of_day_booking(): void
    {
        [$owner, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->update(['timezone' => 'UTC']);
        $timezone = config('app.timezone');
        $date = '2026-11-18';
        $start = CarbonImmutable::parse($date.' 23:30:00', $timezone);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($court,
            [['date' => $date, 'start' => 1380, 'end' => 1440]], 'available', $owner->id);
        VenueBooking::query()->create(['venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $actor->id, 'requester_user_id' => $customer->id,
            'status' => VenueBookingStatusEnum::CONFIRMED, 'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $start, 'ends_at' => $start->addMinutes(30)]);
        $result = $this->getJson(route('venues.schedule.day', ['venue' => $venue->id,
            'venue_court_id' => $court->id, 'date' => $date]))
            ->assertOk()->assertJsonPath('timezone', $timezone)->json();
        $slot = collect($result['slots'])->firstWhere('starts_at', '23:30');
        $this->assertSame('booked', $slot['status']);
        $this->assertSame('24:00', $slot['ends_at']);
        $this->assertNotNull($slot['booking_group']);
        $this->assertFalse($slot['selectable']);
        $this->assertSame('available', collect($result['slots'])->firstWhere('starts_at', '23:00')['status']);
        $this->assertSame('UTC', $venue->schedule()->value('timezone'), 'No rewriting legacy schedule data on read.');
        $this->actingAs($customer)->postJson(route('venues.pre-requests.store', $venue->id), [
            'venue_court_id' => $court->id, 'starts_at' => $date.'T22:00', 'duration_minutes' => 60,
            'scope' => 'whole', 'note' => 'Проверка времени портала', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertSame($date.' 22:00', VenueRentalPreRequest::query()->sole()->starts_at->setTimezone($timezone)->format('Y-m-d H:i'));
    }

    public function test_schedule_studio_unknown_hours_do_not_hide_existing_booking(): void
    {
        [, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        $start = CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Moscow')->setTimezone(config('app.timezone'));
        VenueBooking::query()->create(['venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $actor->id, 'requester_user_id' => $customer->id,
            'status' => VenueBookingStatusEnum::CONFIRMED, 'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $start, 'ends_at' => $start->addHour()]);
        $day = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), '2026-11-18');
        $cell = collect($day['slots'])->firstWhere('starts_at', '12:00');
        $this->assertSame('booked', $cell['status']);
        $this->assertFalse($cell['inquiry_allowed']);
        $this->assertFalse($cell['selectable']);
        $this->actingAs($customer)->postJson(route('venues.pre-requests.store', $venue->id), [
            'venue_court_id' => $court->id, 'starts_at' => $start->toIso8601String(), 'duration_minutes' => 60,
            'scope' => 'whole', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict();
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
    }

    public function test_schedule_studio_inquiry_rejects_explicit_closure_and_invalid_geometry(): void
    {
        [, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->firstOrFail()->exceptions()->create(['date' => '2026-11-18', 'is_closed' => true]);
        $this->actingAs($customer);
        $url = route('venues.pre-requests.store', $venue->id);
        $payload = ['venue_court_id' => $court->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url, $payload)->assertConflict();
        $this->postJson($url, [...$payload, 'starts_at' => '2026-11-19T12:01:00+03:00'])->assertConflict();
        $this->postJson($url, [...$payload, 'starts_at' => '2026-11-19T23:30:00+03:00'])->assertConflict();
        $this->postJson($url, [...$payload, 'starts_at' => '2027-03-01T12:00:00+03:00'])->assertConflict();
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_hidden_court_rejects_new_public_inquiry_but_preserves_existing_request(): void
    {
        [, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        $key = (string) Str::uuid();
        $existing = $this->pre($venue, $actor, $key);

        $court->update(['is_published' => false]);
        $this->assertSame($existing->id, $this->pre($venue, $actor, $key)->id);
        $this->actingAs($customer)->get(route('account.venue-pre-requests.show', $existing))->assertOk();

        // The stale object deliberately still reflects the old publication state.
        $this->assertHttpFailure(404, fn () => app(VenueRentalPreRequests::class)->create(
            $actor, $venue, $court->fresh()->forceFill(['is_published' => true]),
            CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Moscow'),
            60, VenueBookingScopeEnum::WHOLE, (string) Str::uuid(),
        ));
        $this->postJson(route('venues.pre-requests.store', $venue->id), [
            'venue_court_id' => $court->id,
            'starts_at' => '2026-11-18 12:00:00+03:00',
            'duration_minutes' => 60,
            'scope' => VenueBookingScopeEnum::WHOLE->value,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_unknown_occupancy_mode_uses_non_occupying_request_and_preserves_proposal_flow(): void
    {
        [, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $venue->update(['occupancy_requires_confirmation' => true]);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write(
            $venue->primaryCourt()->firstOrFail(),
            [['date' => '2026-11-18', 'start' => 1080, 'end' => 1140]], 'available', $representative->user->id);
        $quote = app(\App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler::class)->handle(
            $venue->refresh(), CarbonImmutable::parse('2026-11-18 18:00', 'Europe/Moscow'), 60,
            VenueBookingScopeEnum::WHOLE, $customer, $venue->primaryCourt()->firstOrFail(),
        );
        try {
            app(\App\Modules\VenueBooking\Application\UseCases\RequestVenueBookingHandler::class)
                ->handle($actor, $quote->publicId, (string) Str::uuid());
            $this->fail('Direct booking must not bypass unknown occupancy mode.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('RENTAL_REQUEST_REQUIRED', $exception->errorCode);
        }
        $pre = $this->pre($venue->refresh(), $actor);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('events', 0);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $booking = $service->offer($pre, $representative);
        $this->assertNull($booking->hold_expires_at);
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->status);
        $this->assertSame(VenueBookingStatusEnum::HELD, $service->respond($pre, $actor, $booking->id, true)->status);
    }

    public function test_owner_proposal_is_an_ordinary_booking_with_provenance_and_requires_customer_consent(): void
    {
        [, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $thread = $pre->conversation->id;
        config()->set('features.venue_rental.portal', true);
        config()->set('features.venue_rental_rollout.mode', 'all');
        $attention = app(NeedsAttentionProvider::class);
        $this->assertSame(0, $attention->getData($customer, [])->total);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $booking = $service->offer($pre, $representative);
        $this->assertSame($booking->id, $service->offer($pre, $representative)->id);
        $chain = app(\App\Modules\VenueBooking\Application\Services\RentalConversationChains::class)->forBooking($booking);
        $this->assertNotNull($chain);
        $this->assertSame($pre->id, $chain->pre_request_id);
        $this->assertNull($chain->venue_booking_id);
        $this->assertDatabaseCount('rental_conversation_chains', 1);
        $actions = $attention->getData($customer, []);
        $this->assertSame(1, $actions->total);
        $this->assertSame('rental_proposal', $actions->items[0]['kind']);
        $this->assertSame(route('account.venue-pre-requests.show', $pre, false), $actions->items[0]['url']);
        $this->assertSame(0, $attention->getData($representative->user, [])->total);
        config()->set('features.venue_rental.portal', false);
        $this->assertSame(0, $attention->getData($customer, [])->total);
        config()->set('features.venue_rental.portal', true);
        $this->assertSame('rental', $booking->flow);
        $this->assertSame($customer->id, $booking->requester_user_id);
        $this->assertSame($representative->id, $booking->created_by_representative_id);
        $this->assertSame($representative->id, $booking->created_by_actor_id);
        $this->assertSame($pre->id, $booking->pre_request_id);
        $this->assertNull($booking->event_id);
        $this->assertNull($booking->hold_expires_at);
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->status);
        try {
            app(AcceptVenueBookingHandler::class)->handle($booking->id, $representative);
            $this->fail('Ordinary accept must not bypass customer consent.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('PROPOSAL_NOT_ACCEPTED', $exception->errorCode);
        }
        $snapshot = $booking->quote_snapshot;
        $accepted = $service->respond($pre, $actor, $booking->id, true);
        $this->assertSame(VenueBookingStatusEnum::HELD, $accepted->status);
        $this->assertNotNull($accepted->proposal_accepted_at);
        $this->assertNotNull($accepted->hold_expires_at);
        $this->assertSame($snapshot, $accepted->quote_snapshot);
        $this->assertSame(VenueRentalPreRequestStatus::RESOLVED, $pre->refresh()->status);
        $this->assertSame(0, $attention->getData($customer, [])->total);
        $this->assertSame($accepted->optimistic_version, $service->respond($pre, $actor, $booking->id, true)->optimistic_version);
        $this->assertSame($thread, $accepted->conversation->id);
        app(ConfirmVenueBookingHandler::class)->handle($booking->id, $representative);
        $cancelled = app(CancelVenueBookingHandler::class)->handle($booking->id, $actor);
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $cancelled->status);
        $this->assertDatabaseCount('events', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_decline_and_new_offer_keep_one_thread_and_old_booking_access(): void
    {
        [, $representative, $venue] = $this->venue();
        [, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $first = $service->offer($pre, $representative);
        $service->respond($pre, $actor, $first->id, false);
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $first->refresh()->status);
        $this->assertNull($first->effective_protection_until);
        $this->assertSame(VenueRentalPreRequestStatus::ACTIVE, $pre->refresh()->status);
        $second = $service->offer($pre, $representative);
        $this->assertNotSame($first->id, $second->id);
        $message = app(SendVenueBookingMessageHandler::class)->handle($first->id, $actor, (string) Str::uuid(), 'Сохранилась ли переписка?');
        $this->assertSame($pre->conversation->id, $message->conversation_id);
        $first->load('preRequestConversation.messages');
        $this->assertSame($message->conversation_id, $first->preRequestConversation->id);
        $this->assertDatabaseCount('venue_booking_conversations', 1);
        $service->withdraw($pre, $actor);
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $second->refresh()->status);
        $this->assertSame(VenueRentalPreRequestStatus::WITHDRAWN, $pre->refresh()->status);
    }

    public function test_proposal_uses_current_customer_pricing_and_preserves_it_for_normal_payment_window(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $publisher = app(PublishVenueBookingPolicyHandler::class);
        $policy = $this->policyData(true);
        $publisher->handle($venue, $owner, $policy);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $booking = $service->offer($pre, $representative);
        $this->assertSame($customer->id, $booking->quote->quoted_for_user_id);
        $snapshot = $booking->quote_snapshot;
        $amount = (int) data_get($snapshot, 'pricing.amount_minor');
        $this->assertGreaterThan(0, $amount);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $publisher->handle($venue, $owner, array_replace($policy, ['whole_price_per_step_minor' => 900]));
        $accepted = $service->respond($pre, $actor, $booking->id, true);
        $this->assertSame($snapshot, $accepted->quote_snapshot);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        config()->set('features.venue_rental.external_payment', true);
        $attempt = app(\App\Modules\VenueBooking\Application\UseCases\OpenVenueBookingPaymentWindowHandler::class)
            ->handle($booking->id, $representative, 'manual', 'Инструкции по оплате');
        $this->assertSame($amount, $attempt->amount_minor);
        $this->assertSame($snapshot, $booking->refresh()->quote_snapshot);
    }

    public function test_only_customer_can_respond_and_revoked_representative_or_disabled_court_cannot_hold(): void
    {
        [, , $venue] = $this->venue();
        [, $customer] = $this->person();
        [$agent, $representative] = $this->person();
        [, $outsider] = $this->person();
        $this->grant($agent, $venue, [VenuePermissionEnum::PROPOSE_EVENT_BOOKING]);
        $pre = $this->pre($venue, $customer);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $booking = $service->offer($pre, $representative);
        $this->assertHttpFailure(403, fn () => $service->respond($pre, $outsider, $booking->id, true));
        $this->assertHttpFailure(404, fn () => $service->respond($pre, $customer, $booking->id + 1000, true));
        $venue->primaryCourt()->firstOrFail()->update(['rental_enabled' => false]);
        $this->assertHttpFailure(409, fn () => $service->respond($pre, $customer, $booking->id, true));
        $this->assertNull($booking->refresh()->proposal_accepted_at);
        $venue->primaryCourt()->firstOrFail()->update(['rental_enabled' => true]);
        $agent->update(['status' => UserStatusEnum::BLOCKED]);
        $this->assertHttpFailure(403, fn () => $service->respond($pre, $customer, $booking->id, true));
        $this->assertNull($booking->refresh()->hold_expires_at);
    }

    public function test_read_write_offer_grants_are_independent_and_scoped_to_the_court(): void
    {
        [, , $venue] = $this->venue();
        [, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        [$reader, $readerActor] = $this->person();
        [$writer, $writerActor] = $this->person();
        [$agent, $agentActor] = $this->person();
        [$outsider] = $this->person();
        $this->grant($reader, $venue, [VenuePermissionEnum::VIEW_EVENT_INTERESTS]);
        $this->grant($writer, $venue, [VenuePermissionEnum::VIEW_BOOKING_REQUESTS]);
        $this->grant($agent, $venue, [VenuePermissionEnum::PROPOSE_EVENT_BOOKING], court: true);
        $service = app(VenueRentalPreRequests::class);
        $this->assertTrue($service->can($reader, $pre));
        $this->assertFalse($service->can($reader, $pre, 'write'));
        $this->assertFalse($service->can($reader, $pre, 'offer'));
        $this->assertTrue($service->can($writer, $pre, 'write'));
        $this->assertFalse($service->can($writer, $pre, 'offer'));
        $this->assertTrue($service->can($agent, $pre, 'offer'));
        $this->assertFalse($service->can($outsider, $pre));
        $this->assertHttpFailure(403, fn () => $service->send($pre, $readerActor, (string) Str::uuid(), 'Нет прав'));
        $this->assertHttpFailure(403, fn () => $service->offer($pre, $writerActor));
        $message = $service->send($pre, $writerActor, (string) Str::uuid(), 'Ответ площадки');
        $this->assertNotNull($message->id);
        $this->confirmFreeForOffer($pre, $agentActor);
        $booking = $service->offer($pre, $agentActor);
        $this->assertSame($agentActor->id, $booking->created_by_representative_id);
        $superadmin = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN]);
        $this->assertTrue($service->can($superadmin, $pre, 'offer'));
        [, , $otherVenue] = $this->venue();
        $this->assertFalse($service->can($agent, $this->pre($otherVenue, $actor), 'offer'));
    }

    public function test_invited_booking_operator_can_offer_only_for_granted_venue_until_revoked(): void
    {
        config()->set('mail.default', 'smtp');
        \Illuminate\Support\Facades\Mail::fake();
        [, $representative, $venue] = $this->venue();
        [, , $otherVenue] = $this->venue();
        [$customer, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $otherPre = $this->pre($otherVenue, $actor);
        $issuer = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $operator = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $invitations = app(\App\Modules\Invitation\Application\Services\AccountInvitationManager::class);
        [$invitation, $url] = $invitations->create(
            $issuer, 'booking-operator@example.test', 'venue', $venue->id,
            'booking_operator', 'Приглашение оператора', null, 7,
        );
        $token = basename(parse_url($url, PHP_URL_PATH));
        $rentals = app(VenueRentalPreRequests::class);

        $this->actingAs($operator)->get(route('account-invitations.show', $token))->assertRedirect();
        $this->get(route('account-invitations.continue'))->assertOk();
        $this->assertNull($invitation->fresh()->accepted_user_id);
        $this->assertFalse($rentals->can($operator, $pre, 'offer'));
        $this->post(route('account-invitations.accept'), [
            'accept_invitation' => '1',
            'invitation_form_key' => app(\App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession::class)->formKey($invitation),
        ])->assertRedirect();
        $this->assertSame('awaiting_account', $invitation->fresh()->progress);
        $this->assertNull($invitation->fresh()->granted_membership_id);
        $this->assertFalse($rentals->can($operator->fresh(), $pre, 'offer'));

        $operator->createProfile([
            'first_name' => 'Иван', 'last_name' => 'Оператор',
            'birth_date' => '1990-01-01', 'gender' => 'male',
        ]);
        $operator->confirmAccount();
        $operator->refresh();
        // Exercise the existing domain continuation; its HTTP transport may
        // change when the shared invitation lifecycle is introduced.
        $completed = $invitations->advance($invitation->fresh(), $operator);
        $this->assertSame('completed', $completed->status);
        $membership = $completed->grantedMembership;
        $this->assertNotNull($membership);
        $this->assertSame('booking_operator', $membership->access_level);
        $this->assertEquals($venue->id, $membership->scope_id);

        $this->actingAs($operator)->get(route('account.venue-pre-requests.show', $pre))->assertOk();
        $this->get(route('account.venue-pre-requests.show', $otherPre))->assertForbidden();
        $this->post(route('account.venue-pre-requests.offer', $otherPre))->assertForbidden();
        // The operator may offer a rental but cannot invent confirmed free time.
        $this->post(route('account.venue-pre-requests.offer', $pre))->assertRedirect()->assertSessionHas('error');
        $this->assertFalse(VenueBooking::query()->where('pre_request_id', $pre->id)->exists());
        $this->confirmFreeForOffer($pre, $representative);
        $this->post(route('account.venue-pre-requests.offer', $pre))->assertRedirect();
        $booking = VenueBooking::query()->where('pre_request_id', $pre->id)->sole();
        $this->assertSame(VenueBookingStatusEnum::REQUESTED, $booking->status);
        $this->assertSame($customer->id, $booking->requester_user_id);
        $this->assertNull($booking->hold_expires_at);

        app(\App\Modules\Venue\Application\UseCases\ManageVenueMembershipHandler::class)
            ->revoke($venue, $membership, $issuer);
        $this->actingAs($operator->fresh())->get(route('account.venue-pre-requests.show', $pre))->assertForbidden();
        $this->post(route('account.venue-pre-requests.offer', $pre))->assertForbidden();

        $invitations->advance($completed->fresh(), $operator->fresh());
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertEquals($membership->id, $completed->fresh()->granted_membership_id);
        $this->assertSame(1, $completed->events()->where('event', 'contract_linked')->count());
        $this->assertFalse($rentals->can($operator->fresh(), $pre, 'offer'));
        $this->assertSame(ContractStatusEnum::INACTIVE, $membership->fresh()->contract->status);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_admin_banner_contract_does_not_grant_rental_access_without_separate_accepted_permission(): void
    {
        [, , $venue] = $this->venue();
        [, , $otherVenue] = $this->venue();
        [, $actor] = $this->person();
        [$recipient] = $this->person();
        $pre = $this->pre($venue, $actor);
        $otherPre = $this->pre($otherVenue, $actor);
        $admin = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $editor = app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class);
        $contracts = app(\App\Modules\Contract\Application\Services\EntityContractManager::class);
        $venueEditor = app(\App\Modules\Venue\Application\Services\AccountVenueEditorAccess::class);
        $rentals = app(VenueRentalPreRequests::class);

        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('backoffice'));
        $contract = $editor->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE->value,
            'scope_id' => $venue->id,
            'user_id' => $recipient->id,
            'name' => 'Баннер площадки',
            'permissions' => [VenuePermissionEnum::EDIT_BANNER->value],
            'change_reason' => 'Проверка изоляции полномочий',
        ]);

        $this->assertSame('pending', $contract->membership->invitation_status->value);
        $this->assertFalse($venueEditor->capabilities($recipient, $venue)['banner']);
        $this->assertFalse($rentals->can($recipient, $pre));
        $contracts->respond($contract->membership, $recipient, true);
        $this->assertTrue($venueEditor->capabilities($recipient, $venue)['banner']);
        $this->assertFalse($venueEditor->capabilities($recipient, $venue)['general']);
        $this->assertFalse($venueEditor->capabilities($recipient, $otherVenue)['banner']);
        $this->actingAs($recipient)->get(route('account.venue-pre-requests.show', $pre))->assertForbidden();

        $this->actingAs($admin);
        $contract = $editor->update($contract, [
            'name' => $contract->name,
            'status' => ContractStatusEnum::ACTIVE->value,
            'permissions' => [VenuePermissionEnum::EDIT_BANNER->value, VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value],
            'change_reason' => 'Дополнительные полномочия требуют согласия',
        ]);
        $this->assertSame('accepted', $contract->membership->fresh()->invitation_status->value);
        $this->assertSame(ContractStatusEnum::ACTIVE, $contract->fresh()->status);
        $proposal = $contract->fresh()->pendingRevision;
        $this->assertNotNull($proposal);
        $this->assertFalse($rentals->can($recipient, $pre));
        $this->assertTrue($venueEditor->capabilities($recipient, $venue)['banner']);
        app(\App\Modules\Contract\Application\Services\ContractRevisionService::class)
            ->respond($contract->id, $proposal->id, $recipient, true);
        $this->assertSame('accepted', $proposal->fresh()->state);

        $this->actingAs($recipient)->get(route('account.venue-pre-requests.show', $pre))->assertOk();
        $this->get(route('account.venue-pre-requests.show', $otherPre))->assertForbidden();
        $this->post(route('account.venue-pre-requests.offer', $pre))->assertForbidden();
        $this->assertTrue($venueEditor->capabilities($recipient, $venue)['banner']);
        $this->assertFalse($venueEditor->capabilities($recipient, $venue)['general']);

        $this->actingAs($admin);
        $editor->update($contract, [
            'name' => $contract->name,
            'status' => ContractStatusEnum::INACTIVE->value,
            'change_reason' => 'Отзыв тестового контракта',
        ]);
        $this->actingAs($recipient)->get(route('account.venue-pre-requests.show', $pre))->assertForbidden();
        $this->assertFalse($venueEditor->capabilities($recipient, $venue)['banner']);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_dashboard_inbox_respects_court_grants_and_revocation(): void
    {
        config()->set('features.venue_rental.portal', true);
        config()->set('features.venue_rental_rollout.mode', 'all');
        [$owner, $representative, $venue] = $this->venue();
        [, , $otherVenue] = $this->venue();
        [$customer, $actor] = $this->person();
        [$agent] = $this->person();
        [$outsider] = $this->person();
        $this->grant($agent, $venue, [VenuePermissionEnum::VIEW_BOOKING_REQUESTS, VenuePermissionEnum::PROPOSE_EVENT_BOOKING], court: true);
        \Illuminate\Support\Facades\Event::fake([DashboardWidgetsInvalidatedBroadcast::class]);
        $pre = $this->pre($venue, $actor);
        $this->pre($otherVenue, $actor);
        \Illuminate\Support\Facades\Event::assertDispatched(DashboardWidgetsInvalidatedBroadcast::class, fn ($event) =>
            $event->broadcastOn()->name === 'private-users.'.$agent->id
            && $event->broadcastWith() === ['sources' => ['venue_rental_inbox'], 'catalog_changed' => false]);
        \Illuminate\Support\Facades\Event::assertNotDispatched(DashboardWidgetsInvalidatedBroadcast::class, fn ($event) =>
            $event->broadcastOn()->name === 'private-users.'.$outsider->id);
        $provider = app(VenueRentalInboxProvider::class);
        $this->assertTrue($provider->isAvailable($agent, []));
        $this->assertFalse($provider->isAvailable($outsider, []));
        $this->assertFalse($provider->isAvailable($customer, []));
        $data = $provider->getData($agent, []);
        $this->assertSame(1, $data->total);
        $this->assertSame($pre->public_id, $data->items[0]['id']);
        $this->assertArrayNotHasKey('requester_user_id', $data->items[0]);
        $this->assertArrayNotHasKey('quote_snapshot', $data->items[0]);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $offer = $service->offer($pre, $representative);
        $this->assertSame(1, $provider->getData($agent, [])->total);
        $service->respond($pre, $actor, $offer->id, true);
        $data = $provider->getData($agent, []);
        $this->assertSame(1, $data->total);
        $this->assertSame($offer->public_id, $data->items[0]['id']);
        $this->assertSame(0, $data->summary['pre_request_total']);
        config()->set('features.venue_rental_rollout.mode', 'off');
        $this->assertFalse($provider->isAvailable($agent, []));
        config()->set('features.venue_rental_rollout.mode', 'all');
        $grant = \App\Modules\Contract\Domain\Models\ContractMembership::query()->where('user_id', $agent->id)->firstOrFail();
        $grant->contract->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->assertFalse($provider->isAvailable($agent->refresh(), []));
    }

    public function test_expired_proposal_cannot_be_accepted_and_stale_expiry_does_not_cancel_accepted_booking(): void
    {
        [, $representative, $venue] = $this->venue();
        [, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($pre, $representative);
        $booking = $service->offer($pre, $representative);
        Carbon::setTestNow($booking->proposal_expires_at);
        $this->assertHttpFailure(409, fn () => $service->respond($pre, $actor, $booking->id, true));
        $service->expireProposal($booking);
        $service->expireProposal($booking);
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $booking->refresh()->status);
        $new = $service->offer($pre, $representative);
        $service->respond($pre, $actor, $new->id, true);
        Carbon::setTestNow($new->proposal_expires_at->addMinute());
        $service->expireProposal($new);
        $this->assertSame(VenueBookingStatusEnum::HELD, $new->refresh()->status);
    }

    public function test_competing_customer_acceptance_rechecks_availability_and_rolls_back_consent(): void
    {
        [, $representative, $venue] = $this->venue();
        [, $firstActor] = $this->person();
        [, $secondActor] = $this->person();
        $first = $this->pre($venue, $firstActor);
        $second = $this->pre($venue, $secondActor);
        $service = app(VenueRentalPreRequests::class);
        $this->confirmFreeForOffer($first, $representative);
        $one = $service->offer($first, $representative);
        $two = $service->offer($second, $representative);
        $service->respond($first, $firstActor, $one->id, true);
        try {
            $service->respond($second, $secondActor, $two->id, true);
            $this->fail('The slot must be rechecked under the venue mutex.');
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame('BOOKING_CONFLICT', $exception->errorCode);
        }
        $this->assertNull($two->refresh()->proposal_accepted_at);
        $this->assertSame(VenueRentalPreRequestStatus::ACTIVE, $second->refresh()->status);
    }

    public function test_attachments_remain_private_and_court_mismatch_and_unconfirmed_customer_are_rejected(): void
    {
        [, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        [$outsider] = $this->person();
        $pre = $this->pre($venue, $actor);
        Storage::fake('local');
        $key = (string) Str::uuid();
        $message = app(VenueRentalPreRequests::class)->send($pre, $actor, $key, 'Файл', UploadedFile::fake()->createWithContent('note.txt', 'private'));
        $this->assertSame($message->id, app(VenueRentalPreRequests::class)->send($pre, $actor, $key, 'Повтор')->id);
        $this->actingAs($customer)->get(route('account.venue-pre-requests.download', [$pre, $message]))->assertOk();
        $this->actingAs($outsider)->get(route('account.venue-pre-requests.download', [$pre, $message]))->assertForbidden();
        $this->actingAs($outsider)->get(route('account.venue-pre-requests.show', $pre))->assertForbidden();
        [, , $otherVenue] = $this->venue();
        $this->assertHttpFailure(404, fn () => app(VenueRentalPreRequests::class)->create($actor, $venue,
            $otherVenue->primaryCourt()->firstOrFail(), $pre->starts_at, 60, VenueBookingScopeEnum::WHOLE, (string) Str::uuid()));
        $customer->update(['status' => UserStatusEnum::UNCONFIRMED]);
        $actor->unsetRelation('user');
        $this->assertHttpFailure(403, fn () => $this->pre($venue, $actor));
    }

    public function test_schedule_studio_information_is_immutable_non_occupying_and_rechecks_price_and_availability(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $court = $pre->court;
        $occupancy = app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class);
        $url = route('account.venue-pre-requests.information', $pre);
        $data = ['client_id' => (string) Str::uuid(), 'outcome' => 'available', 'comment' => 'Связался с залом.'];
        $this->actingAs($owner)->postJson($url, $data)->assertConflict();
        $occupancy->write($court, [['date' => '2026-11-18', 'start' => 720, 'end' => 780]], 'available', $owner->id);
        $response = $this->postJson($url, $data)->assertCreated();
        $id = $response->json('message_id');
        $this->postJson($url, $data)->assertCreated()->assertJsonPath('message_id', $id);
        $this->postJson($url, [...$data, 'comment' => 'Другой ответ'])->assertConflict();
        $message = $pre->conversation->messages()->where('public_id', $id)->firstOrFail();
        $this->assertSame('rental_info', $message->type);
        $this->assertSame('available', $message->rental_information['outcome']);
        $this->assertSame(0, $message->rental_information['original']['amount_minor']);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'title' => 'Результат уточнения аренды']);
        $this->assertDatabaseCount('venue_booking_conversations', 1);
        $this->assertSame(2, $pre->conversation->messages()->count());
        $review = route('account.venue-pre-requests.information.review', [$pre, $message, 'original']);
        $this->get($review)->assertForbidden();
        $this->actingAs($customer)->postJson($url, [...$data, 'client_id' => (string) Str::uuid()])->assertForbidden();
        $this->get(route('account.venue-pre-requests.show', $pre))->assertOk()->assertSee('Время свободно')->assertSee('Арендовать');
        $this->getJson(route('account.notifications.threads.pre-request.messages', $pre))
            ->assertOk()->assertJsonPath('messages.1.rental_information.outcome', 'available')
            ->assertJsonPath('messages.1.rental_information.original.action_url', route('account.venue-pre-requests.information.review', [$pre, $message, 'original'], false))
            ->assertJsonMissingPath('messages.1.rental_information.request_hash');
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->get(route('account.notifications.threads.pre-request', $pre))->assertOk()->assertSee('Время свободно')->assertSee('Арендовать');

        $this->get($review)->assertOk()->assertSee('Актуальные условия аренды');
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        // Price is refreshed before offering the ordinary quote flow.
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, $this->policyData(true));
        $this->get($review)->assertOk()->assertSee('Стоимость изменилась');
        $this->assertSame(0, $message->fresh()->rental_information['original']['amount_minor']);
        $occupancy->write($court, [['date' => '2026-11-18', 'start' => 720, 'end' => 780]], 'booked', $owner->id);
        $this->get($review)->assertRedirect(route('account.venue-pre-requests.show', $pre))->assertSessionHas('error');
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_schedule_studio_information_booked_with_validated_alternatives_and_scoped_actions(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        [$outsider, $outsiderActor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $other = $this->pre($venue, $actor);
        $court = $pre->court;
        $url = route('account.venue-pre-requests.information', $pre);
        $data = ['client_id' => (string) Str::uuid(), 'outcome' => 'booked',
            'alternatives' => ['2026-11-18T14:00:00+03:00', '2026-11-18T16:00:00+03:00']];
        $this->actingAs($outsider)->postJson($url, $data)->assertForbidden();
        $this->actingAs($owner)->postJson($url, $data)->assertConflict();
        $occupancy = app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class);
        $occupancy->write($court, [['date' => '2026-11-18', 'start' => 720, 'end' => 780]], 'booked', $owner->id);
        $occupancy->write($court, [['date' => '2026-11-18', 'start' => 840, 'end' => 900]], 'available', $owner->id);
        $this->postJson($url, $data)->assertConflict(); // second alternative unconfirmed
        $occupancy->write($court, [['date' => '2026-11-18', 'start' => 960, 'end' => 1020]], 'available', $owner->id);
        $this->postJson($url, [...$data, 'alternatives' => ['2026-11-18T12:30:00+03:00']])->assertUnprocessable();
        $result = $this->postJson($url, $data)->assertCreated();
        $message = $pre->conversation->messages()->where('public_id', $result->json('message_id'))->firstOrFail();
        $this->assertCount(2, $message->rental_information['alternatives']);
        $this->assertNull($message->rental_information['original']['amount_minor']);
        $this->assertSame('2026-11-18T09:00:00+00:00', $pre->fresh()->starts_at->utc()->toIso8601String());
        $service = app(\App\Modules\VenueBooking\Application\Services\VenueRentalInformation::class);
        $customerCard = $service->card($message, $pre, $actor);
        $this->assertNull($customerCard['original']['action_url']);
        $this->assertNotNull($customerCard['alternatives'][0]['action_url']);
        $this->assertNull($service->card($message, $pre, $representative)['alternatives'][0]['action_url']);
        $this->assertNull($service->card($message, $pre, $outsiderActor));
        $this->actingAs($customer)->get($customerCard['alternatives'][0]['action_url'])->assertOk()->assertSee('Актуальные условия аренды');
        $this->get(route('account.venue-pre-requests.information.review', [$pre, $message, 'original']))->assertNotFound();
        $this->get(route('account.venue-pre-requests.information.review', [$pre, $message, '2']))->assertNotFound();
        $this->get(route('account.venue-pre-requests.information.review', [$other, $message, '0']))->assertNotFound();
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_information_alternative_can_use_another_published_court_only_with_its_permissions(): void
    {
        [$owner, $representative, $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        [$agent, $agentActor] = $this->person();
        $pre = $this->pre($venue, $actor);
        $target = $venue->courts()->create([
            'name' => 'Зал 2', 'alias' => 'hall-2', 'sort_order' => 2,
            'is_primary' => false, 'is_published' => true,
            'operational_status' => VenueOperationalStatusEnum::ACTIVE,
            'hoops_count' => 2, 'supports_halves' => true, 'allows_whole' => true, 'allows_halves' => true,
        ]);
        $this->grant($agent, $venue, [VenuePermissionEnum::VIEW_BOOKING_REQUESTS, VenuePermissionEnum::PROPOSE_EVENT_BOOKING], court: true);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)
            ->write($target, [['date' => '2026-11-18', 'start' => 720, 'end' => 780]], 'available', $owner->id);
        $url = route('account.venue-pre-requests.information', $pre);
        $data = ['client_id' => (string) Str::uuid(), 'outcome' => 'unknown',
            'alternatives' => ['2026-11-18T12:00:00+03:00'], 'alternative_court_ids' => [$target->id]];
        $this->actingAs($agent)->postJson($url, $data)->assertForbidden();
        $result = $this->actingAs($owner)->postJson($url, $data)->assertCreated();
        $message = $pre->conversation->messages()->where('public_id', $result->json('message_id'))->firstOrFail();
        $this->assertSame($target->id, $message->rental_information['alternatives'][0]['court_id']);
        $service = app(\App\Modules\VenueBooking\Application\Services\VenueRentalInformation::class);
        $card = $service->card($message, $pre, $actor);
        $this->assertSame('Задать вопрос', $card['original']['action_label']);
        $this->assertStringEndsWith('#pre-request-compose', $card['original']['action_url']);
        $this->assertSame($target->publicName(), $card['alternatives'][0]['court_name']);
        $review = $service->review($pre, $message, $actor, '0');
        $this->assertSame($target->id, $review['submitted']['venue_court_id']);
        $this->assertNotSame($target->id, $pre->fresh()->venue_court_id);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_schedule_studio_inline_inquiry_prepares_and_stages_without_creating_a_booking(): void
    {
        [, , $venue] = $this->venue();
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole'];
        $prepare = route('venues.pre-requests.prepare', ['venue' => $venue->id, ...$params]);
        $stage = route('venues.pre-requests.stage', $venue->id);
        $this->getJson($prepare)->assertOk()->assertJsonPath('mode', 'guest')
            ->assertJsonPath('public_manager', null);
        $payload = [...$params, 'viewer' => 'guest', 'next' => 'register',
            'note' => 'Вопрос из календаря', 'idempotency_key' => (string) Str::uuid()];
        $first = $this->postJson($stage, $payload)->assertOk()->json('url');
        $token = session('rental.inquiry_intent.token');
        $this->assertSame(route('venues.pre-requests.registration', [$venue->id, $token]), $first);
        $this->postJson($stage, $payload)->assertOk()->assertJsonPath('url', $first);
        $this->postJson($stage, [...$payload, 'note' => 'Другой вопрос'])->assertConflict();
        $this->assertSame('Вопрос из календаря', session('rental.inquiry_intent.payload.note'));
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);

        $unverified = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $this->actingAs($unverified)->getJson($prepare)->assertOk()->assertJsonPath('mode', 'verify');
        $this->postJson($stage, $payload)->assertConflict();
        $verify = [...$params, 'viewer' => 'verify', 'note' => 'Вопрос до подтверждения',
            'idempotency_key' => (string) Str::uuid()];
        $this->postJson($stage, $verify)->assertOk();
        $draft = session('rental.inquiry_intent');
        $this->assertSame($unverified->id, $draft['user_id']);
        $this->assertSame($verify['note'], $draft['payload']['note']);
        $this->post(route('venues.pre-requests.complete', [$venue->id, $draft['token']]))->assertForbidden();
        $this->postJson(route('venues.pre-requests.store', $venue->id),
            [...$verify, 'inline_inquiry' => true])->assertForbidden();

        [$customer] = $this->person();
        $this->actingAs($customer)->getJson(route('venues.pre-requests.resume', [$venue->id, $draft['token']]))->assertForbidden();
        $this->getJson($prepare)->assertOk()->assertJsonPath('mode', 'ready');
        $send = [...$params, 'inline_inquiry' => true, 'note' => 'Готовый вопрос',
            'idempotency_key' => (string) Str::uuid()];
        $store = route('venues.pre-requests.store', $venue->id);
        $id = $this->postJson($store, $send)->assertCreated()->json('pre_request_id');
        $this->postJson($store, $send)->assertCreated()->assertJsonPath('pre_request_id', $id);
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_full_page_inquiry_stages_unverified_customer_without_creating_booking(): void
    {
        [, , $venue] = $this->venue();
        $user = User::factory()->create(['status' => UserStatusEnum::UNCONFIRMED]);
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'note' => 'Вопрос со страницы аренды',
            'idempotency_key' => (string) Str::uuid(), 'viewer' => 'verify'];
        $this->actingAs($user)->post(route('venues.pre-requests.stage', $venue->id), $params)->assertRedirect();
        $draft = session('rental.inquiry_intent');
        $this->assertSame($user->id, $draft['user_id']);
        $this->assertSame($params['note'], $draft['payload']['note']);
        $this->get(route('venues.pre-requests.resume', [$venue->id, $draft['token']]))->assertOk();
        $this->post(route('venues.pre-requests.complete', [$venue->id, $draft['token']]))->assertForbidden();
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_venue_allowlist_covers_redirect_to_own_inquiry_without_exposing_other_customers(): void
    {
        [, , $venue] = $this->venue();
        [$customer] = $this->person();
        [$other] = $this->person();
        config()->set('features.venue_rental_rollout.mode', 'allowlist');
        config()->set('features.venue_rental_rollout.venue_ids', [$venue->id]);
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'note' => 'Вопрос из разрешённой площадки',
            'idempotency_key' => (string) Str::uuid(), 'inline_inquiry' => '1'];
        $response = $this->actingAs($customer)->postJson(route('venues.pre-requests.store', $venue->id), $params)->assertCreated();
        $url = $response->json('url');
        $this->get($url)->assertOk();
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_schedule_studio_guest_question_survives_auth_and_requires_verified_post(): void
    {
        [, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole'];
        $this->get(route('venues.pre-requests.prepare', ['venue' => $venue->id, ...$params]))
            ->assertOk()->assertSee('Ваш вопрос')->assertSee(route('venues.pre-requests.stage', $venue->id));
        $note = 'Можно ли арендовать зал в это время?';
        $this->post(route('venues.pre-requests.stage', $venue->id), [...$params, 'note' => $note])->assertRedirect(route('login'));
        $draft = session('rental.inquiry_intent');
        $this->assertSame($note, $draft['payload']['note']);
        $resume = route('venues.pre-requests.resume', [$venue->id, $draft['token']]);
        $complete = route('venues.pre-requests.complete', [$venue->id, $draft['token']]);
        $this->assertSame($resume, session('url.intended'));
        $this->assertStringNotContainsString($note, $resume);
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->get($resume)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::CONFIRMED]));
        $this->post($complete)->assertForbidden();
        $this->actingAs($customer);
        $this->get($resume)->assertOk()->assertSee($note)->assertSee('data-rental-inquiry-auto-resume');
        $this->assertSame($customer->id, session('rental.inquiry_intent.user_id'));
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->post($complete, ['note' => 'Подмена вопроса'])->assertRedirect();
        $pre = VenueRentalPreRequest::query()->sole();
        $this->assertSame($note, $pre->note);
        $this->assertSame($customer->id, $pre->requester_user_id);
        $this->assertSame($draft['token'], $pre->idempotency_key);
        $this->assertNull(session('rental.inquiry_intent'));
        $this->post($complete)->assertNotFound();
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_schedule_studio_guest_question_actual_login_and_public_contacts(): void
    {
        [, , $venue] = $this->venue();
        $manager = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::MANAGER]);
        $admin = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN]);
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $admin);
        $manager->privacySettings()->updateOrCreate(['type' => 'contacts'], ['visibility' => 'everyone']);
        $manager->contacts()->create(['type' => 'email', 'value' => 'public-manager@example.com', 'is_public' => true, 'verified_at' => now()]);
        $manager->contacts()->create(['type' => 'email', 'value' => 'secret-manager@example.com', 'is_public' => false, 'verified_at' => now()]);
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole'];
        $this->get(route('venues.pre-requests.prepare', ['venue' => $venue->id, ...$params]))
            ->assertOk()->assertSee('Закреплённый менеджер MSKBA')->assertSee('mailto:public-manager@example.com')
            ->assertDontSee('secret-manager@example.com');
        $this->getJson(route('venues.pre-requests.prepare', ['venue' => $venue->id, ...$params]))
            ->assertOk()->assertJsonPath('mode', 'guest')
            ->assertJsonPath('public_manager.contacts.0.value', 'public-manager@example.com')
            ->assertDontSee('secret-manager@example.com');
        $customer = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED,
            'username' => 'rental_guest_resume', 'password' => \Illuminate\Support\Facades\Hash::make('Password123!'), 'is_temporary_password' => false]);
        $this->post(route('venues.pre-requests.stage', $venue->id), [...$params, 'note' => 'Вопрос до входа'])->assertRedirect(route('login'));
        $token = session('rental.inquiry_intent.token');
        $resume = route('venues.pre-requests.resume', [$venue->id, $token]);
        $this->post(route('auth.login'), ['login' => $customer->username, 'password' => 'Password123!'])->assertRedirect($resume);
        $this->assertAuthenticatedAs($customer);
        $this->get($resume)->assertOk()->assertSee('Вопрос до входа')->assertSee('data-rental-inquiry-auto-resume');
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->post(route('venues.pre-requests.complete', [$venue->id, $token]))->assertRedirect();
        $this->assertDatabaseHas('venue_rental_pre_requests', ['requester_user_id' => $customer->id, 'note' => 'Вопрос до входа']);
    }

    public function test_schedule_studio_guest_question_rechecks_occupancy_after_login(): void
    {
        [$owner, , $venue] = $this->venue();
        [$customer, $actor] = $this->person();
        $court = $venue->primaryCourt()->firstOrFail();
        $params = ['venue_court_id' => $court->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'note' => 'Уточните время'];
        $this->post(route('venues.pre-requests.stage', $venue->id), $params)->assertRedirect(route('login'));
        $token = session('rental.inquiry_intent.token');
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($court,
            [['date' => '2026-11-18', 'start' => 720, 'end' => 780]], 'booked', $owner->id);
        $this->actingAs($customer)->get(route('venues.pre-requests.resume', [$venue->id, $token]))->assertOk();
        $this->post(route('venues.pre-requests.complete', [$venue->id, $token]))
            ->assertRedirect(route('venues.pre-requests.resume', [$venue->id, $token]))->assertSessionHas('error');
        $this->assertDatabaseCount('venue_rental_pre_requests', 0);
        $this->get(route('venues.pre-requests.resume', [$venue->id, $token]))->assertOk()
            ->assertDontSee('data-rental-inquiry-auto-resume');
        $this->get(route('venues.pre-requests.resume', [$venue->id, $token]))->assertOk()->assertDontSee('data-rental-inquiry-auto-resume');
        $this->assertSame($params['note'], session('rental.inquiry_intent.payload.note'));
        $this->travel(61)->minutes();
        $this->get(route('venues.pre-requests.resume', [$venue->id, $token]))->assertNotFound();
    }

    public function test_schedule_studio_contextual_registration_confirms_contact_without_full_profile_and_resumes_question(): void
    {
        [$owner, , $venue] = $this->venue();
        [$other, $otherActor] = $this->person();
        $otherPre = $this->pre($venue, $otherActor);
        $params = ['venue_court_id' => $venue->primaryCourt()->firstOrFail()->id, 'starts_at' => '2026-11-18T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'note' => 'Уточните цену и время', 'next' => 'register'];
        $this->post(route('venues.pre-requests.stage', $venue->id), $params)->assertRedirect();
        $token = session('rental.inquiry_intent.token');
        $signup = route('venues.pre-requests.registration', [$venue->id, $token]);
        $store = route('venues.pre-requests.registration.store', [$venue->id, $token]);
        $resume = route('venues.pre-requests.resume', [$venue->id, $token]);
        $complete = route('venues.pre-requests.complete', [$venue->id, $token]);
        $verify = route('venues.pre-requests.registration.verify', [$venue->id, $token]);
        $this->get($signup)->assertOk()->assertSee($params['note'])->assertSee('Как вас зовут?')
            ->assertDontSee('name="birth_date"', false)->assertDontSee('name="gender"', false);
        $data = ['first_name' => 'Дмитрий', 'email' => 'new-rental-customer@example.test',
            'password' => 'ExamplePassword123!', 'password_confirmation' => 'ExamplePassword123!',
            'privacy_consent' => '1', 'private_profile' => '1'];
        $before = User::query()->count();
        $this->from($signup)->post($store, [...$data, 'email' => $other->primaryEmail()->value])
            ->assertRedirect($signup)->assertSessionHas('error');
        $this->assertSame($before, User::query()->count());
        $this->post($store, $data)->assertRedirect($resume);
        $customer = User::query()->where('username', 'new-rental-customer')->sole();
        $this->assertAuthenticatedAs($customer);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $customer->status);
        $this->assertNull($customer->profile->last_name);
        $this->assertNull($customer->profile->birth_date);
        $this->assertNull($customer->profile->gender);
        $this->assertNotNull($customer->personal_data_distribution_setup_completed_at);
        $contact = $customer->primaryEmail();
        $this->assertFalse((bool) $contact->is_public);
        $this->assertNull($contact->verified_at);
        $this->get($resume)->assertOk()->assertSee('Код из письма')->assertDontSee('data-rental-inquiry-auto-resume');
        $this->post($complete)->assertForbidden();
        $this->get(route('account.venue-pre-requests.show', $otherPre))->assertForbidden();

        // Exercise the real confirmation handler with a deterministic delivery
        // fixture; do not make a live email request from a feature test.
        $verification = $contact->verifications()->create([
            'channel' => 'email', 'status' => 'pending',
            'code_hash' => \Illuminate\Support\Facades\Hash::make('123456'),
            'sent_to' => $contact->value, 'attempts_count' => 0, 'max_attempts' => 5,
            'expires_at' => now()->addMinutes(10),
        ]);
        $this->post($verify, ['code' => '999999'])->assertRedirect($resume)->assertSessionHas('error');
        $this->assertNull($contact->fresh()->verified_at);
        $this->assertSame(1, $verification->fresh()->attempts_count);
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->post($verify, ['code' => '123456'])->assertRedirect($resume);
        $this->assertNotNull($contact->fresh()->verified_at);
        $this->assertSame(UserStatusEnum::UNCONFIRMED, $customer->fresh()->status);
        $this->get($resume)->assertOk()->assertSee('data-rental-inquiry-auto-resume');
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->post($complete)->assertRedirect();
        $pre = VenueRentalPreRequest::query()->where('requester_user_id', $customer->id)->sole();
        $this->assertSame($params['note'], $pre->note);
        $this->get(route('account.venue-pre-requests.show', $pre))->assertOk()->assertSee($params['note']);
        $this->get(route('account.venue-pre-requests.show', $otherPre))->assertForbidden();
        $this->postJson(route('account.venue-pre-requests.offer', $pre))->assertForbidden();
        $this->post(route('account.venue-pre-requests.send', $pre), [
            'client_id' => (string) Str::uuid(), 'body' => 'Спасибо, жду ответа.',
        ])->assertRedirect();
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_rental_pre_requests', 2);
    }

    /** Test fixture represents an explicit manager observation, not an open-hours assumption. */
    private function confirmFreeForOffer(VenueRentalPreRequest $pre, Actor $representative): void
    {
        $timezone = $pre->venue->schedule()->value('timezone') ?: config('app.timezone');
        $start = $pre->starts_at->setTimezone($timezone);
        $end = $pre->ends_at->setTimezone($timezone);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($pre->court,
            [['date' => $start->toDateString(), 'start' => $start->hour * 60 + $start->minute,
                'end' => $end->isSameDay($start) ? $end->hour * 60 + $end->minute : 1440]],
            'available', $representative->user->id);
    }

    private function pre(Venue $venue, Actor $actor, ?string $key = null): VenueRentalPreRequest
    {
        return app(VenueRentalPreRequests::class)->create($actor, $venue, $venue->primaryCourt()->firstOrFail(),
            CarbonImmutable::parse('2026-11-18 12:00:00', 'Europe/Moscow'), 60, VenueBookingScopeEnum::WHOLE, $key ?? (string) Str::uuid());
    }

    private function person(): array
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        return [$user, app(CurrentActorResolver::class)->resolve($user, null)];
    }

    private function venue(): array
    {
        [$owner, $actor] = $this->person();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'operational_status' => VenueOperationalStatusEnum::ACTIVE]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $venue->primaryCourt()->firstOrFail()->update(['hoops_count' => 2, 'supports_halves' => true, 'allows_whole' => true, 'allows_halves' => true]);
        $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        $this->grant($owner, $venue, VenueMembershipAccessLevelEnum::OWNER->defaultPermissions(), owner: true);
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, $this->policyData(false));
        return [$owner, $actor, $venue];
    }

    private function policyData(bool $paid): array
    {
        return [
            'is_enabled' => true, 'allows_whole' => true, 'allows_halves' => true,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180, 'time_step_minutes' => 30,
            'minimum_lead_time_minutes' => 120, 'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => $paid ? 500 : 0, 'half_price_per_step_minor' => $paid ? 300 : 0, 'hold_duration_minutes' => 30,
            'requires_payment' => $paid, 'payment_window_minutes' => $paid ? 30 : null, 'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 1440,
        ];
    }

    private function grant(User $user, Venue $venue, array $permissions, bool $court = false, bool $owner = false): void
    {
        $contract = Contract::query()->create(['family' => ContractFamilyEnum::MEMBERSHIP,
            'status' => ContractStatusEnum::ACTIVE, 'starts_at' => now()->subMinute(), 'assigner' => UserParticipationRoleAssignerEnum::OTHER]);
        $contract->membership()->create(['scope_type' => $court ? ContractMembershipScopeTypeEnum::VENUE_COURT : ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $court ? $venue->primaryCourt()->firstOrFail()->id : $venue->id, 'user_id' => $user->id,
            'access_level' => $owner ? VenueMembershipAccessLevelEnum::OWNER : VenueMembershipAccessLevelEnum::AGENT]);
        $contract->permissions()->createMany(array_map(fn ($permission) => ['permission' => $permission->value], $permissions));
    }

    private function assertHttpFailure(int $status, callable $callback): void
    {
        try { $callback(); $this->fail('Expected denied operation.'); }
        catch (HttpExceptionInterface $exception) { $this->assertSame($status, $exception->getStatusCode()); }
        catch (\Illuminate\Database\Eloquent\ModelNotFoundException) { $this->assertSame(404, $status); }
    }
}
