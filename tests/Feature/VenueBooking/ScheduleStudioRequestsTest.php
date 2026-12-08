<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Enums\VenueRentalPreRequestStatus;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ScheduleStudioRequestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.conversations', true);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
    }

    public function test_interval_context_returns_overlapping_authorized_records_without_personal_or_financial_data(): void
    {
        [$owner, $venue, $court] = $this->venueWithOwner();
        $customer = $this->user();
        $first = $this->booking($venue, $court, $customer, '10:00', '11:00');
        $second = $this->booking($venue, $court, $customer, '10:30', '12:00');
        $before = $this->booking($venue, $court, $customer, '09:00', '10:30');
        $after = $this->booking($venue, $court, $customer, '11:00', '11:30');
        $own = $this->booking($venue, $court, $owner, '10:30', '11:00');
        $inquiry = $this->inquiry($venue, $court, $customer);
        $otherVenue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $foreign = $this->booking($otherVenue, $otherVenue->primaryCourt()->firstOrFail(), $customer, '10:30', '11:00');
        $otherCourt = $venue->courts()->create(['name' => 'Зал 2', 'alias' => 'zal-2', 'sort_order' => 20, 'is_primary' => false]);
        $differentCourt = $this->booking($venue, $otherCourt, $customer, '10:30', '11:00');
        $this->inquiry($venue, $otherCourt, $customer);

        $response = $this->actingAs($owner)->getJson($this->url($venue, $court))
            ->assertOk()
            ->assertJsonPath('date', '2026-12-14')->assertJsonCount(3, 'bookings')
            ->assertJsonCount(1, 'inquiries')
            ->assertJsonPath('inquiries.0.inquiry_id', $inquiry->public_id);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $rows = collect($response->json('bookings'))->keyBy('booking_id');
        $this->assertEqualsCanonicalizing([$first->public_id, $second->public_id, $own->public_id], $rows->keys()->all());
        $this->assertArrayNotHasKey($before->public_id, $rows->all());
        $this->assertArrayNotHasKey($after->public_id, $rows->all());
        $this->assertArrayNotHasKey($foreign->public_id, $rows->all());
        $this->assertArrayNotHasKey($differentCourt->public_id, $rows->all());
        $this->assertTrue($rows[$first->public_id]['manager']);
        $this->assertSame(route('account.venue-bookings.accept', $first, false), $rows[$first->public_id]['urls']['actions']['accept']);
        $this->assertTrue($rows[$first->public_id]['can_write_conversation']);
        $this->assertFalse($rows[$own->public_id]['manager']);
        $this->assertSame([], $rows[$own->public_id]['urls']['actions']);
        $this->assertArrayNotHasKey('requester', $rows[$first->public_id]);
        $this->assertArrayNotHasKey('payment', $rows[$first->public_id]);
        $this->assertArrayNotHasKey('note', $response->json('inquiries.0'));
    }

    public function test_outsider_and_schedule_only_user_cannot_discover_requests_and_foreign_court_is_rejected(): void
    {
        [$owner, $venue, $court] = $this->venueWithOwner();
        $customer = $this->user();
        $this->booking($venue, $court, $customer, '10:00', '11:00');
        $this->inquiry($venue, $court, $customer);

        // A customer's individual right to view their own request is not
        // permission to enumerate a venue's calendar.
        $this->actingAs($customer)->getJson($this->url($venue, $court))->assertForbidden();
        $outsider = $this->user();
        $this->actingAs($outsider)->getJson($this->url($venue, $court))->assertForbidden();
        $editor = $this->user();
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP, 'name' => 'Hours only',
            'status' => ContractStatusEnum::ACTIVE,
            'assigner' => UserParticipationRoleAssignerEnum::OTHER->value, 'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE, 'scope_id' => $venue->id,
            'user_id' => $editor->id, 'access_level' => VenueMembershipAccessLevelEnum::MANAGER->value,
        ]);
        $contract->permissions()->create(['permission' => VenuePermissionEnum::EDIT_SCHEDULE->value]);
        $this->actingAs($editor)->getJson($this->url($venue, $court))->assertForbidden();
        $this->getJson(route('account.venues.schedule-studio.read', [
            'venue' => $venue->id, 'court_id' => $court->id, 'from' => '2026-12-14', 'to' => '2026-12-14',
        ]))->assertOk()->assertJsonPath('inquiry_counts_available', false)
            ->assertJsonMissingPath('days.0.slots.20.inquiry_count');
        $this->actingAs($owner);
        $other = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $this->getJson($this->url($venue, $other->primaryCourt()->firstOrFail()))->assertNotFound();
        $this->getJson($this->url($venue, $court, ['end' => 630]))->assertUnprocessable();
        $this->getJson($this->url($venue, $court, ['end' => 1441]))->assertUnprocessable();
    }

    public function test_court_booking_operator_can_open_read_only_workspace_without_editor_grants(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        [, $venue, $court] = $this->venueWithOwner();
        $venue->schedule()->create(['timezone' => config('app.timezone')]);
        $otherCourt = $venue->courts()->create(['name' => 'Закрытый для оператора зал', 'alias' => 'private-court', 'sort_order' => 20, 'is_primary' => false]);
        $operator = $this->user();
        $customer = $this->user();
        $booking = $this->booking($venue, $court, $customer, '10:00', '11:00');
        $this->inquiry($venue, $court, $customer);
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP, 'name' => 'Court booking operator',
            'status' => ContractStatusEnum::ACTIVE,
            'assigner' => UserParticipationRoleAssignerEnum::OTHER->value, 'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE_COURT, 'scope_id' => $court->id,
            'user_id' => $operator->id, 'access_level' => VenueMembershipAccessLevelEnum::MANAGER->value,
        ]);
        $contract->permissions()->create(['permission' => VenuePermissionEnum::VIEW_BOOKING_REQUESTS->value]);

        $workspace = route('account.venues.booking-schedule', $venue->id);
        $this->actingAs($operator)->get($workspace)->assertOk()
            ->assertSee('data-management-schedule-studio', false)
            ->assertSee('data-auto-load="1"', false)
            ->assertDontSee('Закрытый для оператора зал');
        $link = app(\App\Modules\Venue\Application\Services\ScheduleStudioLink::class)->forRecord($operator, $booking);
        $this->assertStringContainsString('/booking-schedule?', $link);
        $this->assertStringContainsString('focus_start=600', $link);
        $args = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => '2026-12-14', 'to' => '2026-12-14'];
        $read = route('account.venues.schedule-studio.read', $args);
        $data = $this->getJson($read)->assertOk()
            ->assertJsonPath('permissions.hours', false)
            ->assertJsonPath('permissions.prices', false)
            ->assertJsonPath('permissions.occupancy', false)
            ->assertJsonPath('days.0.slots.20.inquiry_count', 1)->json();
        $this->assertSame([], $data['days'][0]['slots'][20]['tariffs']);
        $this->getJson($this->url($venue, $court))->assertOk()->assertJsonCount(1, 'bookings');
        $this->getJson(route('account.venues.schedule-studio.read', [...$args, 'court_id' => $otherCourt->id]))->assertForbidden();
        $this->getJson(route('account.venues.schedule-studio.read', [...$args, 'court_id' => null]))->assertForbidden();
        $this->postJson(route('account.venues.schedule-studio.hours', $venue->id), [
            ...$args, 'version' => $data['version'], 'operation' => 'open', 'slots' => [['date' => $args['from'], 'start' => 600]],
        ])->assertForbidden();
        $this->postJson(route('account.venues.schedule-studio.occupancy', $venue->id), [
            ...$args, 'version' => $data['version'], 'operation' => 'available', 'slots' => [['date' => $args['from'], 'start' => 600]],
        ])->assertForbidden();
        $this->postJson(route('account.venues.schedule-studio.tariffs', $venue->id), [
            ...$args, 'version' => $data['version'], 'operation' => 'set', 'scope' => 'whole', 'amount' => '100', 'slots' => [['date' => $args['from'], 'start' => 600]],
        ])->assertForbidden();

        $this->actingAs($customer)->get($workspace)->assertForbidden();
        $this->actingAs($operator);
        $contract->permissions()->delete();
        $this->get($workspace)->assertForbidden();
        $this->getJson($read)->assertForbidden();
    }

    public function test_management_grid_counts_active_inquiries_without_changing_shared_version_or_occupancy(): void
    {
        [$owner, $venue, $court] = $this->venueWithOwner();
        $venue->schedule()->create(['timezone' => config('app.timezone')]);
        $customer = $this->user();
        $url = route('account.venues.schedule-studio.read', [
            'venue' => $venue->id, 'court_id' => $court->id, 'from' => '2026-12-14', 'to' => '2026-12-14',
        ]);
        $this->actingAs($owner);
        $before = $this->getJson($url)->assertOk()->assertJsonPath('inquiry_counts_available', true)->json();
        $this->inquiry($venue, $court, $customer);
        $second = $this->inquiry($venue, $court, $customer);
        $second->forceFill(['starts_at' => $this->time('10:30'), 'ends_at' => $this->time('11:30')])->save();
        $otherCourt = $venue->courts()->create(['name' => 'Зал 2', 'alias' => 'zal-2', 'sort_order' => 20, 'is_primary' => false]);
        $this->inquiry($venue, $otherCourt, $customer);
        $after = $this->getJson($url)->assertOk()->json();
        $this->assertSame($before['version'], $after['version']);
        $slots = collect($after['days'][0]['slots'])->keyBy('start');
        $this->assertSame(0, $slots[570]['inquiry_count']);
        $this->assertSame(1, $slots[600]['inquiry_count']);
        $this->assertSame(2, $slots[630]['inquiry_count']);
        $this->assertSame(1, $slots[660]['inquiry_count']);
        $this->assertSame(0, $slots[690]['inquiry_count']);
        $this->assertSame($before['days'][0]['slots'][20]['status'], $slots[600]['status']);
        $this->assertStringNotContainsString('Private question', json_encode($after));
    }

    public function test_confirmed_cancellation_is_routed_to_existing_booking_card_not_direct_command(): void
    {
        [$owner, $venue, $court] = $this->venueWithOwner();
        $booking = $this->booking($venue, $court, $this->user(), '10:00', '11:00', VenueBookingStatusEnum::CONFIRMED);
        $response = $this->actingAs($owner)->getJson($this->url($venue, $court))->assertOk()->json('bookings.0');
        $this->assertSame($booking->public_id, $response['booking_id']);
        $this->assertArrayNotHasKey('cancel', $response['urls']['actions']);
        $this->assertArrayHasKey('cancel', $response['fallback_actions']);
        $this->assertSame(route('account.venue-bookings.show', $booking, false), $response['details_url']);
    }

    private function url(Venue $venue, VenueCourt $court, array $override = []): string
    {
        return route('account.venues.schedule-studio.requests', [
            'venue' => $venue->id, 'court_id' => $court->id, 'date' => '2026-12-14',
            'start' => 630, 'end' => 660, ...$override,
        ]);
    }

    private function user(): User
    {
        return User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
    }

    private function venueWithOwner(): array
    {
        $owner = $this->user();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP, 'name' => 'Schedule Studio owner',
            'status' => ContractStatusEnum::ACTIVE,
            'assigner' => UserParticipationRoleAssignerEnum::OTHER->value, 'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE, 'scope_id' => $venue->id,
            'user_id' => $owner->id, 'access_level' => VenueMembershipAccessLevelEnum::OWNER->value,
        ]);
        $contract->permissions()->createMany(array_map(
            fn ($permission): array => ['permission' => $permission->value],
            VenueMembershipAccessLevelEnum::OWNER->defaultPermissions(),
        ));
        return [$owner, $venue, $venue->primaryCourt()->firstOrFail()];
    }

    private function booking(Venue $venue, VenueCourt $court, User $customer, string $from, string $to,
        VenueBookingStatusEnum $status = VenueBookingStatusEnum::REQUESTED): VenueBooking
    {
        return VenueBooking::query()->create([
            'public_id' => (string) Str::uuid(), 'flow' => 'rental',
            'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'requester_user_id' => $customer->id,
            'created_by_actor_id' => app(CurrentActorResolver::class)->resolve($customer, null)->id,
            'status' => $status, 'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $this->time($from), 'ends_at' => $this->time($to),
            'optimistic_version' => 1, 'payment_state' => VenueBookingPaymentState::NOT_REQUIRED,
            'quote_snapshot' => ['policy' => ['requires_payment' => false, 'cancellation_before_minutes' => 1440]],
        ]);
    }

    private function inquiry(Venue $venue, VenueCourt $court, User $customer): VenueRentalPreRequest
    {
        return VenueRentalPreRequest::query()->create([
            'public_id' => (string) Str::uuid(), 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'requester_user_id' => $customer->id, 'created_by_actor_id' => app(CurrentActorResolver::class)->resolve($customer, null)->id,
            'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64),
            'scope' => VenueBookingScopeEnum::WHOLE, 'starts_at' => $this->time('10:00'), 'ends_at' => $this->time('11:00'),
            'note' => 'Private question', 'status' => VenueRentalPreRequestStatus::ACTIVE,
        ]);
    }

    private function time(string $clock): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-14 '.$clock, config('app.timezone'));
    }
}
