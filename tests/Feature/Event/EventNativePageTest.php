<?php

namespace Tests\Feature\Event;

use App\Modules\Event\Domain\Enums\EventParticipantRoleEnum;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Presentation\Theming\ThemeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EventNativePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        View::getFinder()->flush();
    }

    private function createEvent(User $user, Venue $venue, array $extra = []): Event
    {
        $this->actingAs($user)->postJson(route('events.funnel.store'), [
            'event_request_id' => (string) Str::uuid(),
            'venue_id' => $venue->id,
            'type' => 'training',
            'title' => 'Новая встреча',
            'visibility' => 'public',
            'slots' => [],
            ...$extra,
        ])->assertCreated();

        return Event::query()->latest('id')->firstOrFail();
    }

    private function venue(): Venue
    {
        return Venue::factory()->create([
            'status' => VenueStatusEnum::CONFIRMED,
            'is_published' => true,
            'raw_address' => 'Тестовый адрес площадки',
        ]);
    }

    public function test_total_cost_auto_sums_selected_expenses_and_preserves_manual_mode(): void
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $event = $this->createEvent($user, $this->venue(), [
            'is_paid' => true, 'total_cost_auto' => true, 'total_cost' => '9999',
            'cost_inclusions_present' => true,
            'cost_inclusion_rent' => true, 'cost_inclusion_rent_price' => '3080.25',
            'cost_inclusion_organization' => true, 'cost_inclusion_organization_price' => '1000.75',
            'cost_inclusion_equipment' => false, 'cost_inclusion_equipment_price' => '500',
            'max_participants' => 10,
        ]);
        $this->assertTrue($event->total_cost_auto);
        $this->assertSame(408100, $event->total_cost_minor);
        $this->assertSame(40810, $event->participant_cost_minor);
        $this->assertSame(\App\Modules\Event\Application\Services\EventParticipationPricing::DEFAULT_COMMENT, $event->cost_comment);

        $this->put(route('events.update', $event->routeIdentifier()), [
            'title' => $event->title, 'type' => 'training', 'visibility' => 'public',
            'is_paid' => '1', 'total_cost_auto' => '0', 'total_cost' => '5000',
            'participant_cost_auto' => '0', 'participant_cost' => '450',
        ])->assertRedirect();
        $this->assertFalse($event->fresh()->total_cost_auto);
        $this->assertSame(500000, $event->fresh()->total_cost_minor);
        $this->assertSame(45000, $event->fresh()->participant_cost_minor);
    }

    public function test_participation_pricing_is_independent_of_rental_and_remembers_only_organizer_template(): void
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $other = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $event = $this->createEvent($user, $venue, [
            'is_paid' => true,
            'total_cost' => '11000',
            'max_participants' => 10,
            'cost_comment' => 'Цена включает только организацию игры.',
            'save_cost_comment_default' => true,
        ]);
        $this->assertTrue($event->is_paid);
        $this->assertSame(1100000, $event->total_cost_minor);
        $this->assertSame(110000, $event->participant_cost_minor);
        $this->assertTrue($event->participant_cost_auto);
        $this->assertSame($event->cost_comment, $user->fresh()->default_event_cost_comment);
        $this->assertNull($other->fresh()->default_event_cost_comment);
        $this->assertArrayNotHasKey('default_event_cost_comment', $user->fresh()->toArray());
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertSee('Стоимость участия: 1 100 руб.')
            ->assertSee('Цена включает только организацию игры.');
        $this->get(route('events.edit', $event->routeIdentifier()))->assertOk()
            ->assertSee('Платное мероприятие')->assertSee('Стоимость участия, руб.');

        $base = ['title' => $event->title, 'type' => 'training', 'visibility' => 'public'];
        $url = route('events.update', $event->routeIdentifier());
        $this->put($url, [...$base, 'is_paid' => '1', 'total_cost' => '11000',
            'participant_cost_auto' => '0', 'participant_cost' => '1200.50', 'max_participants' => 20,
            'cost_comment' => 'Только для этой игры.'])->assertRedirect();
        $this->assertSame(120050, $event->fresh()->participant_cost_minor);
        $this->assertFalse($event->fresh()->participant_cost_auto);
        $this->assertSame('Цена включает только организацию игры.', $user->fresh()->default_event_cost_comment);

        $this->put($url, [...$base, 'is_paid' => '1', 'total_cost' => '11000',
            'participant_cost_auto' => '1', 'max_participants' => 20])->assertRedirect();
        $this->assertSame(55000, $event->fresh()->participant_cost_minor);

        $second = $this->createEvent($user, $venue, ['is_paid' => true, 'total_cost' => '1000']);
        $this->assertSame(10000, $second->participant_cost_minor);
        $this->assertSame('Цена включает только организацию игры.', $second->cost_comment);

        $third = $this->createEvent($other, $venue, ['is_paid' => true, 'total_cost' => '1000']);
        $this->assertNotSame($second->cost_comment, $third->cost_comment);

        $this->actingAs($user)->put($url, [...$base, 'is_paid' => '0'])->assertRedirect();
        $this->assertFalse($event->fresh()->is_paid);
        $this->assertNull($event->fresh()->participant_cost_minor);
        $this->assertSame([], $event->fresh()->cost_inclusions);
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertDontSee('data-event-participation-price', false);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_cost_inclusions_are_editable_and_item_prices_are_not_public(): void
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $event = $this->createEvent($user, $venue, ['is_paid' => true, 'total_cost' => '1000']);
        $this->assertSame(['rent', 'organization'], array_keys($event->cost_inclusions));
        $base = ['title' => $event->title, 'type' => 'training', 'visibility' => 'public'];
        $url = route('events.update', $event->routeIdentifier());
        $this->put($url, [...$base,
            'cost_inclusions_present' => '1', 'cost_inclusion_equipment' => '1',
            'cost_inclusion_equipment_price' => '73.19', 'cost_inclusion_equipment_comment' => 'Мячи и манишки',
            'cost_inclusion_custom' => '1', 'cost_inclusion_custom_title' => 'Судейство',
            'cost_inclusion_custom_price' => '0',
        ])->assertRedirect();
        $event->refresh();
        $this->assertSame('73.19', $event->cost_inclusions['equipment']['price']);
        $this->assertSame('0', $event->cost_inclusions['custom']['price']);
        $this->assertSame(100000, $event->total_cost_minor);
        $this->assertArrayNotHasKey('cost_inclusions', $event->toArray());
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertSee('Мячи и манишки')->assertSee('Судейство')->assertDontSee('73.19');
        $this->get(route('events.edit', $event->routeIdentifier()))->assertOk()->assertSee('73.19');
        $this->put($url, $base)->assertRedirect();
        $this->assertSame('73.19', $event->fresh()->cost_inclusions['equipment']['price']);
        $this->put($url, [...$base, 'cost_inclusions_present' => '1'])->assertRedirect();
        $this->assertSame([], $event->fresh()->cost_inclusions);
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertDontSee('data-event-cost-inclusions', false);
    }

    public function test_preliminary_time_comment_has_its_own_personal_template_and_independent_status(): void
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $other = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $comment = 'Время уточним в пятницу.';
        $event = $this->createEvent($user, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\TH:i'), 'duration_minutes' => 90]],
            'time_comment' => $comment,
            'save_time_comment_default' => true,
        ]);
        $this->assertSame($comment, $event->time_comment);
        $this->assertSame($comment, $user->fresh()->default_event_time_comment);
        $this->assertNull($user->fresh()->default_event_cost_comment);
        $this->assertNull($other->fresh()->default_event_time_comment);
        $this->assertArrayNotHasKey('default_event_time_comment', $user->fresh()->toArray());
        $url = route('events.show', $event->routeIdentifier());
        $this->get($url)->assertOk()->assertSee($comment);
        $second = $this->createEvent($user, $venue);
        $this->assertSame($comment, $second->time_comment);
        $this->put(route('events.update', $second->routeIdentifier()), [
            'title' => $second->title, 'type' => 'training', 'visibility' => 'public',
            'time_comment' => 'Только для этого события.',
        ])->assertRedirect();
        $this->assertSame('Только для этого события.', $second->fresh()->time_comment);
        $this->assertSame($comment, $user->fresh()->default_event_time_comment);

        $booking = $event->booking()->create([
            'venue_id' => $venue->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
        ]);
        $this->get($url)->assertOk()->assertSee($comment);
        $this->put(route('events.update', $event->routeIdentifier()), [
            'title' => $event->title, 'type' => 'training', 'visibility' => 'public',
            'time_confirmed' => '1',
        ])->assertRedirect();
        $this->get($url)->assertOk()->assertDontSee($comment);
        $this->assertSame($comment, $event->fresh()->time_comment);
        $this->put(route('events.update', $event->routeIdentifier()), [
            'title' => $event->title, 'type' => 'training', 'visibility' => 'public',
            'time_confirmed' => '0', 'time_comment' => '', 'save_time_comment_default' => '1',
        ])->assertRedirect();
        $this->get($url)->assertOk()->assertDontSee('aria-label="Время предварительное — комментарий организатора"', false);
        $this->assertSame('', $event->fresh()->time_comment);
        $this->assertSame('', $user->fresh()->default_event_time_comment);
    }

    public function test_undated_page_keeps_organizer_and_discussion_and_does_not_book(): void
    {
        $user = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $venue->courts()->first() ?? $venue->courts()->create([
            'name' => 'Основной зал', 'alias' => 'court-main', 'is_primary' => true, 'sort_order' => 10,
        ]);
        $event = $this->createEvent($user, $venue);
        $url = route('events.show', $event->routeIdentifier());

        $this->assertNull($event->venue_court_id);
        $this->get($url)->assertOk()
            ->assertSee('data-native-event-page', false)
            ->assertSee('Черновик')
            ->assertSee('Дата и время не определены')
            ->assertDontSee('не более 3 действий в минуту')
            ->assertDontSee('Договоритесь о деталях игры.')
            ->assertSee('Любой зал')
            ->assertSee($venue->name)
            ->assertSee('Посмотреть на карте')
            ->assertDontSee('Посмотреть занятость')
            ->assertSee('data-venue-play-page', false)
            ->assertSee('data-venue-play-message-form', false)
            ->assertSee('data-venue-play-edit-cancel', false)
            ->assertSee('data-chat-composer', false)
            ->assertSee('data-chat-actions', false)
            ->assertSee('data-event-response-choice="confirmed"', false)
            ->assertSee('data-event-response-choice="tentative"', false)
            ->assertDontSee('Как это было')
            ->assertDontSee('Материалов по данному мероприятию пока нет')
            ->assertDontSee('href="#event-report"', false)
            ->assertDontSee('id="event-report"', false)
            ->assertDontSee('data-chat-action="event-rsvp"', false)
            ->assertSee('data-chat-context-delete hidden', false)
            ->assertSee('data-venue-play-delete-dialog', false)
            ->assertSee('Указать дату и время')
            ->assertDontSee('id="event-booking"', false);

        $this->patchJson(route('events.participation', $event->routeIdentifier()), ['status' => 'left'])->assertOk();
        $organizer = $event->participants()->firstOrFail();
        $this->assertSame(EventParticipantRoleEnum::ORGANIZER, $organizer->role);
        $this->assertSame(EventParticipantStatusEnum::LEFT, $organizer->status);
        $this->get($url)->assertOk()->assertSee('data-event-status="left"', false)->assertSee('data-venue-play-message-form', false);

        $this->get(route('events.edit', $event->routeIdentifier()))->assertOk();
        $this->put(route('events.update', $event->routeIdentifier()), [
            'title' => 'Черновик изменён', 'type' => 'training', 'visibility' => 'public',
            'description' => 'Тест', 'max_participants' => 10,
        ])->assertRedirect();
        $this->assertNull($event->fresh()->starts_at);
        $this->assertSame(EventStatusEnum::DRAFT, $event->fresh()->status);
        $this->assertDatabaseCount('venue_bookings', 0);

        $this->actingAs(User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]))
            ->get($url)->assertNotFound();
    }

    public function test_existing_event_requires_contact_for_booking_but_remains_visible(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $court = $venue->courts()->firstOrFail();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'venue_court_id' => $court->id,
            'slots' => [['starts_at' => $start->format('Y-m-d\TH:i'), 'duration_minutes' => 90]],
        ]);
        $owner->contacts()->update(['verified_at' => null]);
        $url = route('events.show', $event->routeIdentifier());

        $this->get($url)->assertOk()
            ->assertSee('Для бронирования необходимо иметь подтверждённый контакт')
            ->assertSee('Продолжить подтверждение')
            ->assertSee($start->locale('ru')->translatedFormat('j F Y года · H:i').'–20:30')
            ->assertDontSee('Посмотреть занятость');
        foreach (['events.booking.quote', 'events.booking.store'] as $route) {
            $this->post(route($route, $event->routeIdentifier()), [
                'expected_version' => $event->participation_confirmation_version,
            ])->assertRedirect($url)
                ->assertSessionHas('error', 'Для бронирования необходимо иметь подтверждённый контакт');
        }
        $this->assertDatabaseCount('events', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_event_rental_shows_linked_request_status_before_confirmation(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 90]],
        ]);
        $booking = $event->booking()->create([
            'venue_id' => $venue->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'status' => VenueBookingStatusEnum::REQUESTED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
        ]);
        $url = route('events.show', $event->routeIdentifier());
        foreach ([VenueBookingStatusEnum::REQUESTED, VenueBookingStatusEnum::HELD, VenueBookingStatusEnum::CONFIRMED] as $status) {
            $booking->update(['status' => $status]);
            $this->get($url)->assertOk()
                ->assertSee('data-event-rental-status="'.$status->value.'"', false)
                ->assertSee($status === VenueBookingStatusEnum::REQUESTED ? 'На рассмотрении' : $status->label())
                ->assertDontSee('data-event-rental-open>', false);
        }
        $this->assertSame($event->id, $booking->fresh()->event_id);
        $this->assertDatabaseCount('venue_bookings', 1);
    }

    public function test_payment_status_is_independent_from_booking_and_private_to_payer(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 90]],
        ]);
        $booking = $event->booking()->create([
            'venue_id' => $venue->id, 'created_by_actor_id' => $event->organizer_actor_id,
            'status' => VenueBookingStatusEnum::HELD, 'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at, 'ends_at' => $event->ends_at,
        ]);
        DB::table('venue_bookings')->where('id', $booking->id)->update([
            'public_id' => (string) Str::uuid(), 'requester_user_id' => $owner->id,
            'payment_state' => 'not_started',
            'quote_snapshot' => json_encode(['policy' => ['invoice_workflow' => true, 'requires_payment' => true]]),
        ]);
        $event->forceFill(['booking_id' => $booking->id])->save();
        $url = route('events.show', $event->routeIdentifier());
        $this->get($url)->assertOk()
            ->assertSee('data-event-rental-payment="awaiting_invoice"', false);
        $invoice = \App\Modules\VenueBooking\Domain\Models\VenueRentalInvoice::query()->create([
            'public_id' => (string) Str::uuid(), 'number' => 'INV-963-TEST',
            'venue_booking_id' => $booking->id, 'kind' => 'buyer',
            'issuer_kind' => 'portal', 'payer_kind' => 'buyer', 'payer_user_id' => $owner->id,
            'status' => 'issued', 'currency' => 'RUB', 'amount_minor' => 10000,
            'title' => 'Аренда', 'payment_methods' => ['sbp'], 'quote_snapshot' => [],
            'issued_at' => now(), 'due_at' => now()->addMinutes(30),
        ]);
        foreach ([
            'issued' => 'Счёт выставлен',
            'claimed' => 'Ожидает подтверждения оплаты',
            'paid' => 'Счёт оплачен',
            'postpay' => 'Постоплата согласована',
            'void' => 'Счёт отменён',
        ] as $state => $label) {
            $invoice->update(['status' => $state]);
            $this->get($url)->assertOk()
                ->assertSee('data-event-rental-status="held"', false)
                ->assertSee('data-event-rental-payment="'.$state.'"', false)
                ->assertSee($label);
        }
        $invoice->update(['status' => 'postpay']);
        $booking->update(['status' => VenueBookingStatusEnum::CONFIRMED]);
        $this->get($url)->assertOk()
            ->assertSee('data-event-rental-status="confirmed"', false)
            ->assertSee('data-event-rental-payment="postpay"', false);
        $other = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($other)->get($url)->assertOk()
            ->assertSee('data-event-rental-status="confirmed"', false)
            ->assertDontSee('data-event-rental-payment="', false)
            ->assertDontSee('Постоплата согласована');
    }

    public function test_published_event_uses_nonprimary_selected_hall_and_booking_popup(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $venue->courts()->first() ?? $venue->courts()->create([
            'name' => 'Основной зал', 'alias' => 'court-main', 'is_primary' => true, 'sort_order' => 10,
        ]);
        $court = $venue->courts()->create([
            'name' => 'Испытательный зал', 'alias' => 'court-test', 'is_primary' => false, 'sort_order' => 20,
        ]);
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'venue_court_id' => $court->id,
            'slots' => [['starts_at' => $start->format('Y-m-d\TH:i'), 'duration_minutes' => 90]],
        ]);
        $this->assertSame($court->id, $event->venue_court_id);

        $booking = $event->booking()->create([
            'venue_id' => $venue->id,
            'venue_court_id' => $court->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
        ]);
        $this->assertSame($court->id, $booking->venue_court_id);
        $reader = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($reader)->get(route('events.show', $event->routeIdentifier()))
            ->assertOk()->assertSee('data-native-event-page', false)
            ->assertSee('Испытательный зал')
            ->assertSee('19:00')
            ->assertSee('data-event-dialog-open="event-booking"', false)
            ->assertSee('id="event-booking"', false)
            ->assertSee('Бронирование №'.$booking->id)
            ->assertDontSee('Пригласить участников')
            ->assertDontSee('Перейти к заявке');
    }

    public function test_organizer_can_delete_and_restore_with_reason_and_personal_notifications(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $going = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $thinking = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $declined = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 90]],
        ]);
        foreach ([[$going, 'confirmed'], [$thinking, 'tentative'], [$declined, 'left']] as [$user, $status]) {
            $event->participants()->create([
                'user_id' => $user->id,
                'role' => EventParticipantRoleEnum::PARTICIPANT,
                'status' => $status,
                'participation_roles' => ['player'],
                'confirmation_version' => $event->participation_confirmation_version,
            ]);
        }
        $delete = route('events.lifecycle.delete', $event->routeIdentifier());
        $restore = route('events.lifecycle.restore', $event->routeIdentifier());
        $statusUrl = route('events.lifecycle.show', $event->routeIdentifier());
        $reason = 'Изменились планы организатора';
        $restoreReason = 'Удалось найти подходящее время';

        $this->actingAs($going)->get(route('events.show', $event->routeIdentifier()))
            ->assertOk()->assertDontSee('data-event-lifecycle-open', false);
        $this->postJson($delete, ['reason' => $reason])->assertForbidden();

        $this->actingAs($owner)->get(route('events.show', $event->routeIdentifier()))
            ->assertOk()->assertSee('Удалить мероприятие');
        $this->postJson($delete, ['reason' => '  коротко  '])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($delete, ['reason' => '  '.$reason.'  '])->assertRedirect($statusUrl);
        $this->assertSoftDeleted('events', ['id' => $event->id]);
        $this->assertDatabaseHas('event_lifecycle_changes', ['event_id' => $event->id, 'action' => 'deleted', 'reason' => $reason]);
        $this->get($statusUrl)->assertOk()->assertSee('Восстановить мероприятие')->assertSee($reason);
        $this->get(route('account.events.deleted'))->assertOk()->assertSee($event->title);
        $this->post($delete, ['reason' => $reason])->assertRedirect($statusUrl);

        $notifications = fn () => DB::table('user_notifications')->where('payload->source', 'event.lifecycle')
            ->where('payload->event_id', $event->id);
        $this->assertSame(2, $notifications()->count());
        $this->assertEqualsCanonicalizing([$going->id, $thinking->id], $notifications()->pluck('user_id')->all());
        $this->assertStringContainsString($reason, $notifications()->first()->body);

        $this->actingAs($going)->get($statusUrl)->assertOk()->assertSee($reason)->assertDontSee('Восстановить мероприятие');
        $this->postJson($restore, ['reason' => $restoreReason])->assertForbidden();
        $this->actingAs($declined)->get($statusUrl)->assertNotFound();

        $this->actingAs($owner)->postJson($restore, ['reason' => '  мало  '])->assertUnprocessable();
        $this->post($restore, ['reason' => $restoreReason])->assertRedirect(route('events.show', $event->routeIdentifier()));
        $this->assertNotSoftDeleted('events', ['id' => $event->id]);
        $this->assertDatabaseHas('event_lifecycle_changes', ['event_id' => $event->id, 'action' => 'restored', 'reason' => $restoreReason]);
        $this->assertSame(4, $notifications()->count());
        $this->assertSame(4, $event->participants()->count());
        $this->post($restore, ['reason' => $restoreReason])->assertRedirect();
        $this->assertSame(4, $notifications()->count());
    }

    public function test_deleting_and_restoring_event_keeps_active_booking_and_slot(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $start = CarbonImmutable::now('Europe/Moscow')->addDays(2)->setTime(19, 0);
        $event = $this->createEvent($owner, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 90]],
        ]);
        $booking = $event->booking()->create([
            'venue_id' => $venue->id,
            'created_by_actor_id' => $event->organizer_actor_id,
            'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
        ]);
        $identifier = $event->routeIdentifier();
        $this->get(route('events.show', $identifier))->assertOk()
            ->assertSee('К данному мероприятию привязана бронь')
            ->assertSee($venue->name)->assertSee('19:00')->assertSee('Всё равно удалить');
        $this->post(route('events.lifecycle.delete', $identifier), ['reason' => 'Нужно перенести мероприятие'])->assertRedirect();
        $this->assertSoftDeleted('events', ['id' => $event->id]);
        $this->assertSame($event->id, $booking->fresh()->event_id);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);
        $this->assertTrue($booking->fresh()->status->occupiesVenue());
        $this->post(route('events.lifecycle.restore', $identifier), ['reason' => 'Мероприятие всё же состоится'])->assertRedirect();
        $this->assertNotSoftDeleted('events', ['id' => $event->id]);
        $this->assertSame($booking->id, $event->fresh()->booking->id);
        $this->assertSame(VenueBookingStatusEnum::CONFIRMED, $booking->fresh()->status);

        $this->post(route('events.lifecycle.delete', $identifier), ['reason' => 'Планы снова изменились'])->assertRedirect();
        DB::table('venue_bookings')->where('id', $booking->id)->update(['status' => 'cancelled']);
        $this->post(route('events.lifecycle.restore', $identifier), ['reason' => 'Найдём другое бронирование'])->assertRedirect();
        $this->assertNotSoftDeleted('events', ['id' => $event->id]);
        $this->assertNull($event->fresh()->booking);
        $this->assertNull($booking->fresh()->event_id);
        $this->assertSame(VenueBookingStatusEnum::CANCELLED, $booking->fresh()->status);
    }

    public function test_event_revision_history_shows_changed_duration_not_unchanged_venue(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = $this->venue();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', config('app.timezone')));
        $start = CarbonImmutable::parse('2026-12-13 18:00', config('app.timezone'));
        $event = $this->createEvent($owner, $venue, [
            'slots' => [['starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 90]],
        ]);

        $this->put(route('events.update', $event->routeIdentifier()), [
            'title' => $event->title, 'venue_id' => $venue->id,
            'type' => 'training', 'visibility' => 'public',
            'starts_at' => $start->format('Y-m-d\\TH:i'), 'duration_minutes' => 120,
        ])->assertSessionHasNoErrors();

        $revision = $event->venueRevisions()->sole();
        $this->assertSame($revision->previous_venue_id, $revision->next_venue_id);
        $this->assertSame(90, (int) $revision->previous_starts_at->diffInMinutes($revision->previous_ends_at));
        $this->assertSame(120, (int) $revision->next_starts_at->diffInMinutes($revision->next_ends_at));

        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertSee('id="event-revision-history"', false)
            ->assertSeeText('Длительность: 90 мин. → 120 мин.')
            ->assertSeeText('История изменений')
            ->assertDontSeeText('История изменений места и времени')
            ->assertSeeText('Окончание: 13 дек., 19:30 → 20:00')
            ->assertDontSeeText('13 дек., 19:30 → 13 дек.')
            ->assertDontSee($venue->name.' → '.$venue->name);

        $revision->forceFill(['next_ends_at' => $start->addDay()->setTime(20, 0)])->save();
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertSeeText('Окончание: 13 дек., 19:30 → 14 дек., 20:00');

        $revision->forceFill(['next_ends_at' => $start->addYear()->setTime(20, 0)])->save();
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()
            ->assertSeeText('Окончание: 13 дек. 2026, 19:30 → 13 дек. 2027, 20:00');
        $this->travelBack();
    }

    public function test_epilogue_is_visible_only_after_event_ends(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $event = $this->createEvent($owner, $this->venue());
        $url = route('events.show', $event->routeIdentifier());
        $now = now();

        foreach ([
            [EventStatusEnum::PUBLISHED, $now->copy()->addHour(), $now->copy()->addHours(2)],
            [EventStatusEnum::PUBLISHED, $now->copy()->subHour(), $now->copy()->addHour()],
        ] as [$status, $start, $end]) {
            $event->forceFill(['status' => $status, 'starts_at' => $start, 'ends_at' => $end])->save();
            $this->get($url)->assertOk()
                ->assertDontSee('href="#event-report"', false)
                ->assertDontSee('id="event-report"', false)
                ->assertDontSee('id="event-report-editor"', false)
                ->assertDontSee('Как это было');
        }

        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'starts_at' => $now->copy()->subHours(2), 'ends_at' => $now->copy()->subHour()])->save();
        $this->get($url)->assertOk()
            ->assertSee('href="#event-report"', false)
            ->assertSee('id="event-report"', false)
            ->assertSee('Материалов по данному мероприятию пока нет');
    }

    public function test_owner_can_close_and_reopen_ended_event_and_report_becomes_read_only(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $outsider = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $event = $this->createEvent($owner, $this->venue());
        $url = route('events.show', $event->routeIdentifier());
        $closure = route('events.closure', $event->routeIdentifier());
        $event->forceFill(['status' => EventStatusEnum::PUBLISHED, 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)])->save();
        $this->patchJson($closure, ['closed' => true])->assertConflict();
        $event->forceFill(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHour(), 'result_description' => 'Итоги игры'])->save();
        $this->get($url)->assertOk()->assertSee('Мероприятие уже состоялось')->assertSee('data-event-dialog-open="event-closure"', false);
        $this->actingAs($outsider)->patchJson($closure, ['closed' => true])->assertForbidden();
        $this->get($url)->assertOk()->assertDontSee('data-event-dialog-open="event-closure"', false);
        $this->actingAs($owner)->from($url)->patch($closure, ['closed' => '1'])->assertRedirect($url);
        $this->assertTrue($event->fresh()->isClosed());
        $this->get($url)->assertOk()->assertSee('Мероприятие закрыто')
            ->assertSee('Повторно открыть мероприятие')->assertSee('Итоги игры')
            ->assertDontSee('id="event-report-editor"', false)
            ->assertDontSee('data-event-participate aria-haspopup', false)
            ->assertDontSee('data-event-dialog-open="event-invite"', false);
        $this->getJson(route('events.wall.index', ['event' => $event->routeIdentifier(), 'report' => 1]))
            ->assertOk()->assertJsonPath('can_post', false)->assertJsonPath('can_react', false);
        $this->postJson(route('events.report.store', $event->routeIdentifier()), ['result_description' => 'Изменение'])->assertForbidden();
        $this->assertSame('Итоги игры', $event->fresh()->result_description);
        $this->from($url)->patch($closure, ['closed' => '0'])->assertRedirect($url);
        $this->assertFalse($event->fresh()->isClosed());
        $this->get($url)->assertOk()->assertSee('Мероприятие уже состоялось')->assertSee('id="event-report-editor"', false);
    }

    public function test_finished_event_report_and_feedback_settings_permissions(): void
    {
        $owner = User::factory()->withVerifiedContact()->create(['status'=>UserStatusEnum::CONFIRMED]);
        $event = $this->createEvent($owner, $this->venue(), ['discussion_enabled'=>false,'report_comments_enabled'=>true]);
        $this->assertFalse($event->discussion_enabled);
        $event->forceFill(['status'=>EventStatusEnum::COMPLETED,'starts_at'=>now()->subHours(3),'ends_at'=>now()->subHour()])->save();
        $url = route('events.show',$event->routeIdentifier());
        $this->get($url)->assertOk()->assertSee('Завершено')->assertSee('data-report-reaction="like"',false)
            ->assertSee('data-report-like-count',false)->assertSee('data-event-report-wall',false)
            ->assertSee('href="#event-report"', false)->assertSee('id="event-report"', false)
            ->assertSee('placeholder="Написать сообщение"', false)
            ->assertSee('placeholder="Написать комментарий"', false)
            ->assertDontSee('data-event-participate aria-haspopup',false);
        $this->post(route('events.report.store',$event->routeIdentifier()),['result_description'=>'Отличная игра'])->assertRedirect();
        $this->get($url)->assertOk()->assertSee('Отличная игра');
        $settings=route('events.feedback.settings',$event->routeIdentifier());
        $this->patch($settings,['discussion_enabled'=>true,'report_comments_enabled'=>false])->assertRedirect();
        $this->assertFalse($event->fresh()->report_comments_enabled);
        $this->actingAs(User::factory()->withVerifiedContact()->create(['status'=>UserStatusEnum::CONFIRMED]))
            ->patchJson($settings,['discussion_enabled'=>true,'report_comments_enabled'=>true])->assertForbidden();
        $this->postJson(route('events.report.store',$event->routeIdentifier()),['result_description'=>'Чужой отчёт'])->assertForbidden();
        $this->assertSame('Отличная игра',$event->fresh()->result_description);
    }
}
