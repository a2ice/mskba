<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Event\Application\UseCases\CancelEventHandler;
use App\Modules\Event\Application\UseCases\UpdateEventHandler;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\UseCases\CancelVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\CreateEventFromConfirmedVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RescheduleBookedEventHandler;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class VenueBookingEventLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.booking_events', true);
        Carbon::setTestNow('2026-08-26 10:00:00 Europe/Moscow');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_confirmed_booking_creates_one_event_and_copies_booking_projection(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $handler = app(CreateEventFromConfirmedVenueBookingHandler::class);
        $data = ['title' => 'Тренировка команды', 'type' => 'training', 'visibility' => 'private'];

        $event = $handler->handle($booking->id, $actor, $data);
        $repeat = $handler->handle($booking->id, $actor, $data);

        $this->assertSame($event->id, $repeat->id);
        $this->assertSame($booking->id, $event->booking_id);
        $this->assertSame($event->id, $booking->refresh()->event_id);
        $this->assertTrue($event->starts_at->equalTo($booking->starts_at));
        $this->assertDatabaseCount('events', 1);

        $held = $this->booking($venue, $user, $actor, VenueBookingStatusEnum::HELD, CarbonImmutable::now()->addDays(2));
        $this->expectCode('BOOKING_NOT_CONFIRMED', fn () => $handler->handle($held->id, $actor, $data));

        [$other, $otherActor] = $this->userAndActor();
        $emergencyBooking = $this->booking($venue, $other, $otherActor, startsAt: CarbonImmutable::now()->addDays(3));
        $superadmin = User::factory()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => UserSystemRoleEnum::SUPERADMIN]);
        $superadminActor = app(CurrentActorResolver::class)->resolve($superadmin, null);
        $this->expectCode('EMERGENCY_REASON_REQUIRED', fn () => $handler->handle($emergencyBooking->id, $superadminActor, $data));
        $emergencyEvent = $handler->handle($emergencyBooking->id, $superadminActor, [...$data, 'emergency_reason' => 'Восстановление после сбоя.']);
        $this->assertSame('Восстановление после сбоя.', $emergencyEvent->booking_snapshot['emergency_reason']);
    }

    public function test_requester_can_open_event_creation_page_with_booking_context_and_submit_to_existing_handler(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);

        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace(
            'theme', resource_path('themes/mskba_app/views'),
        );

        $this->actingAs($user)->get(route('account.venue-bookings.event.create', $booking))
            ->assertOk()
            ->assertSee('Создать мероприятие')
            ->assertSee($venue->name)
            ->assertSee($booking->public_id)
            ->assertSee(route('account.venue-bookings.event.store', $booking), false);

        $this->actingAs($user)->post(route('account.venue-bookings.event.store', $booking), [
            'title' => 'Игра по подтверждённой брони',
            'type' => 'training',
            'visibility' => 'public',
            'max_participants' => 12,
        ])->assertRedirect();

        $event = \App\Modules\Event\Domain\Models\Event::query()->where('booking_id', $booking->id)->sole();
        $this->assertSame($booking->venue_id, $event->venue_id);
        if ($booking->venue_court_id !== null) {
            $this->assertSame($booking->venue_court_id, $event->venue_court_id);
        } else {
            // A whole-venue rental does not carry a court ID; the existing
            // event model may resolve the venue's default court.
            $this->assertSame($booking->venue_id, $event->court?->venue_id);
        }
        $this->assertTrue($booking->starts_at->equalTo($event->starts_at));
        $this->assertTrue($booking->ends_at->equalTo($event->ends_at));
    }

    public function test_superadmin_as_booking_requester_can_create_event_without_emergency_reason(): void
    {
        $owner = User::factory()->create([
            'status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
        ]);
        $actor = app(CurrentActorResolver::class)->resolve($owner, null);
        $booking = $this->booking($this->venue(), $owner, $actor);
        $event = app(CreateEventFromConfirmedVenueBookingHandler::class)->handle(
            $booking->id, $actor,
            ['title' => 'Личная бронь', 'type' => 'training', 'visibility' => 'public'],
        );
        $this->assertSame($booking->id, $event->booking_id);
        $this->assertNull($event->booking_snapshot['emergency_reason']);
    }

    public function test_booking_event_creation_page_rejects_guest_other_user_unconfirmed_and_started_booking(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $url = route('account.venue-bookings.event.create', $booking);

        $this->get($url)->assertRedirect();
        [$another] = $this->userAndActor();
        $this->actingAs($another)->get($url)->assertForbidden();

        $this->actingAs($user)->get($url)->assertOk();
        $booking->forceFill(['starts_at' => CarbonImmutable::now()->subMinutes(30)])->save();
        $this->actingAs($user)->get($url)->assertStatus(409);

        $held = $this->booking($venue, $user, $actor, VenueBookingStatusEnum::HELD);
        $this->actingAs($user)->get(route('account.venue-bookings.event.create', $held))
            ->assertStatus(409);
    }

    public function test_reschedule_updates_booking_and_event_atomically_and_rechecks_conflict(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $venue->forceFill(['is_published' => true, 'requires_payment' => false, 'requires_booking' => true,
            'requires_booking_approval' => false, 'occupancy_requires_confirmation' => false])->save();
        $court = $venue->primaryCourt()->firstOrFail();
        $court->forceFill(['is_published' => true, 'rental_enabled' => true, 'requires_payment' => false,
            'requires_booking_approval' => false, 'requires_booking' => true])->save();
        $policy = \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true, 'active_marker' => true,
            'allows_whole' => true, 'allows_halves' => false, 'time_step_minutes' => 30,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'minimum_lead_time_minutes' => 0, 'maximum_advance_days' => 90,
            'currency' => 'RUB', 'whole_price_per_step_minor' => 0, 'requires_payment' => false,
            'external_hold_required' => false, 'hold_duration_minutes' => 30, 'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 60, 'published_by_user_id' => $user->id, 'published_at' => now(),
        ]);
        $oldStart = CarbonImmutable::parse('2026-08-27 10:00', 'Europe/Moscow');
        $newStart = $oldStart->addHours(3);
        $busyStart = $oldStart->addDay();
        $facts = app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class);
        $facts->write($court, [
            ['date' => $oldStart->toDateString(), 'start' => 600, 'end' => 660],
            ['date' => $busyStart->toDateString(), 'start' => 600, 'end' => 660],
        ], 'available', $user->id);
        $quoteDto = app(\App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler::class)
            ->handle($venue->fresh(), $oldStart, 60, VenueBookingScopeEnum::WHOLE, $user, $court);
        $quote = \App\Modules\VenueBooking\Domain\Models\VenueBookingQuote::query()->where('public_id', $quoteDto->publicId)->sole();
        $booking = $this->booking($venue, $user, $actor, startsAt: $oldStart);
        $booking->forceFill(['venue_court_id' => $court->id, 'policy_version_id' => $policy->id,
            'quote_id' => $quote->id, 'quote_snapshot' => $quote->snapshot])->save();
        $event = app(CreateEventFromConfirmedVenueBookingHandler::class)->handle($booking->id, $actor,
            ['title' => 'Игра', 'type' => 'game_training', 'visibility' => 'public']);
        $booking->refresh();

        try {
            app(UpdateEventHandler::class)->handle($event->routeIdentifier(), $actor, [
                'venue_id' => $venue->id, 'title' => $event->title, 'type' => $event->type->value,
                'visibility' => $event->visibility->value, 'starts_at' => $newStart->toIso8601String(),
                'duration_minutes' => 60, 'booking_scope' => 'whole',
            ]);
            $this->fail('Linked event interval must not be changed directly.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('через перенос брони', $exception->getMessage());
        }

        $handler = app(RescheduleBookedEventHandler::class);
        $guard = app(\App\Modules\VenueBooking\Application\Services\CalendarRentalReschedule::class);
        $this->assertTrue($guard->allows($booking, $event, $actor));
        $move = fn (CarbonImmutable $start, int $duration = 60, ?int $version = 1) => $handler->handle(
            $booking->id, $event->id, $actor, $venue->id, $start, $duration, VenueBookingScopeEnum::WHOLE,
            venueCourtId: $court->id, expectedVersion: $version,
        );

        $this->expectCode('BOOKING_VERSION_CONFLICT', fn () => $move($newStart, version: null));
        $this->expectCode('BOOKING_VERSION_CONFLICT', fn () => $move($newStart, version: 2));
        $this->expectCode('RESCHEDULE_REQUIRES_AGREEMENT', fn () => $move($newStart, 90));
        $this->expectCode('RESCHEDULE_TARGET_UNAVAILABLE', fn () => $move($newStart));
        $this->assertTrue($booking->refresh()->starts_at->equalTo($oldStart));
        $this->assertTrue($event->refresh()->starts_at->equalTo($oldStart));

        $facts->write($court, [['date' => $newStart->toDateString(), 'start' => 780, 'end' => 840]], 'available', $user->id);
        $url = route('account.venue-bookings.event.reschedule', [$booking, $event]);
        $params = ['venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'starts_at' => $newStart->toIso8601String(), 'duration_minutes' => 60,
            'scope' => 'whole', 'version' => 1];
        $this->actingAs($user)->postJson($url, $params)->assertUnprocessable();
        $this->postJson($url, [...$params, 'confirmed' => true, 'version' => 2])->assertConflict();
        $this->postJson($url, [...$params, 'confirmed' => true])->assertOk();
        $this->assertTrue($booking->refresh()->starts_at->equalTo($newStart));
        $this->assertTrue($event->refresh()->starts_at->equalTo($newStart));
        $this->assertSame(2, $booking->optimistic_version);
        $this->assertTrue(CarbonImmutable::parse($event->booking_snapshot['starts_at'])->equalTo($newStart));
        $this->assertSame($quote->snapshot, $booking->quote_snapshot);
        $this->assertDatabaseCount('venue_booking_quotes', 1);
        $this->postJson($url, [...$params, 'confirmed' => true])->assertConflict();

        $other = $this->booking($venue, $user, $actor, startsAt: $busyStart);
        $other->forceFill(['venue_court_id' => $court->id])->save();
        $this->expectCode('RESCHEDULE_TARGET_UNAVAILABLE', fn () => $move($busyStart, version: 2));

        $booking->forceFill(['quote_snapshot' => array_replace($quote->snapshot,
            ['pricing' => [...$quote->snapshot['pricing'], 'amount_minor' => 100000]])])->save();
        $this->assertFalse($guard->allows($booking->fresh(), $event->fresh(), $actor));
        $this->expectCode('RESCHEDULE_REQUIRES_AGREEMENT', fn () => $move($oldStart, version: 2));
        $this->assertTrue($booking->refresh()->starts_at->equalTo($newStart));
        $this->assertTrue($event->refresh()->starts_at->equalTo($newStart));
        $this->assertSame(2, $booking->optimistic_version);
    }


    public function test_cancelling_confirmed_booking_cancels_linked_event(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = app(CreateEventFromConfirmedVenueBookingHandler::class)->handle($booking->id, $actor, ['title' => 'Тренировка', 'type' => 'training', 'visibility' => 'public']);

        try {
            app(CancelEventHandler::class)->handle($event->routeIdentifier(), $actor, 'Обход через Event.');
            $this->fail('Linked event must be cancelled through booking.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('через отмену брони', $exception->getMessage());
        }

        app(CancelVenueBookingHandler::class)->handle($booking->id, $actor, 'Планы изменились.');

        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $booking->refresh()->status);
        $this->assertSame(EventStatusEnum::CANCELLED, $event->refresh()->status);
        $this->assertSame('Планы изменились.', $event->cancellation_reason);
    }

    public function test_preparation_links_requested_and_held_rentals_from_both_pages_without_status_change(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $this->actingAs($user);
        foreach ([VenueBookingStatusEnum::REQUESTED, VenueBookingStatusEnum::HELD] as $i => $status) {
            $booking = $this->booking($venue, $user, $actor, $status, CarbonImmutable::now()->addDays($i + 1));
            $draft = $this->preparation($actor, 'Draft '.$i);
            $url = $i === 0
                ? route('events.booking.attach', $draft->routeIdentifier())
                : route('account.venue-bookings.event.attach', $booking);
            $key = $i === 0 ? 'booking_id' : 'event_id';
            $value = $i === 0 ? $booking->id : $draft->id;
            $this->postJson($url, [$key => $value])->assertUnprocessable()->assertJsonValidationErrors('link');
            $this->postJson($url, [$key => $value, 'adopt_schedule' => true])->assertOk();
            $this->postJson($url, [$key => $value, 'adopt_schedule' => true])->assertOk();
            $this->assertSame($status, $booking->fresh()->status);
            $this->assertSame($booking->id, $draft->fresh()->booking_id);
            $this->assertSame($draft->id, $booking->fresh()->event_id);
            $this->assertTrue($draft->fresh()->isPreparationDraft());
            $this->assertTrue($draft->fresh()->starts_at->equalTo($booking->starts_at));
            $this->assertSame(0, $draft->games()->count());
        }
    }

    public function test_linked_preparation_survives_confirmed_rental_cancellation_and_can_be_relinked(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $draft = $this->preparation($actor, 'Independent draft');
        $this->actingAs($user)->postJson(route('events.booking.attach', $draft->routeIdentifier()),
            ['booking_id' => $booking->id, 'adopt_schedule' => true])->assertOk();

        app(CancelVenueBookingHandler::class)->handle($booking->id, $actor, 'Планы изменились.');
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->event_id);
        $this->assertTrue($draft->fresh()->isPreparationDraft());
        $this->assertNull($draft->fresh()->booking_id);

        $replacement = $this->booking($venue, $user, $actor, VenueBookingStatusEnum::REQUESTED, CarbonImmutable::now()->addDays(2));
        $this->postJson(route('events.booking.attach', $draft->routeIdentifier()),
            ['booking_id' => $replacement->id, 'adopt_schedule' => true])->assertOk();
        $this->assertSame($replacement->id, $draft->fresh()->booking_id);
        $this->assertDatabaseCount('event_venue_interests', 0);
    }

    public function test_existing_link_requires_ownership_future_active_records_and_does_not_replace_links(): void
    {
        [$user, $actor] = $this->userAndActor();
        [$other, $otherActor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $draft = $this->preparation($actor, 'Owner draft');
        $otherDraft = $this->preparation($otherActor, 'Other draft');
        $this->actingAs($other)->postJson(route('account.venue-bookings.event.attach', $booking),
            ['event_id' => $otherDraft->id, 'adopt_schedule' => true])->assertNotFound();
        $this->actingAs($user)->postJson(route('account.venue-bookings.event.attach', $booking),
            ['event_id' => $otherDraft->id, 'adopt_schedule' => true])->assertNotFound();
        $this->postJson(route('events.booking.attach', $draft->routeIdentifier()),
            ['booking_id' => $booking->id, 'adopt_schedule' => true])->assertOk();
        $second = $this->preparation($actor, 'Second draft');
        $this->postJson(route('account.venue-bookings.event.attach', $booking),
            ['event_id' => $second->id, 'adopt_schedule' => true])->assertUnprocessable();
        $cancelled = $this->booking($venue, $user, $actor, VenueBookingStatusEnum::CANCELLED, CarbonImmutable::now()->addDays(3));
        $this->postJson(route('events.booking.attach', $second->routeIdentifier()),
            ['booking_id' => $cancelled->id, 'adopt_schedule' => true])->assertNotFound();
        $this->assertNull($second->fresh()->booking_id);
    }

    public function test_independently_linked_published_event_can_be_cancelled_without_touching_rental(): void
    {
        [$user, $actor] = $this->userAndActor();
        [$other] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = $this->preparation($actor, 'Independent published event');
        $event->forceFill([
            'status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
        ])->save();
        $this->actingAs($user)->postJson(route('events.booking.attach', $event->routeIdentifier()),
            ['booking_id' => $booking->id])->assertOk();
        $cancelUrl = route('events.cancel', $event->routeIdentifier());
        $version = $booking->fresh()->optimistic_version;
        $transitions = $booking->transitions()->count();

        $this->post($cancelUrl, ['reason' => 'Нет'])->assertSessionHasErrors('reason');
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);

        $this->actingAs($other)->post($cancelUrl, ['reason' => 'Нет права на отмену.']);
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);

        $this->actingAs($user)->post($cancelUrl, ['reason' => 'Не удалось собрать участников.'])
            ->assertSessionHas('status', 'Мероприятие отменено. Связанная аренда не изменена.');
        $this->assertSame(EventStatusEnum::CANCELLED, $event->fresh()->status);
        $this->assertSame('Не удалось собрать участников.', $event->fresh()->cancellation_reason);
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->assertSame($event->id, $booking->fresh()->event_id);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
        $this->assertSame($version, $booking->fresh()->optimistic_version);
        $this->assertSame($transitions, $booking->transitions()->count());
        $this->assertTrue($booking->fresh()->status->occupiesVenue());
    }

    public function test_independent_event_cancellation_reason_depends_on_other_active_participants(): void
    {
        [$user, $actor] = $this->userAndActor();
        [$participant] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = $this->preparation($actor, 'Independent event');
        $event->forceFill([
            'status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
        ])->save();
        $this->actingAs($user)->postJson(route('events.booking.attach', $event->routeIdentifier()),
            ['booking_id' => $booking->id])->assertOk();
        $row = $event->participants()->create([
            'user_id' => $participant->id, 'role' => 'participant', 'status' => 'tentative',
            'confirmation_version' => $event->participation_confirmation_version,
        ]);
        $url = route('events.cancel', $event->routeIdentifier());
        $this->post($url)->assertSessionHas('error');
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);

        $row->update(['status' => 'confirmed']);
        $this->post($url)->assertSessionHas('error');
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);

        $row->update(['status' => 'left']);
        $this->post($url)->assertSessionHas('status');
        $this->assertSame(EventStatusEnum::CANCELLED, $event->fresh()->status);
        $this->assertNull($event->fresh()->cancellation_reason);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
    }

    public function test_atomic_linked_withdrawal_cancels_both_only_when_current_rental_can_be_withdrawn(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $this->actingAs($user);
        $handler = app(CancelEventHandler::class);

        foreach ([VenueBookingStatusEnum::CONFIRMED, VenueBookingStatusEnum::REQUESTED] as $i => $status) {
            $booking = $this->booking($venue, $user, $actor, $status, CarbonImmutable::now()->addDays($i + 1));
            $event = $this->preparation($actor, 'Atomic cancellation '.$i);
            $event->forceFill([
                'status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
                'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
            ])->save();
            $this->postJson(route('events.booking.attach', $event->routeIdentifier()),
                ['booking_id' => $booking->id])->assertOk();
            $version = $booking->fresh()->optimistic_version;
            $withdraw = ['booking_id' => $booking->id, 'version' => $version, 'reason' => 'Не требуется арендовать зал.'];
            $transitions = $booking->transitions()->count();

            $this->expectCode('BOOKING_VERSION_CONFLICT', fn () => $handler->handle(
                $event->routeIdentifier(), $actor, null, rentalWithdrawal: [...$withdraw, 'version' => $version + 1],
            ));
            $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);
            $this->assertSame($status, $booking->fresh()->status);
            $this->assertSame($transitions, $booking->transitions()->count());

            if ($status === VenueBookingStatusEnum::CONFIRMED) {
                $this->expectCode('CANCELLATION_AGREEMENT_REQUIRED', fn () => $handler->handle(
                    $event->routeIdentifier(), $actor, null, rentalWithdrawal: $withdraw,
                ));
                $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);
                $this->assertSame($booking->id, $event->fresh()->booking_id);
                $this->assertSame($status, $booking->fresh()->status);
                $this->assertSame($transitions, $booking->transitions()->count());
                continue;
            }

            $booking->forceFill(['payment_state' => VenueBookingPaymentState::CLAIMED])->save();
            $this->expectCode('CANCELLATION_AGREEMENT_REQUIRED', fn () => $handler->handle(
                $event->routeIdentifier(), $actor, null, rentalWithdrawal: $withdraw,
            ));
            $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);
            $this->assertSame($status, $booking->fresh()->status);
            $booking->forceFill(['payment_state' => VenueBookingPaymentState::NOT_REQUIRED])->save();

            $handler->handle($event->routeIdentifier(), $actor, null, rentalWithdrawal: $withdraw);
            $this->assertSame(EventStatusEnum::CANCELLED, $event->fresh()->status);
            $this->assertNull($event->fresh()->cancellation_reason);
            $this->assertSame(VenueBookingStatusEnum::CANCELLED, $booking->fresh()->status);
            $this->assertSame($version + 1, $booking->fresh()->optimistic_version);
            $this->assertSame($transitions + 1, $booking->transitions()->count());
            $this->assertSame($withdraw['reason'], $booking->fresh()->latestTransition->reason);
        }
    }

    public function test_published_event_links_matching_booking_without_automatic_reschedule(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = $this->preparation($actor, 'Published event');
        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'starts_at' => $booking->starts_at->addHour(), 'ends_at' => $booking->ends_at->addHour()])->save();
        $url = route('events.booking.attach', $event->routeIdentifier());
        $this->actingAs($user)->postJson($url, ['booking_id' => $booking->id, 'adopt_schedule' => true])->assertUnprocessable();
        $this->assertTrue($event->fresh()->starts_at->equalTo($booking->starts_at->addHour()));
        $event->forceFill(['starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at])->save();
        $this->postJson($url, ['booking_id' => $booking->id])->assertOk();
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);
        app(CancelVenueBookingHandler::class)->handle($booking->id, $actor, 'Отмена аренды.');
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->fresh()->status);
        $this->assertNull($event->fresh()->booking_id);
    }

    private function preparation(Actor $actor, string $title): \App\Modules\Event\Domain\Models\Event
    {
        return app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => $title, 'type' => 'game', 'visibility' => 'public',
            'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
    }

    private function booking(Venue $venue, User $user, Actor $actor, VenueBookingStatusEnum $status = VenueBookingStatusEnum::CONFIRMED, ?CarbonImmutable $startsAt = null): VenueBooking
    {
        $startsAt ??= CarbonImmutable::now()->addDay();

        return VenueBooking::query()->create([
            'public_id' => (string) Str::uuid(), 'flow' => 'rental', 'venue_id' => $venue->id,
            'created_by_actor_id' => $actor->id, 'requester_user_id' => $user->id,
            'quote_snapshot' => ['policy' => ['cancellation_before_minutes' => 60, 'version' => 1], 'pricing' => ['amount_minor' => 0, 'currency' => 'RUB']],
            'status' => $status, 'scope' => VenueBookingScopeEnum::WHOLE,
            'payment_state' => VenueBookingPaymentState::NOT_REQUIRED, 'optimistic_version' => 1,
            'starts_at' => $startsAt, 'ends_at' => $startsAt->addHour(),
            'confirmed_at' => $status === VenueBookingStatusEnum::CONFIRMED ? now() : null,
            'hold_expires_at' => null, 'effective_protection_until' => null,
        ]);
    }

    private function venue(): Venue
    {
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'operational_status' => VenueOperationalStatusEnum::ACTIVE]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $venue->schedule()->create(['timezone' => 'Europe/Moscow']);

        return $venue;
    }

    /** @return array{User, Actor} */
    private function userAndActor(): array
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);

        return [$user, app(CurrentActorResolver::class)->resolve($user, null)];
    }

    private function expectCode(string $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected {$code}.");
        } catch (VenueBookingTransitionException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }
}
