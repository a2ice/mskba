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

    public function test_direct_rescheduling_is_rejected_without_changing_original_booking_or_event(): void
    {
        [$user, $actor] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = app(CreateEventFromConfirmedVenueBookingHandler::class)->handle($booking->id, $actor,
            ['title' => 'Игра', 'type' => 'game_training', 'visibility' => 'public']);
        $booking->refresh();
        $oldStart = $booking->starts_at;
        $oldEnd = $booking->ends_at;
        $version = $booking->optimistic_version;
        $newStart = $oldStart->addHours(3);

        // A different offset representing the original minute is not a move.
        // Inputs use minute granularity, including the datetime-local form.
        app(UpdateEventHandler::class)->handle($event->routeIdentifier(), $actor, [
            'venue_id' => $venue->id, 'title' => $event->title, 'type' => $event->type->value,
            'visibility' => $event->visibility->value, 'starts_at' => $oldStart->utc()->startOfMinute()->toIso8601String(),
            'duration_minutes' => 60, 'booking_scope' => 'whole',
        ]);
        $this->assertTrue($event->fresh()->starts_at->equalTo($oldStart));
        $this->assertTrue($booking->fresh()->starts_at->equalTo($oldStart));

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

        $url = route('account.venue-bookings.event.reschedule', [$booking, $event]);
        $params = ['venue_id' => $venue->id, 'starts_at' => $newStart->toIso8601String(),
            'duration_minutes' => 60, 'scope' => 'whole', 'version' => $version, 'confirmed' => true];
        $this->actingAs($user)->postJson($url, $params)->assertConflict()->assertJsonPath('code', 'RENTAL_TRANSFER_REQUIRED');
        $this->expectCode('RENTAL_TRANSFER_REQUIRED', fn () => app(RescheduleBookedEventHandler::class)->handle(
            $booking->id, $event->id, $actor, $venue->id, $newStart, 60, VenueBookingScopeEnum::WHOLE,
        ));
        $booking->forceFill(['quote_snapshot' => array_replace($booking->quote_snapshot,
            ['pricing' => ['amount_minor' => 100000, 'currency' => 'RUB']]),
            'payment_state' => VenueBookingPaymentState::CONFIRMED])->save();
        $snapshot = $booking->quote_snapshot;
        $this->postJson($url, $params)->assertConflict()->assertJsonPath('code', 'RENTAL_TRANSFER_REQUIRED');
        [$outsider] = $this->userAndActor();
        $this->actingAs($outsider)->postJson($url, $params)->assertForbidden();
        $this->assertTrue($booking->refresh()->starts_at->equalTo($oldStart));
        $this->assertTrue($booking->ends_at->equalTo($oldEnd));
        $this->assertTrue($event->refresh()->starts_at->equalTo($oldStart));
        $this->assertTrue($event->ends_at->equalTo($oldEnd));
        $this->assertSame($version, $booking->optimistic_version);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->status);
        $this->assertSame($snapshot, $booking->quote_snapshot);
        $this->assertSame(VenueBookingPaymentState::CONFIRMED, $booking->payment_state);
        $this->assertDatabaseCount('venue_bookings', 1);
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

    public function test_detaching_ordinary_rental_preserves_booking_and_event_schedule(): void
    {
        [$user, $actor] = $this->userAndActor();
        [$outsider] = $this->userAndActor();
        $venue = $this->venue();
        $booking = $this->booking($venue, $user, $actor);
        $event = $this->preparation($actor, 'Detach independent rental');
        $event->forceFill([
            'status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'starts_at' => $booking->starts_at, 'ends_at' => $booking->ends_at,
        ])->save();
        $this->actingAs($user)->postJson(route('events.booking.attach', $event->routeIdentifier()),
            ['booking_id' => $booking->id])->assertOk();
        $booking->refresh();
        $version = $booking->optimistic_version;
        $snapshot = $booking->quote_snapshot;
        $payment = $booking->payment_state;
        $start = $booking->starts_at;
        $end = $booking->ends_at;
        $transitions = $booking->transitions()->count();
        $url = route('events.booking.detach', $event->routeIdentifier());
        $params = ['booking_id' => $booking->id, 'booking_version' => $version, 'detach_confirmed' => true];

        $this->actingAs($outsider)->postJson($url, $params)->assertNotFound();
        $this->actingAs($user)->postJson($url, [...$params, 'detach_confirmed' => false])->assertUnprocessable();
        $this->postJson($url, [...$params, 'booking_version' => $version + 1])->assertConflict();
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->postJson($url, $params)->assertOk()->assertJsonPath('booking_id', null);
        $this->postJson($url, $params)->assertConflict();
        $event->refresh();
        $booking->refresh();
        $this->assertNull($event->booking_id);
        $this->assertNull($event->booking_snapshot);
        $this->assertTrue($event->booking_deferred);
        $this->assertNull($booking->event_id);
        $this->assertSame(EventStatusEnum::PUBLISHED, $event->status);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->status);
        $this->assertSame($payment, $booking->payment_state);
        $this->assertSame($snapshot, $booking->quote_snapshot);
        $this->assertSame($transitions, $booking->transitions()->count());
        $this->assertTrue($booking->status->occupiesVenue());
        $this->assertTrue($booking->starts_at->equalTo($start));
        $this->assertTrue($booking->ends_at->equalTo($end));
        $this->assertTrue($event->starts_at->equalTo($start));
        $this->assertTrue($event->ends_at->equalTo($end));
        $this->assertSame($version + 1, $booking->optimistic_version);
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

    public function test_external_renter_can_link_own_exact_event_without_creating_commercial_request(): void
    {
        [$user, $actor] = $this->userAndActor();
        [$other, $otherActor] = $this->userAndActor();
        $venue = $this->venue();
        $court = $venue->primaryCourt()->firstOrFail();
        $start = CarbonImmutable::now()->addDay();
        $booking = VenueBooking::query()->create([
            'flow' => 'external', 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $otherActor->id, 'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE, 'starts_at' => $start, 'ends_at' => $start->addHour(),
            'payment_state' => VenueBookingPaymentState::NOT_REQUIRED, 'optimistic_version' => 1,
        ]);
        \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->create([
            'venue_booking_id' => $booking->id, 'record_key' => (string) Str::uuid(),
            'creation_hash' => str_repeat('a', 64), 'renter_kind' => 'user', 'renter_user_id' => $user->id,
            'internal_note' => 'Private operator note', 'agreed_amount_minor' => 700000, 'currency' => 'RUB',
        ]);
        $event = $this->preparation($actor, 'External rental event');
        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'venue_id' => $venue->id,
            'venue_court_id' => $court->id, 'starts_at' => $start->addHour(), 'ends_at' => $start->addHours(2),
            'planned_booking_scope' => VenueBookingScopeEnum::WHOLE])->save();
        $url = route('events.booking.attach', $event->routeIdentifier());
        $this->actingAs($user)->postJson($url, ['booking_id' => $booking->id, 'adopt_schedule' => true])->assertNotFound();
        $event->forceFill(['starts_at' => $start, 'ends_at' => $start->addHour()])->save();
        $this->actingAs($other)->postJson($url, ['booking_id' => $booking->id])->assertNotFound();
        $this->actingAs($user)->postJson($url, ['booking_id' => $booking->id])->assertOk();
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->assertSame($event->id, $booking->fresh()->event_id);
        $this->assertSame(2, $booking->fresh()->optimistic_version);
        $this->assertTrue($event->fresh()->booking_snapshot['external_record']);
        $this->assertNull($event->fresh()->booking_snapshot['pricing']);
        $this->assertNull($booking->fresh()->public_id);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->postJson($url, ['booking_id' => $booking->id])->assertOk();
        $this->assertSame(2, $booking->fresh()->optimistic_version);
        app(CancelEventHandler::class)->handle($event->routeIdentifier(), $actor, 'Мероприятие отменено организатором.');
        $this->assertSame(EventStatusEnum::CANCELLED, $event->fresh()->status);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
        $detachUrl = route('events.booking.detach-external', $event->routeIdentifier());
        $detach = ['booking_id' => $booking->id, 'booking_version' => 2];
        $this->postJson($detachUrl, $detach)->assertUnprocessable();
        $this->actingAs($other)->postJson($detachUrl, [...$detach, 'detach_confirmed' => true])->assertNotFound();
        $this->actingAs($user)->postJson($detachUrl, [...$detach, 'booking_version' => 1, 'detach_confirmed' => true])->assertConflict();
        $this->postJson($detachUrl, [...$detach, 'detach_confirmed' => true])->assertOk()->assertJsonPath('booking_id', null);
        $this->assertNull($event->fresh()->booking_id);
        $this->assertNull($booking->fresh()->event_id);
        $this->assertSame(3, $booking->fresh()->optimistic_version);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
        $this->assertSame(EventStatusEnum::CANCELLED, $event->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'external_rental_event_detached', 'auditable_id' => $booking->id]);
    }

    public function test_external_link_invitation_requires_both_sides_and_preserves_private_rental(): void
    {
        config(['themes.active' => 'mskba_app']);
        $this->app->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::getFinder()->replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        [$organizer, $actor] = $this->userAndActor();
        [$representative, $repActor] = $this->userAndActor();
        [$stranger, $strangerActor] = $this->userAndActor();
        $venue = $this->venue();
        $court = $venue->primaryCourt()->firstOrFail();
        $contract = \App\Modules\Contract\Domain\Models\Contract::query()->create([
            'family' => 'membership', 'name' => 'External rental representative',
            'status' => 'active', 'assigner' => 'other', 'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create(['scope_type' => 'venue_court', 'scope_id' => $court->id,
            'user_id' => $representative->id, 'access_level' => 'agent']);
        $contract->permissions()->createMany(array_map(fn ($permission) => ['permission' => $permission],
            ['edit.schedule', 'rental.bookings.view', 'rental.bookings.confirm']));
        $start = CarbonImmutable::now()->addDay();
        $booking = VenueBooking::query()->create([
            'flow' => 'external', 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $repActor->id, 'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE, 'starts_at' => $start, 'ends_at' => $start->addHour(),
            'payment_state' => VenueBookingPaymentState::NOT_REQUIRED, 'optimistic_version' => 1,
        ]);
        $record = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->create([
            'venue_booking_id' => $booking->id, 'record_key' => (string) Str::uuid(),
            'creation_hash' => str_repeat('b', 64), 'renter_kind' => 'unknown',
            'internal_note' => 'Secret note', 'agreed_amount_minor' => 700000, 'currency' => 'RUB',
        ]);
        $event = $this->preparation($actor, 'External consent event');
        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'visibility' => 'public', 'venue_id' => $venue->id,
            'venue_court_id' => $court->id, 'starts_at' => $start, 'ends_at' => $start->addHour(),
            'planned_booking_scope' => VenueBookingScopeEnum::WHOLE])->save();
        $service = app(\App\Modules\VenueBooking\Application\Services\ExternalRentalEventLinkInvitations::class);
        $candidateUrl = route('account.venues.schedule-studio.external-rentals.link',
            ['venue' => $venue->id, 'record' => $record->record_key, 'court_id' => $court->id, 'version' => 1]);
        $proposeUrl = route('account.venues.schedule-studio.external-rentals.propose-link',
            ['venue' => $venue->id, 'record' => $record->record_key]);
        $this->actingAs($stranger)->get($candidateUrl)->assertForbidden();
        $this->actingAs($representative)->get($candidateUrl)->assertOk()->assertSee('External consent event')->assertDontSee('Secret note');
        $payload = ['court_id' => $court->id, 'version' => 1, 'event_id' => $event->id];
        $event->forceFill(['visibility' => 'private'])->save();
        $this->get($candidateUrl)->assertOk()->assertDontSee('External consent event');
        $this->postJson($proposeUrl, $payload)->assertNotFound();
        $event->forceFill(['visibility' => 'public'])->save();
        $record->forceFill(['renter_kind' => 'user', 'renter_user_id' => $stranger->id])->save();
        $this->postJson($proposeUrl, $payload)->assertConflict();
        $record->forceFill(['renter_kind' => 'unknown', 'renter_user_id' => null])->save();
        $id = $this->postJson($proposeUrl, $payload)->assertCreated()->json('invitation_id');
        $invitation = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->where('public_id', $id)->firstOrFail();
        $this->assertSame($invitation->id, $service->fromRepresentative($representative, $venue->id, $court->id, $record->record_key, 1, $event->id)->id);
        $this->assertNull($booking->fresh()->event_id);
        $this->assertNull($event->fresh()->booking_id);
        $this->assertSame(1, $booking->fresh()->optimistic_version);
        $this->assertTrue($invitation->isExternalRentalEventLink());
        $this->assertSame('external_rental_event_link', $invitation->descriptor()->context->purpose->value);
        $url = route('account.invitations.show', $invitation->public_id);
        $respond = route('account.invitations.respond', $invitation->public_id);
        $this->actingAs($stranger)->get($url)->assertNotFound();
        $this->post($respond, ['decision' => 'accept'])->assertNotFound();
        $this->actingAs($representative)->post($respond, ['decision' => 'accept'])->assertForbidden();
        $this->actingAs($organizer)->get($url)->assertOk()->assertSee('Привязка аренды к мероприятию')->assertDontSee('Secret note');
        $this->post($respond, ['decision' => 'decline'])->assertRedirect();
        $this->assertSame('declined', $invitation->fresh()->status);
        $this->assertNull($booking->fresh()->event_id);
        // Organizer initiates the reverse direction without choosing or reading private rentals.
        $this->actingAs($organizer)->get(route('events.booking.link', $event->routeIdentifier()))
            ->assertOk()->assertSee('Запросить подтверждение у площадки')->assertDontSee('Secret note');
        $reverseId = $this->postJson(route('events.booking.request-external-link', $event->routeIdentifier()))
            ->assertCreated()->json('invitation_id');
        $reverse = \App\Modules\Invitation\Domain\Models\AccountInvitation::query()->where('public_id', $reverseId)->firstOrFail();
        $this->assertEmpty($service->context($reverse, $organizer)['candidates']);
        $this->assertCount(1, $service->context($reverse, $representative)['candidates']);
        $this->actingAs($representative)->get(route('account.invitations.show', $reverse->public_id))
            ->assertOk()->assertSee('Подтверждённая внешняя аренда')->assertDontSee('Secret note');
        $reverseUrl = route('account.invitations.respond', $reverse->public_id);
        $this->post($reverseUrl, ['decision' => 'accept', 'rental_choice' => $record->record_key.':2'])->assertConflict();
        $contract->permissions()->where('permission', 'rental.bookings.confirm')->delete();
        $this->post($reverseUrl, ['decision' => 'accept', 'rental_choice' => $record->record_key.':1'])->assertForbidden();
        $contract->permissions()->create(['permission' => 'rental.bookings.confirm']);
        $event->forceFill(['ends_at' => $start->addMinutes(90)])->save();
        $this->post($reverseUrl, ['decision' => 'accept', 'rental_choice' => $record->record_key.':1'])->assertConflict();
        $event->forceFill(['ends_at' => $start->addHour()])->save();
        $this->assertNull($event->fresh()->booking_id);
        $this->post($reverseUrl, ['decision' => 'accept', 'rental_choice' => $record->record_key.':1'])->assertRedirect();
        $this->assertSame('completed', $reverse->fresh()->status);
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->assertSame($reverse->id, $event->fresh()->booking_snapshot['external_link_invitation_id']);
        $this->assertSame($event->id, $booking->fresh()->event_id);
        $this->assertSame(2, $booking->fresh()->optimistic_version);
        $this->assertSame('unknown', $record->fresh()->renter_kind);
        $this->assertSame('Secret note', $record->fresh()->internal_note);
        $this->assertNull($event->fresh()->booking_snapshot['pricing']);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->post($reverseUrl, ['decision' => 'accept', 'rental_choice' => $record->record_key.':1'])->assertRedirect();
        $this->assertSame(2, $booking->fresh()->optimistic_version);
        $this->actingAs($organizer)->postJson(route('events.booking.detach-external', $event->routeIdentifier()),
            ['booking_id' => $booking->id, 'booking_version' => 2, 'detach_confirmed' => true])->assertOk();
        $this->assertNull($booking->fresh()->event_id);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
        $again = $service->fromRepresentative($representative, $venue->id, $court->id, $record->record_key, 3, $event->id);
        $this->post(route('account.invitations.respond', $again->public_id), ['decision' => 'accept'])->assertRedirect();
        $this->assertSame('completed', $again->fresh()->status);
        $this->assertSame(4, $booking->fresh()->optimistic_version);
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
