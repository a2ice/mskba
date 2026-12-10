<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\ManualCourtOccupancy;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class VenueExternalRentalClaimTest extends TestCase
{
    use RefreshDatabase;

    private function person(Role $role = Role::USER): User
    {
        return User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED, 'system_role' => $role]);
    }

    private function fixture(): array
    {
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.conversations', true);
        config()->set('features.venue_rental.private_conversations', true);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00', 'Europe/Moscow'));
        $reviewer = $this->person(Role::SUPERADMIN);
        $customer = $this->person();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update(['hoops_count' => 2, 'supports_halves' => true, 'allows_whole' => true, 'allows_halves' => true]);
        $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $reviewer, [
            'is_enabled' => true, 'allows_whole' => true, 'allows_halves' => true,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180, 'time_step_minutes' => 30,
            'minimum_lead_time_minutes' => 120, 'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 500, 'half_price_per_step_minor' => 300, 'hold_duration_minutes' => 30,
            'requires_payment' => true, 'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 1440,
        ]);
        app(ManualCourtOccupancy::class)->write($court, [['date' => '2026-12-13', 'start' => 780, 'end' => 840]], 'booked', $reviewer->id);
        $input = ['venue_court_id' => $court->id, 'starts_at' => '2026-12-13T13:00', 'duration_minutes' => 60,
            'scope' => 'whole', 'idempotency_key' => (string) Str::uuid()];
        return [$reviewer, $customer, $venue, $court, $input];
    }

    public function test_empty_claim_retry_and_private_conversation_do_not_create_booking_or_payment(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $url = route('venues.external-rental-claims.store', $venue);
        $data = $this->actingAs($customer)->postJson($url, $input)->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('channel', null)->assertJsonPath('comment', null)->json();
        $this->postJson($url, $input)->assertCreated()->assertJsonPath('id', $data['id']);
        $this->postJson($url, [...$input, 'comment' => 'different'])->assertConflict();
        $this->postJson($url, [...$input, 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->assertDatabaseCount('venue_external_rental_claims', 1);
        $this->assertDatabaseCount('rental_conversation_chains', 1);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $reviewer->id, 'title' => 'Новая заявка на подтверждение внешней аренды']);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('user_notifications')->where('user_id', $reviewer->id)->where('title', 'Новая заявка на подтверждение внешней аренды')->count());
        $claim = VenueExternalRentalClaim::query()->sole();
        $edge = $claim->chain->edges()->sole();
        $this->assertSame('customer', $edge->from_role);
        $this->assertSame('portal', $edge->to_role);
        $this->postJson(route('account.rental-conversations.store', $edge), ['client_id' => (string) Str::uuid(), 'body' => 'Booking details'])->assertCreated();
        $this->actingAs($reviewer)->getJson(route('account.external-rental-claims.show', $claim))->assertOk()->assertJsonPath('can_review', true);
        $this->getJson(route('account.rental-conversations.index', $edge))->assertOk()->assertJsonPath('messages.0.body', 'Booking details');
        $this->actingAs($this->person())->getJson(route('account.external-rental-claims.show', $claim))->assertForbidden();
        $this->getJson(route('account.rental-conversations.index', $edge))->assertForbidden();
        foreach (['venue_bookings', 'venue_booking_quotes', 'venue_booking_payment_attempts', 'venue_rental_invoices', 'venue_external_rental_records'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_reviewer_can_add_evidence_and_block_without_leaking_files(): void
    {
        Storage::fake('local');
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $review = route('account.external-rental-claims.review', $claim);
        $this->postJson($review, ['version' => 1, 'channel' => 'phone'])->assertForbidden();
        $file = UploadedFile::fake()->createWithContent('proof.txt', 'proof');
        $this->actingAs($reviewer)->postJson($review, ['version' => 1, 'channel' => 'phone', 'comment' => 'Verified details', 'attachment' => $file])
            ->assertOk()->assertJsonPath('version', 2)->assertJsonPath('channel', 'phone')->assertJsonCount(1, 'files');
        $document = $claim->files()->sole();
        Storage::disk('local')->assertExists($document->path);
        $download = route('account.external-rental-claims.files', [$claim, $document->public_id]);
        $this->actingAs($customer)->get($download)->assertOk();
        $this->actingAs($this->person())->get($download)->assertForbidden();
        $this->actingAs($reviewer)->postJson($review, ['version' => 1, 'comment' => 'stale'])->assertConflict();
        $this->postJson($review, ['version' => 2, 'decision' => 'block', 'reason' => 'Invalid evidence'])->assertOk()->assertJsonPath('status', 'blocked');
        $this->actingAs($customer)->postJson(route('account.rental-conversations.store', $claim->chain->edges()->sole()),
            ['client_id' => (string) Str::uuid(), 'body' => 'Blocked'])->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => VenueExternalRentalClaim::class, 'auditable_id' => $claim->id, 'event' => 'external_claim_reviewed']);
    }

    public function test_confirm_uses_existing_external_registry_without_charging_and_prevents_competing_confirmation(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $url = route('venues.external-rental-claims.store', $venue);
        $this->actingAs($customer)->postJson($url, $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $other = $this->person();
        $otherId = $this->actingAs($other)->postJson($url, [...$input, 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('id');
        $review = route('account.external-rental-claims.review', $claim);
        $this->actingAs($reviewer)->postJson($review, ['version' => 1, 'decision' => 'confirm', 'reason' => 'Checked with venue'])->assertUnprocessable();
        $this->postJson($review, ['version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked with venue'])
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $claim->refresh();
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'title' => 'Решение по внешней аренде']);
        $this->assertNotNull($claim->external_rental_record_id);
        $this->assertDatabaseHas('venue_external_rental_records', ['id' => $claim->external_rental_record_id, 'renter_user_id' => $customer->id]);
        $this->assertDatabaseHas('venue_bookings', ['flow' => 'external', 'status' => 'confirmed', 'requester_user_id' => null, 'payment_state' => 'not_required']);
        $this->postJson(route('account.external-rental-claims.review', $otherId), ['version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Conflict'])->assertConflict();
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_external_rental_records', 1);
        foreach (['venue_booking_quotes', 'venue_booking_payment_attempts', 'venue_rental_invoices'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $record = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->findOrFail($claim->external_rental_record_id);
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($reviewer, null);
        $registry = app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalRecords::class);
        try {
            $registry->update($venue, $court->id, $actor, $record->record_key, 1, ['renter_kind' => 'unknown'], true);
            $this->fail('A reviewed renter must not be changed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $registry->cancel($venue, $court->id, $actor, $record->record_key, 1, 'Cancelled externally', false, true);
        $this->assertSame('cancelled', $claim->fresh()->status->value);
    }

    public function test_private_chat_document_can_be_selected_as_evidence_without_copying(): void
    {
        Storage::fake('local');
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $edge = $claim->chain->edges()->sole();
        $upload = route('account.external-rental-claims.upload', $claim);
        $key = (string) Str::uuid();
        $this->postJson($upload, ['client_id' => $key, 'attachment' => UploadedFile::fake()->createWithContent('receipt.txt', 'receipt')])
            ->assertOk()->assertJsonPath('files.0.from_chat', true)->assertJsonPath('files.0.evidence', false);
        $this->postJson($upload, ['client_id' => $key, 'attachment' => UploadedFile::fake()->createWithContent('receipt.txt', 'receipt')])->assertOk()->assertJsonCount(1, 'files');
        $this->postJson($upload, ['client_id' => $key, 'attachment' => UploadedFile::fake()->createWithContent('receipt.txt', 'different')])->assertConflict();
        $document = $claim->files()->sole();
        $this->getJson(route('account.rental-conversations.index', $edge))->assertOk()->assertJsonPath('messages.0.attachment.name', 'receipt.txt');
        $review = route('account.external-rental-claims.review', $claim);
        $this->postJson($review, ['version' => 1, 'evidence_file_id' => $document->public_id])->assertForbidden();
        $this->actingAs($reviewer)->get(route('account.rental-conversations.show', $edge))->assertOk()->assertSee('Добавить из переписки')->assertSee('receipt.txt');
        $this->postJson($review, ['version' => 1, 'evidence_file_id' => $document->public_id])
            ->assertOk()->assertJsonPath('files.0.evidence', true)->assertJsonPath('version', 2);
        $this->assertDatabaseCount('venue_external_rental_claim_files', 1);
        $this->assertSame(1, count(Storage::disk('local')->allFiles()));
        $this->assertNotNull($document->fresh()->evidence_at);
        $this->actingAs($this->person())->postJson($upload, ['client_id' => (string) Str::uuid(), 'attachment' => UploadedFile::fake()->createWithContent('receipt.txt', 'receipt')])->assertForbidden();
    }


    public function test_private_calendar_statuses_and_account_event_link_use_existing_booking_acl(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), [...$input, 'comment' => 'private claim note'])->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $params = ['venue' => $venue, 'venue_court_id' => $court->id, 'date' => '2026-12-13', 'claim_details' => 1];
        $day = route('venues.schedule.day', $params);
        $this->getJson($day)->assertOk()->assertJsonPath('external_claims.0.status', 'pending')->assertJsonPath('external_claims.0.mine', true)->assertDontSee('private claim note');
        $this->getJson(route('venues.schedule.day', [...$params, 'calendar_until' => '2026-12-14']))
            ->assertOk()->assertJsonPath('days.0.external_claims.0.status', 'pending');
        $this->getJson(route('venues.schedule.day', [...$params, 'claim_details' => 0]))->assertOk()->assertJsonMissingPath('external_claims');
        $this->actingAs($reviewer)->getJson($day)->assertOk()->assertJsonPath('external_claims.0.mine', false);
        $other = $this->person();
        $this->actingAs($other)->getJson($day)->assertOk()->assertJsonCount(0, 'external_claims');
        $this->getJson(route('account.venue-bookings.index'))->assertOk()->assertJsonCount(0, 'external_claims.data');
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), ['version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked'])->assertOk();
        $claim->refresh();
        $this->actingAs($customer)->getJson(route('account.venue-bookings.index'))->assertOk()->assertJsonPath('external_claims.data.0.status', 'confirmed')->assertJsonCount(0, 'data');
        $this->getJson($day)->assertOk()->assertJsonPath('external_claims.0.status', 'confirmed');
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($customer, null);
        $event = app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => 'Claim event', 'type' => 'game', 'visibility' => 'public', 'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
        $event->forceFill(['venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'starts_at' => $claim->starts_at, 'ends_at' => $claim->ends_at, 'planned_booking_scope' => \App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::WHOLE])->save();
        $link = route('account.external-rental-claims.link', $claim);
        $this->get($link)->assertOk()->assertSee('Claim event');
        $booking = $claim->record->booking;
        $this->actingAs($other)->get($link)->assertForbidden();
        $this->actingAs($customer)->postJson(route('events.booking.attach', $event->routeIdentifier()), ['booking_id' => $booking->id])->assertOk();
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->assertSame(\App\Modules\Event\Domain\Enums\EventStatusEnum::DRAFT, $event->fresh()->status);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->getJson(route('account.venue-bookings.index'))->assertOk()->assertJsonPath('external_claims.data.0.event_url', route('events.show', $event->routeIdentifier()))->assertJsonPath('external_claims.data.0.link_url', null);
    }

    public function test_published_event_claim_preserves_schedule_until_review_and_adopts_confirmed_interval(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer);
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($customer, null);
        $event = app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => 'Published event claim', 'type' => 'training', 'visibility' => 'public',
            'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
        $old = CarbonImmutable::parse('2026-12-13 12:00', 'Europe/Moscow');
        $event->forceFill(['status' => \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED,
            'venue_id' => $venue->id, 'venue_court_id' => $court->id, 'starts_at' => $old, 'ends_at' => $old->addHour()])->save();
        $version = $event->participation_confirmation_version;
        $url = route('events.booking.external-claim', $event->routeIdentifier());
        $params = [...$input, 'event_version' => $version, 'adopt_schedule' => true];
        $this->actingAs($this->person())->postJson($url, $params)->assertNotFound();
        $this->actingAs($customer)->postJson($url, [...$params, 'adopt_schedule' => false])->assertUnprocessable();
        $data = $this->postJson($url, $params)->assertCreated()->assertJsonPath('preliminary_event_linked', true)->json();
        $this->postJson($url, $params)->assertCreated()->assertJsonPath('id', $data['id']);
        $this->assertDatabaseCount('venue_external_rental_claims', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertTrue($event->fresh()->starts_at->equalTo($old));
        $claim = VenueExternalRentalClaim::query()->sole();
        $this->assertSame($event->id, $claim->planned_event_id);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()->assertSee('Ожидает подтверждения')->assertSee('data-rental-refresh', false);
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked',
        ])->assertOk()->assertJsonPath('status', 'confirmed');
        $event->refresh();$claim->refresh();
        $booking = $claim->record->booking;
        $this->assertSame($booking->id, $event->booking_id);
        $this->assertSame($event->id, $booking->event_id);
        $this->assertTrue($event->starts_at->equalTo($booking->starts_at));
        $this->assertTrue($event->ends_at->equalTo($booking->ends_at));
        $this->assertSame($version + 1, $event->participation_confirmation_version);
        $this->assertSame(1, $event->venueRevisions()->count());
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertNull($claim->planned_event_id);
        $this->assertNull($claim->planned_event_context);
        $day = route('venues.schedule.day', ['venue' => $venue, 'venue_court_id' => $court->id, 'date' => '2026-12-13']);
        $slots = $this->actingAs($customer)->getJson($day)->assertOk()->json('slots');
        $linkedSlots = array_filter($slots, fn ($slot) => $slot['booking_group']['has_event'] ?? false);
        $this->assertCount(2, $linkedSlots);
        foreach ($linkedSlots as $slot) {
            $this->assertNull($slot['booking_group']['event']['title']);
        }
        $event->forceFill(['visibility' => \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC])->save();
        $slots = $this->getJson($day)->assertOk()->json('slots');
        $this->assertCount(2, array_filter($slots, fn ($slot) => ($slot['booking_group']['event']['title'] ?? null) === $event->title));
    }

    public function test_event_changed_during_claim_review_is_not_overwritten(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer);
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($customer, null);
        $event = app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => 'Changed event', 'type' => 'training', 'visibility' => 'public',
            'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
        $old = CarbonImmutable::parse('2026-12-13 12:00', 'Europe/Moscow');
        $event->forceFill(['status' => \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED,
            'venue_id' => $venue->id, 'venue_court_id' => $court->id, 'starts_at' => $old, 'ends_at' => $old->addHour()])->save();
        $this->postJson(route('events.booking.external-claim', $event->routeIdentifier()),
            [...$input, 'event_version' => $event->participation_confirmation_version, 'adopt_schedule' => true])->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $changed = $old->addDays(1);
        $event->forceFill(['starts_at' => $changed, 'ends_at' => $changed->addHour(),
            'participation_confirmation_version' => $event->participation_confirmation_version + 1])->save();
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim),
            ['version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked'])->assertOk();
        $this->assertNull($event->fresh()->booking_id);
        $this->assertTrue($event->fresh()->starts_at->equalTo($changed));
        $this->assertNull($claim->fresh()->planned_event_id);
        $this->assertNull($claim->fresh()->record->booking->event_id);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_owned_confirmed_interval_can_be_linked_without_claim_or_payment(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer);
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($customer, null);
        $event = app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => 'Owned rental', 'type' => 'training', 'visibility' => 'public',
            'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
        $old = CarbonImmutable::parse('2026-12-13 12:00', 'Europe/Moscow');
        $start = $old->addHours(2);
        $event->forceFill(['status' => \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED,
            'venue_id' => $venue->id, 'venue_court_id' => $court->id, 'starts_at' => $old, 'ends_at' => $old->addHour()])->save();
        $booking = \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'public_id' => (string) Str::uuid(), 'flow' => 'rental', 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $actor->id, 'requester_user_id' => $customer->id,
            'quote_snapshot' => ['policy' => ['version' => 1], 'pricing' => ['amount_minor' => 0, 'currency' => 'RUB']],
            'status' => 'confirmed', 'scope' => 'whole', 'payment_state' => 'not_required', 'optimistic_version' => 1,
            'starts_at' => $start, 'ends_at' => $start->addHour(), 'confirmed_at' => now(),
        ]);
        $params = ['venue' => $venue, 'venue_court_id' => $court->id, 'date' => '2026-12-13', 'claim_details' => 1];
        $day = route('venues.schedule.day', $params);
        $slots = $this->getJson($day)->assertOk()->json('slots');
        $this->assertCount(2, array_filter($slots, fn ($slot) => $slot['owned_rental_allowed'] ?? false));
        $bulk = $this->getJson(route('venues.schedule.day', [...$params, 'calendar_until' => '2026-12-14']))->assertOk()->json('days.0.slots');
        $this->assertCount(2, array_filter($bulk, fn ($slot) => $slot['owned_rental_allowed'] ?? false));
        $other = $this->person();
        $slots = $this->actingAs($other)->getJson($day)->assertOk()->json('slots');
        $this->assertCount(0, array_filter($slots, fn ($slot) => $slot['owned_rental_allowed'] ?? false));
        $url = route('events.booking.external-claim', $event->routeIdentifier());
        $payload = [...$input, 'starts_at' => '2026-12-13T14:00', 'event_version' => $event->participation_confirmation_version,
            'adopt_schedule' => true, 'own_booking' => true];
        $this->postJson($url, $payload)->assertNotFound();
        $this->actingAs($customer)->postJson($url, [...$payload, 'duration_minutes' => 30])->assertConflict();
        $this->postJson($url, [...$payload, 'adopt_schedule' => false])->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('booking_id', $booking->id);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('booking_id', $booking->id);
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->assertTrue($event->fresh()->starts_at->equalTo($start));
        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_external_rental_claims', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $html = $this->get(route('events.show', $event->routeIdentifier()))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<dialog[^>]+id="event-rental-detach"[\s\S]*?<\/dialog>/', $html);
        preg_match('/<dialog[^>]+id="event-rental-detach"[\s\S]*?<\/dialog>/', $html, $modal);
        $this->assertStringNotContainsString('Отмена', $modal[0]);
        $this->assertStringContainsString('data-rental-dialog-close', $modal[0]);
        $this->postJson(route('events.booking.detach', $event->routeIdentifier()), [
            'booking_id' => $booking->id, 'booking_version' => $booking->fresh()->optimistic_version, 'detach_confirmed' => true,
        ])->assertOk();
        $this->get(route('events.show', $event->routeIdentifier()))->assertOk()->assertSee('data-event-rental-open', false);
        $this->postJson($url, [...$payload, 'event_version' => $event->fresh()->participation_confirmation_version])->assertOk();
        $this->assertSame($booking->id, $event->fresh()->booking_id);
    }

    public function test_pending_draft_link_is_not_booking_and_completes_only_after_review(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $link = route('account.external-rental-claims.link.save', $claim);
        $this->get(route('account.external-rental-claims.link', $claim))->assertOk()->assertSee('Создать черновик');
        $this->postJson($link, ['version' => 1, 'action' => 'create', 'title' => 'External pending draft', 'type' => 'game'])
            ->assertOk()->assertJsonPath('preliminary_event_linked', true)->assertJsonPath('status', 'pending')->assertJsonPath('version', 2);
        $claim->refresh();
        $draft = $claim->plannedEvent;
        $this->assertNotNull($draft);
        $this->assertTrue($draft->isPreparationDraft());
        $this->assertNull($draft->booking_id);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->get(route('events.show', $draft->routeIdentifier()))->assertOk()->assertSee('Внешняя аренда на рассмотрении.');
        $this->postJson($link, ['version' => 1, 'action' => 'create', 'title' => 'Duplicate', 'type' => 'game'])->assertConflict();
        $this->assertDatabaseCount('events', 1);
        $this->actingAs($this->person())->postJson($link, ['version' => 2, 'action' => 'detach'])->assertForbidden();
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 2, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked',
        ])->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('preliminary_event_linked', false);
        $claim->refresh();
        $this->assertSame($claim->record->booking->id, $draft->fresh()->booking_id);
        $this->assertTrue($draft->fresh()->isPreparationDraft());
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('venue_rental_invoices', 0);
    }

    public function test_changed_draft_is_not_linked_automatically_and_confirmed_claim_can_create_another_draft(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $link = route('account.external-rental-claims.link.save', $claim);
        $this->postJson($link, ['version' => 1, 'action' => 'create', 'title' => 'Changed draft', 'type' => 'training'])->assertOk();
        $draft = $claim->fresh()->plannedEvent;
        $draft->forceFill(['ends_at' => $draft->ends_at->addMinutes(30)])->save();
        $this->get(route('events.show', $draft->routeIdentifier()))->assertOk()->assertSee('Расписание изменилось.');
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 2, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked',
        ])->assertOk()->assertJsonPath('preliminary_event_linked', false);
        $this->assertNull($draft->fresh()->booking_id);
        $this->assertNull($claim->fresh()->record->booking->event_id);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'body' => 'Подтверждена. Предварительная связь снята. Проверьте черновик и условия аренды.']);
        $this->actingAs($customer)->postJson($link, ['version' => 3, 'action' => 'create', 'title' => 'Confirmed rental draft', 'type' => 'training'])->assertOk();
        $booking = $claim->fresh()->record->booking;
        $this->assertNotNull($booking->event_id);
        $this->assertTrue($booking->event->isPreparationDraft());
        $this->assertNotSame($draft->id, $booking->event_id);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('events', 2);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_rental_invoices', 0);
    }

    public function test_rejected_claim_releases_preliminary_reference_without_removing_draft(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true, 'features.venue_rental.booking_events' => true]);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $link = route('account.external-rental-claims.link.save', $claim);
        $this->postJson($link, ['version' => 1, 'action' => 'create', 'title' => 'Reusable draft', 'type' => 'game'])->assertOk();
        $draft = $claim->fresh()->plannedEvent;
        $this->postJson($link, ['version' => 2, 'action' => 'detach'])->assertOk()->assertJsonPath('preliminary_event_linked', false);
        $this->postJson($link, ['version' => 3, 'action' => 'attach', 'event_id' => $draft->id])->assertOk()->assertJsonPath('preliminary_event_linked', true);
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 4, 'decision' => 'reject', 'reason' => 'No confirmation',
        ])->assertOk()->assertJsonPath('status', 'rejected')->assertJsonPath('preliminary_event_linked', false);
        $this->assertNull($draft->fresh()->booking_id);
        $this->assertTrue($draft->fresh()->isPreparationDraft());
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('events', 1);
    }

    public function test_anonymization_protects_active_claim_and_cleans_private_evidence_after_review(): void
    {
        Storage::fake('local');
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $reviewer->forceFill(['password' => 'password'])->save();
        $customer->forceFill(['username' => 'external_claim_fixture'])->save();
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), [
            ...$input, 'comment' => 'private subject note', 'attachment' => UploadedFile::fake()->createWithContent('private.txt', 'private'),
        ])->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $edge = $claim->chain->edges()->sole();
        $this->postJson(route('account.rental-conversations.store', $edge), ['client_id' => (string) Str::uuid(), 'body' => 'private message'])->assertCreated();
        $guard = app(\App\Modules\Identity\Application\Services\UserDeletionObligationGuard::class);
        try {
            $guard->assertMayDelete([$customer->id]);
            $this->fail('Active external claim must prevent deletion.');
        } catch (\App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException) {
            $this->assertTrue(true);
        }
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 1, 'decision' => 'reject', 'reason' => 'private review reason',
            'attachment' => UploadedFile::fake()->createWithContent('review.txt', 'review proof'),
        ])->assertOk();
        $paths = $claim->files()->pluck('path')->all();
        $this->assertCount(2, $paths);
        foreach ($paths as $path) $this->assertStringStartsWith('venue-external-rental-claims/'.$customer->id.'/', $path);
        $customer->delete();
        app(\App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler::class)->handle(
            $reviewer, $customer->id, $customer->username, 'password', 'Synthetic external claim anonymization.',
        );
        $this->assertTrue(User::withTrashed()->findOrFail($customer->id)->isAnonymized());
        $this->assertDatabaseHas('venue_external_rental_claims', ['id' => $claim->id, 'status' => 'rejected', 'comment' => null, 'review_reason' => null]);
        $this->assertDatabaseHas('rental_conversation_messages', ['edge_id' => $edge->id, 'body' => 'deleted']);
        $this->assertDatabaseCount('venue_external_rental_claim_files', 0);
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 2);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('venue_external_rental_claim_revisions')->where('claim_id', $claim->id)->whereNotNull('comment')->count());
        $this->getJson(route('account.external-rental-claims.show', $claim))->assertForbidden();
        foreach (\Illuminate\Support\Facades\DB::table('user_anonymization_file_cleanup')->pluck('id') as $id) {
            $this->assertTrue(app(\App\Modules\Identity\Application\Services\UserAnonymizationFiles::class)->clean($id));
        }
        Storage::disk('local')->assertMissing($paths);
        $this->assertDatabaseCount('user_anonymization_file_cleanup', 0);
    }

    public function test_handover_is_explicit_audited_and_revokes_old_moderator_access(): void
    {
        Storage::fake('local');
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        config(['features.venue_rental.portal' => true]);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), [
            ...$input, 'comment' => 'confidential handover comment', 'attachment' => UploadedFile::fake()->createWithContent('secret.txt', 'private'),
        ])->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $edge = $claim->chain->edges()->sole();
        $file = $claim->files()->sole();
        $url = route('account.external-rental-claims.handover', $claim);
        $show = route('account.external-rental-claims.show', $claim);
        $download = route('account.external-rental-claims.files', [$claim, $file->public_id]);
        $list = route('account.external-rental-claims.moderation');
        $replacement = $this->person(Role::SUPERADMIN);
        $payload = ['version' => 1, 'moderator_id' => $replacement->id, 'reason' => 'Change of reviewer shift'];
        $this->get($list)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
        $this->actingAs($replacement)->getJson($show)->assertForbidden();
        $this->get($list)->assertOk()->assertDontSee('confidential handover comment')->assertDontSee('secret.txt');
        $this->actingAs($reviewer)->postJson($url, [...$payload, 'moderator_id' => $customer->id])->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk();
        $this->getJson($show)->assertForbidden();
        $this->getJson(route('account.rental-conversations.index', $edge))->assertForbidden();
        $this->get($download)->assertForbidden();
        $this->postJson(route('account.external-rental-claims.review', $claim), ['version' => 2, 'comment' => 'former reviewer'])->assertForbidden();
        $this->actingAs($replacement)->getJson($show)->assertOk()->assertJsonPath('version', 2)->assertJsonPath('comment', 'confidential handover comment');
        $this->get($download)->assertOk();
        $this->assertDatabaseHas('user_notifications', ['user_id' => $replacement->id, 'title' => 'Вам передана заявка на внешнюю аренду']);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => VenueExternalRentalClaim::class, 'auditable_id' => $claim->id, 'event' => 'external_claim_moderator_transferred']);
        // Revocation closes access even before the next explicit transfer.
        $replacement->forceFill(['status' => UserStatusEnum::BLOCKED])->save();
        $this->getJson($show)->assertForbidden();
        $this->actingAs($reviewer)->get($list)->assertOk()->assertSee('Действующих сотрудников: 0 из 1');
        $this->postJson($url, ['version' => 2, 'moderator_id' => $reviewer->id, 'reason' => 'Restore eligible reviewer'])->assertOk();
        $this->getJson($show)->assertOk()->assertJsonPath('version', 3);
        $this->actingAs($customer)->getJson($show)->assertOk()->assertJsonPath('status', 'pending');
    }

    public function test_new_claim_prefers_authorized_assigned_manager_and_checks_live_permission(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $manager = $this->person(Role::ADMIN);
        foreach ([
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_ACCESS,
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_VIEW,
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_MANAGE,
        ] as $permission) {
            $manager->operationalPermissions()->updateOrCreate(['permission' => $permission->value], ['is_allowed' => true]);
        }
        app(\App\Modules\Venue\Application\Services\VenueAssignedManagerService::class)->assign($venue, $manager, $reviewer);
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue), $input)->assertCreated();
        $claim = VenueExternalRentalClaim::query()->sole();
        $show = route('account.external-rental-claims.show', $claim);
        $this->assertSame([$manager->id], array_column($claim->chain->nodes, 'user_ids', 'role')['portal']);
        $this->actingAs($reviewer)->getJson($show)->assertForbidden();
        $this->actingAs($manager)->getJson($show)->assertOk();
        $manager->operationalPermissions()->where('permission', 'backoffice.venue.bookings.manage')->update(['is_allowed' => false]);
        $this->getJson($show)->assertForbidden();
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.handover', $claim), [
            'version' => 1, 'moderator_id' => $manager->id, 'reason' => 'Permission revoked',
        ])->assertUnprocessable();
        $this->postJson(route('account.external-rental-claims.handover', $claim), [
            'version' => 1, 'moderator_id' => $reviewer->id, 'reason' => 'Recover review assignment',
        ])->assertOk();
        $this->getJson($show)->assertOk();
        $this->postJson(route('account.external-rental-claims.review', $claim), [
            'version' => 2, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked',
        ])->assertOk();
        $guard = app(\App\Modules\Identity\Application\Services\UserDeletionObligationGuard::class);
        $this->expectException(\App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException::class);
        $guard->assertMayDelete([$customer->id]);
    }

    public function test_partial_occupancy_and_forged_interval_are_rejected(): void
    {
        [$reviewer, $customer, $venue, $court, $input] = $this->fixture();
        $this->actingAs($customer)->postJson(route('venues.external-rental-claims.store', $venue),
            [...$input, 'duration_minutes' => 90])->assertConflict();
        $this->postJson(route('venues.external-rental-claims.store', $venue),
            [...$input, 'starts_at' => '2026-12-13T13:15'])->assertConflict();
        $this->assertDatabaseCount('venue_external_rental_claims', 0);
        $this->assertDatabaseCount('rental_conversation_chains', 0);
    }
}
