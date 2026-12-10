<?php

namespace Tests\Feature\VenueIntegration;

use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\Venue\Application\Services\VenueScheduleDayOccupancy;
use App\Modules\Event\Application\Services\VenueEventAvailability;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler;
use App\Modules\VenueBooking\Application\UseCases\RequestVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException;
use App\Modules\VenueIntegration\Application\Services\ExternalAvailabilitySnapshotRecorder;
use App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use Illuminate\Support\Facades\Cache;
use App\Modules\VenueIntegration\Application\Jobs\RefreshVisitedCourtSchedule;
use App\Modules\VenueIntegration\Application\Services\VisitScheduleRefresh;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event as EventFacade;
use App\Modules\VenueIntegration\Application\Events\VisitedCourtScheduleRefreshed;
use App\Modules\VenueIntegration\Application\Services\ApplyFindSportSnapshotToNativeSchedule;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use App\Modules\VenueBooking\Application\Queries\GetVenueAvailability;
use App\Modules\VenueIntegration\Application\Services\VenueIntegrationManager;
use App\Modules\VenueIntegration\Domain\Models\ExternalAvailabilitySnapshot;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class ExternalAvailabilitySnapshotRecorderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-13 12:00:00', 'Europe/Moscow'));
    }

    private function actor(): User
    {
        $actor = User::factory()->withVerifiedContact()->create([
            'system_role' => UserSystemRoleEnum::SUPERADMIN,
            'status' => UserStatusEnum::CONFIRMED,
        ]);
        $actor->createProfile([]);

        return $actor;
    }

    private function source(User $actor, Venue $venue, string $playgroundId = '4805', bool $preserveManual = false): VenueIntegrationSource
    {
        $manager = app(VenueIntegrationManager::class);
        $config = $manager->saveConfiguration($venue, $actor, [
            'name' => 'Тестовое расписание',
            'timezone' => 'Europe/Moscow',
            'freshness_ttl_seconds' => 900,
            'horizon_days' => 7,
            'refresh_on_visit' => false,
            'scheduled_refresh' => false,
            'preserve_manual_schedule' => $preserveManual,
            'mode' => 'test',
            'enabled' => false,
        ]);

        return $manager->saveSource($config, $actor, [
            'name' => 'FindSport '.$playgroundId,
            'adapter_key' => 'api',
            'external_id' => $playgroundId,
            'endpoint_url' => 'https://findsport.ru/playground/'.$playgroundId,
            'priority' => 100,
            'capabilities' => ['availability', 'pricing'],
            'permission_status' => 'testing_only',
            'permission_reference' => 'Verified offline test fixture',
            'court_ids' => [$venue->courts()->firstOrFail()->id],
            'enabled' => false,
        ]);
    }

    private function report(
        VenueIntegrationSource $source,
        string $startTime = '07:00',
        int $slotsPerDay = 34,
        string $externalCourtId = '9068',
        int $sourceStep = 30,
    ): array
    {
        $days = [];
        for ($day = 0; $day < 7; $day++) {
            $date = CarbonImmutable::parse('2026-11-13', 'Europe/Moscow')->addDays($day);
            $slots = [];
            for ($i = 0; $i < $slotsPerDay; $i++) {
                $start = $date->setTimeFromTimeString($startTime)->addMinutes($i * $sourceStep);
                $slots[] = [
                    'time' => $start->format('H:i'),
                    'ends_at' => $start->addMinutes($sourceStep)->format('H:i'),
                    'status' => $day === 0 && $i === 2 ? 'booked' : 'available',
                    'price_minor' => $sourceStep === 5 ? [29167, 29166, 29167][$i % 3] : 162500,
                ];
            }
            $days[] = [
                'date' => $date->toDateString(),
                'complete' => true,
                'slot_count' => count($slots),
                'counts' => [
                    'available' => count($slots) - ($day === 0 ? 1 : 0),
                    'booked' => $day === 0 ? 1 : 0,
                    'unavailable' => 0, 'unknown' => 0,
                ],
                'slots' => $slots,
            ];
        }

        return [
            'provider' => 'FindSport',
            'external_id' => (int) $source->external_id,
            'external_court_id' => $externalCourtId,
            'timezone' => 'Europe/Moscow',
            'step_minutes' => $sourceStep,
            'minimum_minutes' => 60,
            'price_currency' => 'RUB',
            'observed_at' => now()->toIso8601String(),
            'source_id' => $source->id,
            'venue_court_id' => $source->courtMappings()->firstOrFail()->venue_court_id,
            'days' => $days,
        ];
    }

    public function test_campus_switch_preserves_configured_commission_and_manual_price_and_blocks_old_refresh(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('venue_integrations.apply_campus_native_enabled', true);
        config()->set('venue_integrations.campus_preview_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('features.venue_rental.rental_flow', false);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $court = $venue->courts()->firstOrFail();
        $oldSource = $this->source($actor, $venue, '4805', true);
        $this->assertTrue($oldSource->integration->preserve_manual_schedule);
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $importer = app(ApplyFindSportSnapshotToNativeSchedule::class);
        $old = $recorder->record($oldSource, $actor, $this->report($oldSource));
        $importer->apply($oldSource, $old, $actor);
        $oldSource->update(['enabled' => true]);
        $source = app(VenueIntegrationManager::class)->saveSource($oldSource->integration, $actor, [
            'name' => 'Campus', 'adapter_key' => 'campus', 'external_id' => '69',
            'endpoint_url' => 'https://sportcampus.ru/molnia_1_booking',
            'priority' => 100, 'capabilities' => ['availability', 'pricing'],
            'permission_status' => 'testing_only', 'permission_reference' => 'Offline fixture',
            'court_ids' => [$court->id], 'enabled' => false,
        ]);
        $report = $this->report($source, '00:00', 96, '69', 15);
        $report['provider'] = 'Campus';
        foreach ($report['days'] as &$day) {
            foreach ($day['slots'] as $i => &$slot) {
                $slot['price_minor'] = $i % 2 === 0 ? 100000 : 137500;
                $slot['status'] = $slot['status'] === 'booked' ? 'unavailable' : 'available';
            }
            unset($slot);
        }
        unset($day);
        foreach ([4, 5] as $i) {
            $report['days'][0]['slots'][$i]['status'] = 'unavailable';
            $report['days'][0]['slots'][$i]['price_minor'] = null;
        }
        foreach ([6, 7] as $i) {
            $report['days'][0]['slots'][$i]['status'] = 'unavailable';
        }
        $snapshot = $recorder->record($source, $actor, $report);
        $importer->apply($source, $snapshot, $actor);
        $this->assertFalse($oldSource->fresh()->enabled);
        $this->assertFalse($source->fresh()->enabled);
        $this->assertSame(672, $snapshot->slots()->count());
        $this->assertSame('Campus', app(AppliedImportedCourtAvailability::class)->activeFor($court)->snapshot->provider);
        $this->assertSame(335, $court->calendarSlotPrices()->count());
        $this->assertSame(237500, $court->calendarSlotPrices()->whereDate('date', '2026-11-13')
            ->where('starts_at', '00:00:00')->value('whole_price_per_step_minor'));
        $commissionPolicy = \App\Modules\Venue\Domain\Models\VenueCommissionPolicy::query()->create([
            'venue_id' => $venue->id, 'mode_override' => 'fixed', 'value_override' => 50000,
            'currency' => 'RUB', 'disable_all_commissions' => false, 'version' => 1,
        ]);
        $breakdown = app(\App\Modules\VenueBooking\Application\Services\VenueCommissionCalculator::class)
            ->calculate($venue, $court, 237500, 'RUB');
        $this->assertSame(287500, $breakdown['total_minor']);
        $this->assertSame(50000, $breakdown['portal_fee_minor']);
        $this->assertSame(0, $breakdown['agent_fee_minor']);
        $commissionPolicy->update(['disable_all_commissions' => true]);
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 100000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(), 'active_marker' => true,
        ]);
        $path = route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-13', 'venue_court_id' => $court->id,
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('step_minutes', 30)->assertJsonCount(48, 'slots')
            ->assertJsonPath('slots.0.price_minor', 237500)
            ->assertJsonPath('slots.1.status', 'unavailable')
            ->assertJsonPath('slots.1.selectable', false)
            ->assertJsonPath('slots.2.status', 'unavailable')
            ->assertJsonPath('slots.2.price_minor', null)
            ->assertJsonPath('occupancy_summary.kind', 'unavailable')
            ->assertJsonPath('occupancy_summary.percent', 3)
            ->assertJsonPath('slots.47.ends_at', '24:00');
        $summary = app(\App\Modules\Venue\Application\Services\VenueScheduleDayOccupancy::class)
            ->summaryForDays($venue, $court, [['date' => '2026-11-13']], 'Europe/Moscow');
        $this->assertSame(['kind' => 'unavailable', 'percentages' => ['2026-11-13' => 3]], $summary);

        // A manual overlay remains authoritative; raw Campus facts still refresh.
        \Illuminate\Support\Facades\DB::table('venue_court_manual_slot_prices')->insert([
            'venue_court_id' => $court->id, 'date' => '2026-11-13', 'starts_at' => '00:00:00',
            'whole_price_per_step_minor' => 300000, 'updated_by_user_id' => $actor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('slots.0.price_minor', 300000);
        $this->travel(1)->minutes();
        $report['observed_at'] = now()->toIso8601String();
        $report['days'][0]['slots'][0]['price_minor'] = 110000;
        $next = $recorder->record($source, $actor, $report);
        $importer->apply($source, $next, $actor);
        $this->getJson($path)->assertOk()->assertJsonPath('slots.0.price_minor', 300000);
        $this->assertSame(247500, $court->calendarSlotPrices()->whereDate('date', '2026-11-13')
            ->where('starts_at', '00:00:00')->value('whole_price_per_step_minor'));

        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        try {
            $importer->applyFromPublicSchedule($oldSource->fresh(), $old);
            $this->fail('A delayed refresh must not switch the active source.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Активный источник', $exception->getMessage());
        }
        $this->assertSame($next->id, app(AppliedImportedCourtAvailability::class)->activeFor($court)->snapshot->id);
        $oldSource = $oldSource->fresh();
        $restored = $recorder->record($oldSource, $actor, $this->report($oldSource));
        $importer->apply($oldSource, $restored, $actor);
        $this->assertSame('FindSport', app(AppliedImportedCourtAvailability::class)->activeFor($court)->snapshot->provider);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', ['venue_court_id' => $court->id, 'whole_price_per_step_minor' => 300000]);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_confirmed_external_claim_survives_source_changes_and_flags_discrepancies(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.conversations', true);
        config()->set('features.venue_rental.private_conversations', true);
        config()->set('features.venue_rental.portal', true);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $reviewer = $this->actor();
        $customer = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $customer->createProfile([]);
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update(['hoops_count' => 2, 'supports_halves' => true, 'allows_whole' => true, 'allows_halves' => true]);
        $source = $this->source($reviewer, $venue);
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $reviewer, [
            'is_enabled' => true, 'allows_whole' => true, 'allows_halves' => true,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180, 'time_step_minutes' => 30,
            'minimum_lead_time_minutes' => 0, 'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 50000, 'half_price_per_step_minor' => 25000,
            'hold_duration_minutes' => 30, 'requires_payment' => true, 'payment_window_minutes' => 30,
            'quote_validity_minutes' => 15, 'cancellation_before_minutes' => 1440,
        ]);
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $importer = app(ApplyFindSportSnapshotToNativeSchedule::class);
        $report = $this->report($source);
        $report['days'][1]['slots'][0]['status'] = 'booked';
        $report['days'][1]['slots'][1]['status'] = 'booked';
        $report['days'][1]['slots'][2]['status'] = 'booked';
        $report['days'][1]['slots'][3]['status'] = 'booked';
        $first = $recorder->record($source, $reviewer, $report);
        $importer->apply($source, $first, $reviewer);
        $this->travelTo($first->observed_at->addMinute());
        $claimUrl = route('venues.external-rental-claims.store', $venue);
        $payload = ['venue_court_id' => $court->id, 'starts_at' => '2026-11-14T07:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];
        $dayUrl = route('venues.schedule.day', ['venue' => $venue, 'venue_court_id' => $court->id, 'date' => '2026-11-14']);
        $this->actingAs($customer)->getJson($dayUrl)->assertOk()->assertJsonPath('slots.0.external_claim_allowed', true);
        $this->postJson($claimUrl, $payload)->assertCreated();
        $claim = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->sole();
        $review = route('account.external-rental-claims.review', $claim);
        $this->actingAs($reviewer)->postJson($review, ['version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'Checked external confirmation'])
            ->assertOk()->assertJsonPath('source_check_state', 'booked');
        $claim->refresh();
        $bookingId = $claim->record->booking->id;
        $this->assertSame($source->id, (int) $claim->source_id);
        $this->assertSame($first->id, (int) $claim->source_snapshot_id);
        $this->actingAs($customer)->postJson($claimUrl, [...$payload, 'starts_at' => '2026-11-14T08:00', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])->assertCreated();
        $pending = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->where('status', 'pending')->sole();

        $this->travel(1)->minutes();
        $next = $recorder->record($source, $reviewer, $this->report($source));
        $importer->apply($source, $next, $reviewer);
        $this->actingAs($reviewer)->postJson(route('account.external-rental-claims.review', $pending), [
            'version' => 1, 'decision' => 'confirm', 'verified' => true, 'reason' => 'No longer occupied',
        ])->assertConflict();
        $this->assertSame('pending', $pending->fresh()->status->value);
        $show = route('account.external-rental-claims.show', $claim);
        $this->actingAs($customer)->getJson($show)->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('source_check_state', 'discrepancy');
        $this->getJson($dayUrl)->assertOk()->assertJsonPath('slots.0.status', 'booked')->assertJsonPath('slots.0.selectable', false)
            ->assertJsonPath('slots.0.external_claim_allowed', false)->assertJsonMissingPath('source_check_state');
        $rows = $this->getJson(route('account.venue-bookings.index'))->assertOk()->json('external_claims.data');
        $this->assertSame('Занятость в источнике изменилась. Требуется сверка.', collect($rows)->firstWhere('id', $claim->public_id)['source_check_label']);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('venue_rental_invoices', 0);
        $this->assertSame($bookingId, $claim->fresh()->record->booking->id);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'title' => 'Сверка внешней аренды']);
        $importer->apply($source, $next, $reviewer);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('user_notifications')->where('user_id', $customer->id)->where('title', 'Сверка внешней аренды')->count());

        $this->travel(1)->minutes();
        $outside = $recorder->record($source, $reviewer, $this->report($source, '09:00', 30));
        $importer->apply($source, $outside, $reviewer);
        $this->getJson($show)->assertOk()->assertJsonPath('source_check_state', 'unknown');
        $this->assertSame($bookingId, $claim->fresh()->record->booking->id);

        $this->travel(1)->minutes();
        $report['observed_at'] = now()->toIso8601String();
        $restored = $recorder->record($source, $reviewer, $report);
        $importer->apply($source, $restored, $reviewer);
        $this->getJson($show)->assertOk()->assertJsonPath('source_check_state', 'booked');
        $this->assertDatabaseCount('venue_external_rental_records', 1);
        $this->assertDatabaseCount('venue_bookings', 1);
        $other = app(VenueIntegrationManager::class)->saveSource($source->integration, $reviewer, [
            'name' => 'Replacement test source', 'adapter_key' => 'api', 'external_id' => '4805',
            'endpoint_url' => 'https://findsport.ru/playground/4805', 'priority' => 200,
            'capabilities' => ['availability', 'pricing'], 'permission_status' => 'testing_only',
            'permission_reference' => 'Verified offline fixture', 'court_ids' => [$court->id], 'enabled' => false,
        ]);
        $this->travel(1)->minutes();
        $otherSnapshot = $recorder->record($other, $reviewer, $this->report($other));
        $importer->apply($other, $otherSnapshot, $reviewer);
        $this->getJson($show)->assertOk()->assertJsonPath('source_check_state', 'source_changed');
        $this->assertSame($source->id, (int) $claim->fresh()->source_id);
        $this->assertSame($bookingId, $claim->fresh()->record->booking->id);
        $this->assertDatabaseCount('venue_bookings', 1);
    }

    public function test_five_minute_snapshot_uses_configured_fifteen_minute_rental_grid(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue, '3435');
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 15, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 87500, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(),
            'active_marker' => true,
        ]);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)
            ->record($source, $actor, $this->report($source, '06:00', 216, '6235', 5));

        $this->assertSame(5, $snapshot->step_minutes);
        $this->assertSame(1512, $snapshot->slots()->count());
        $this->assertSame(5, $snapshot->slots()->firstOrFail()->price_unit_minutes);
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail()->fresh();
        $this->assertNull($court->time_step_minutes);
        $this->assertSame(15, $venue->activeBookingPolicy()->firstOrFail()->time_step_minutes);
        $this->assertSame(504, $court->calendarSlotPrices()->count());
        $this->assertSame(87500, $court->calendarSlotPrices()->whereDate('date', '2026-11-13')
            ->where('starts_at', '06:00:00')->value('whole_price_per_step_minor'));
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-13', 'venue_court_id' => $court->id,
        ]))->assertOk()->assertJsonPath('step_minutes', 15)->assertJsonCount(72, 'slots')
            ->assertJsonPath('slots.0.starts_at', '06:00')
            ->assertJsonPath('slots.0.status', 'booked')
            ->assertJsonPath('slots.1.starts_at', '06:15')
            ->assertJsonPath('slots.1.status', 'available')
            ->assertJsonPath('slots.1.price_minor', 87500)
            ->assertJsonPath('slots.71.ends_at', '24:00');
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_manual_snapshot_is_immutable_idempotent_and_keeps_provenance(): void
    {
        $actor = $this->actor();
        $venue = Venue::factory()->create();
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);

        $snapshot = $recorder->record($source, $actor, $report);
        // PostgreSQL timestamptz cannot infer that a bare wall-clock string
        // represents UTC. Persist the offset explicitly even when the DB's
        // session timezone is Europe/Moscow.
        $this->assertSame('Y-m-d H:i:sP', $snapshot->getDateFormat());
        $this->assertSame(
            CarbonImmutable::parse($report['observed_at'])->utc()->toIso8601String(),
            $snapshot->fresh()->observed_at->utc()->toIso8601String(),
        );
        $this->assertFalse($snapshot->fresh()->isStale(now()->addMinutes(1)));
        $this->assertTrue($snapshot->complete);
        $this->assertSame($source->id, $snapshot->venue_integration_source_id);
        $this->assertSame($venue->id, $snapshot->venue_id);
        $this->assertSame(900, $snapshot->freshness_ttl_seconds);
        $this->assertSame('findsport-readonly-v1', $snapshot->parser_version);
        $this->assertSame(238, $snapshot->slots()->count());
        $this->assertSame(1, $snapshot->slots()->where('status', 'booked')->count());

        $first = $snapshot->slots()->orderBy('starts_at')->firstOrFail();
        $this->assertSame('2026-11-13 04:00', $first->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame(162500, $first->price_minor);
        $this->assertFalse($snapshot->isStale($snapshot->observed_at->addMinutes(1)));

        $same = $recorder->record($source, $actor, $report);
        $this->assertSame($snapshot->id, $same->id);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertDatabaseCount('external_availability_slots', 238);
        $this->assertDatabaseCount('venue_integration_audit_events', 3);

        // Saving an external observation never mutates the court's configured tariff.
        $this->assertSame($venue->courts()->firstOrFail()->whole_price_per_step_minor,
            $venue->courts()->firstOrFail()->fresh()->whole_price_per_step_minor);
    }

    public function test_partial_snapshot_cannot_delete_previous_complete_observation(): void
    {
        $actor = $this->actor();
        $source = $this->source($actor, Venue::factory()->create());
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $original = $recorder->record($source, $actor, $this->report($source));

        $this->travel(2)->minutes();
        $partial = $this->report($source);
        $partial['days'][1]['complete'] = false;
        foreach ($partial['days'][1]['slots'] as &$slot) {
            $slot['status'] = 'unknown';
        }
        unset($slot);

        $saved = $recorder->record($source, $actor, $partial);
        $this->assertNotSame($original->id, $saved->id);
        $this->assertFalse($saved->complete);
        $this->assertSame(34, $saved->slots()->where('status', 'unknown')->count());
        $this->assertTrue($original->refresh()->complete);
        $this->assertSame(238, $original->slots()->count());
        $this->assertDatabaseCount('external_availability_snapshots', 2);
        $this->travel(20)->minutes();
        $this->assertTrue($original->refresh()->isStale($original->observed_at->addMinutes(20)));
    }

    public function test_invalid_report_is_rejected_without_overwriting_previous_state(): void
    {
        $actor = $this->actor();
        $source = $this->source($actor, Venue::factory()->create());
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $recorder->record($source, $actor, $this->report($source));

        $tampered = $this->report($source);
        $tampered['venue_court_id'] = 999;

        try {
            $recorder->record($source, $actor, $tampered);
            $this->fail('Wrong court mapping accepted');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('не соответствуют источнику', $exception->getMessage());
        }

        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertDatabaseCount('external_availability_slots', 238);
    }

    public function test_another_findsport_playground_can_save_and_apply_full_midnight_to_midnight_calendar(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue, '5768');
        $report = $this->report($source, '00:00', 48, '10997');
        // Full occupancy on the first date, mixed occupancy on the next.
        foreach ($report['days'][0]['slots'] as &$slot) {
            $slot['status'] = 'booked';
        }
        unset($slot);
        $report['days'][0]['counts'] = [
            'available' => 0, 'booked' => 48, 'unavailable' => 0, 'unknown' => 0,
        ];

        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)
            ->record($source, $actor, $report);

        $this->assertSame('5768', (string) $snapshot->source->external_id);
        $this->assertSame('10997', $snapshot->external_court_id);
        $this->assertTrue($snapshot->complete);
        $this->assertSame(336, $snapshot->slots()->count());
        $first = $snapshot->slots()->orderBy('starts_at')->firstOrFail();
        $this->assertSame('2026-11-12 21:00', $first->starts_at->utc()->format('Y-m-d H:i'));
        $last = $snapshot->slots()->orderByDesc('starts_at')->firstOrFail();
        $this->assertSame('00:00', $last->ends_at->setTimezone('Europe/Moscow')->format('H:i'));

        $applied = app(ApplyFindSportSnapshotToNativeSchedule::class)
            ->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail()->fresh();

        $this->assertSame($snapshot->id, $applied->external_availability_snapshot_id);
        $this->assertSame('00:00', $court->schedule->weekly_intervals[0]['starts_at']);
        $this->assertSame('23:59', $court->schedule->weekly_intervals[0]['ends_at']);
        $this->assertSame('00:00', substr(
            $venue->schedule()->firstOrFail()->intervals()->firstOrFail()->starts_at, 0, 5,
        ));
        $this->assertSame(336, $court->calendarSlotPrices()->count());
        $this->assertTrue(collect($court->schedule->exceptions)->contains(
            fn (array $row): bool => $row['date'] === '2026-11-13' && ($row['is_closed'] ?? false) === true,
        ));
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertSame(100, app(VenueScheduleDayOccupancy::class)->forDays(
            $venue, $court, [['date' => '2026-11-13', 'intervals' => []]], 'Europe/Moscow',
        )['2026-11-13']);

        // With the refresh switch off this endpoint uses only the applied
        // snapshot and shows all 48 cells, including the booked night.
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-13', 'venue_court_id' => $court->id,
        ]))->assertOk()
            ->assertJsonCount(48, 'slots')
            ->assertJsonPath('slots.0.starts_at', '00:00')
            ->assertJsonPath('slots.0.status', 'booked')
            ->assertJsonPath('slots.47.starts_at', '23:30')
            ->assertJsonPath('slots.47.status', 'booked');

        // The following day's final FindSport cell is available up to actual
        // midnight. Imported native hours use 23:59 as an HTML-time sentinel.
        // That sentinel must not discard the 23:30–00:00 cell.
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-14', 'venue_court_id' => $court->id,
        ]))->assertOk()
            ->assertJsonCount(48, 'slots')
            ->assertJsonPath('slots.46.status', 'available')
            ->assertJsonPath('slots.47.starts_at', '23:30')
            ->assertJsonPath('slots.47.ends_at', '24:00')
            ->assertJsonPath('slots.47.status', 'available');

        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'venue_court_id' => $court->id,
            'date' => '2026-11-14', 'search_until' => '2026-11-14',
            'search_from_time' => '23:00', 'search_to_time' => '23:59',
        ]))->assertOk()->assertJsonCount(1, 'days')->assertJsonCount(2, 'days.0.slots')
            ->assertJsonPath('days.0.slots.1.starts_at', '23:30')
            ->assertJsonPath('days.0.slots.1.ends_at', '24:00')
            ->assertJsonMissingPath('days.0.slots.1.booking_group');
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'venue_court_id' => $court->id,
            'date' => '2026-11-13', 'search_until' => '2026-11-14',
            'search_from_time' => '23:30', 'search_to_time' => '00:30',
        ]))->assertOk()->assertJsonCount(2, 'days')
            ->assertJsonCount(1, 'days.0.slots')->assertJsonCount(1, 'days.1.slots');

        $again = app(ApplyFindSportSnapshotToNativeSchedule::class)
            ->apply($source, $snapshot, $actor);
        $this->assertSame($applied->id, $again->id);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertDatabaseCount('external_availability_slots', 336);
    }

    public function test_findsport_rental_can_end_exactly_at_midnight_and_create_a_request(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('features.venue_rental.rental_flow', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail()->fresh();
        app(PublishVenueBookingPolicyHandler::class)->handle($venue, $actor, [
            'is_enabled' => true,
            'allows_whole' => true,
            'allows_halves' => false,
            'minimum_duration_minutes' => 60,
            'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30,
            'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90,
            'currency' => 'RUB',
            'whole_price_per_step_minor' => 50000,
            'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30,
            'requires_payment' => true,
            'payment_window_minutes' => 30,
            'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 1440,
        ]);
        // Anchor the test clock to the immutable observation; never bypass
        // the real 15-minute freshness guard for the imported schedule.
        $this->travelTo($snapshot->observed_at->addMinute());
        $this->assertFalse($snapshot->isStale());
        $start = CarbonImmutable::parse('2026-11-14 23:00:00', 'Europe/Moscow');
        $end = $start->addHour();

        // Creation of ordinary events still uses the existing no-cross-day rule.
        try {
            app(VenueEventAvailability::class)->assertAvailable($venue, $start, $end, court: $court);
            $this->fail('An event unexpectedly accepted a next-day end.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('мероприятие должно завершаться', $exception->getMessage());
        }

        $quotes = app(QuoteVenueBookingHandler::class);
        $quote = $quotes->handle($venue, $start, 60, VenueBookingScopeEnum::WHOLE, $actor, $court);
        $this->assertSame('2026-11-15 00:00', $quote->endsAt->setTimezone('Europe/Moscow')->format('Y-m-d H:i'));
        $this->getJson(route('venues.rental.quote.status', [
            'venue' => $venue->id, 'quote_id' => $quote->publicId,
        ]))->assertOk()->assertJsonPath('available', true);
        $booking = app(RequestVenueBookingHandler::class)->handle(
            app(CurrentActorResolver::class)->resolve($actor, null), $quote->publicId,
        );
        $this->assertSame('2026-11-15 00:00', $booking->ends_at->setTimezone('Europe/Moscow')->format('Y-m-d H:i'));
        $this->assertDatabaseCount('venue_bookings', 1);

        // Thirty minutes cannot bypass the imported one-hour minimum.
        try {
            $quotes->handle($venue, $start->addMinutes(30), 30, VenueBookingScopeEnum::WHOLE, $actor, $court);
            $this->fail('Minimum duration must remain enforced.');
        } catch (VenueBookingPolicyException $exception) {
            $this->assertStringContainsString('Длительность не соответствует', $exception->getMessage());
        }
        // 23:30 + 60 really runs into the next day and remains forbidden.
        try {
            $quotes->handle($venue, $start->addMinutes(30), 60, VenueBookingScopeEnum::WHOLE, $actor, $court);
            $this->fail('An overnight rental unexpectedly passed the midnight guard.');
        } catch (VenueBookingPolicyException $exception) {
            $this->assertStringContainsString('не позднее 00:00', $exception->getMessage());
        }
    }

    public function test_full_day_snapshot_rejects_missing_interval_and_never_applies_it(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create();
        $source = $this->source($actor, $venue, '5768');
        $report = $this->report($source, '00:00', 48, '10997');
        array_splice($report['days'][2]['slots'], 20, 1);
        $report['days'][2]['slot_count'] = 47;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('непоследовательная');
        app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $report);
    }

    public function test_native_import_overwrites_hours_prices_and_occupation_without_fake_bookings(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );

        $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail()->fresh();

        $this->assertSame($snapshot->id, $import->external_availability_snapshot_id);
        $this->assertSame($court->id, $import->venue_court_id);
        $this->assertSame(30, $court->time_step_minutes);
        $this->assertSame(60, $court->minimum_duration_minutes);
        $this->assertSame(7, $venue->schedule()->firstOrFail()->intervals()->count());
        $this->assertCount(7, $court->schedule->weekly_intervals);
        $this->assertSame('07:00', $court->schedule->weekly_intervals[0]['starts_at']);
        $this->assertSame('23:59', $court->schedule->weekly_intervals[0]['ends_at']);
        $this->assertSame(238, $court->calendarSlotPrices()->count());
        // A 07:00–midnight FindSport schedule must also expose its last cell.
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-14', 'venue_court_id' => $court->id,
        ]))->assertOk()
            ->assertJsonCount(34, 'slots')
            ->assertJsonPath('slots.33.starts_at', '23:30')
            ->assertJsonPath('slots.33.ends_at', '24:00')
            ->assertJsonPath('slots.33.status', 'available');
        $this->assertSame(162500, $court->calendarSlotPrices()
            ->whereDate('date', '2026-11-13')->where('starts_at', '07:00:00')
            ->value('whole_price_per_step_minor'));
        $exceptions = collect($court->schedule->exceptions)
            ->where('date', '2026-11-13')->values()->all();
        $this->assertCount(2, $exceptions);
        $this->assertSame('08:00', $exceptions[0]['ends_at']);
        $this->assertSame('08:30', $exceptions[1]['starts_at']);
        $this->assertDatabaseCount('venue_bookings', 0);

        // 1 booked of 34 known 30-minute slots = 3%. Full free is 0%,
        // while an out-of-coverage day must not masquerade as free.
        $percentages = app(VenueScheduleDayOccupancy::class)->forDays(
            $venue, $court, [
                ['date' => '2026-11-13', 'intervals' => []],
                ['date' => '2026-11-14', 'intervals' => []],
                ['date' => '2026-11-20', 'intervals' => []],
            ], 'Europe/Moscow',
        );
        $this->assertSame(3, $percentages['2026-11-13']);
        $this->assertSame(0, $percentages['2026-11-14']);
        $this->assertNull($percentages['2026-11-20']);

        $projection = app(GetVenueAvailability::class)->handle(
            $venue, CarbonImmutable::parse('2026-11-13 07:00', 'Europe/Moscow')->utc(),
            CarbonImmutable::parse('2026-11-13 10:00', 'Europe/Moscow')->utc(), $court,
        );
        $this->assertSame($snapshot->id, $projection['external_snapshot_id']);
        $this->assertCount(1, $projection['busy']);
        $this->assertSame('findsport', $projection['busy'][0]['source']);

        $guard = app(AppliedImportedCourtAvailability::class);
        $guard->assertAvailable($court,
            CarbonImmutable::parse('2026-11-13 09:00', 'Europe/Moscow'),
            CarbonImmutable::parse('2026-11-13 10:00', 'Europe/Moscow'),
            $snapshot->observed_at->addMinutes(1));
        try {
            $guard->assertAvailable($court,
                CarbonImmutable::parse('2026-11-13 08:00', 'Europe/Moscow'),
                CarbonImmutable::parse('2026-11-13 09:00', 'Europe/Moscow'),
                $snapshot->observed_at->addMinutes(1));
            $this->fail('Occupied interval was treated as free.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('занято или недоступно', $exception->getMessage());
        }

        $same = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $this->assertSame($import->id, $same->id);
        $this->assertDatabaseCount('venue_court_external_schedule_imports', 1);
        $this->assertSame(238, $court->calendarSlotPrices()->count());
    }

    public function test_event_availability_distinguishes_imported_occupancy_from_opening_hours(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        $report['days'][1]['slots'][2]['status'] = 'booked';
        $report['days'][1]['slots'][3]['status'] = 'booked';
        $report['days'][1]['counts']['available'] -= 2;
        $report['days'][1]['counts']['booked'] += 2;
        foreach ($report['days'][2]['slots'] as &$slot) {
            $slot['status'] = 'booked';
        }
        unset($slot);
        $report['days'][2]['counts']['booked'] = $report['days'][2]['slot_count'];
        $report['days'][2]['counts']['available'] = 0;
        $report['days'][3]['slots'][2]['status'] = 'unavailable';
        $report['days'][3]['counts']['unavailable'] = 1;
        $report['days'][3]['counts']['available']--;
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $report);
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $this->travelTo($snapshot->observed_at->addMinute());

        $assertInterval = function (string $start, int $minutes, ?string $error = null) use ($venue): void {
            $freshVenue = $venue->fresh();
            $court = $freshVenue->courts()->firstOrFail();
            $startsAt = CarbonImmutable::parse($start, 'Europe/Moscow');
            try {
                app(VenueEventAvailability::class)->assertAvailable(
                    $freshVenue, $startsAt, $startsAt->addMinutes($minutes), court: $court,
                );
                $this->assertNull($error, 'Expected availability rejection.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame($error, $exception->getMessage());
            }
        };

        $assertInterval('2026-11-14 08:00', 60, 'Выбранное время уже занято.');
        $assertInterval('2026-11-14 08:30', 60, 'Выбранное время уже занято частично.');
        $assertInterval('2026-11-15 10:00', 60, 'Выбранное время уже занято.');
        $assertInterval('2026-11-16 08:00', 60, 'Выбранное время недоступно по расписанию FindSport.');
        $assertInterval('2026-11-14 06:00', 60, 'Выбранное время не входит в часы работы площадки.');
        $assertInterval('2026-11-14 09:00', 60);

        // An explicit parent closure still takes precedence.
        $venue->schedule()->firstOrFail()->exceptions()->create([
            'date' => '2026-11-15', 'is_closed' => true,
        ]);
        $assertInterval('2026-11-15 10:00', 60, 'В выбранную дату площадка закрыта.');

        $this->travelTo($snapshot->observed_at->addHours(2));
        $assertInterval('2026-11-14 08:00', 60, 'Требуется обновление расписания');
    }

    public function test_schedule_studio_inquiry_outside_source_coverage_is_not_a_booking(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('features.venue_rental.rental_flow', true);
        config()->set('features.venue_rental.conversations', true);
        $manager = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($manager, $venue);
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 500, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $manager->id, 'published_at' => now(),
            'active_marker' => true,
        ]);
        $report = $this->report($source);
        $report['days'][1]['slots'][2]['status'] = 'booked';
        $report['days'][1]['counts']['available']--;
        $report['days'][1]['counts']['booked']++;
        $report['days'][1]['slots'][4]['status'] = 'unavailable';
        $report['days'][1]['counts']['available']--;
        $report['days'][1]['counts']['unavailable']++;
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $manager, $report);
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $manager);
        $court = $venue->fresh()->courts()->firstOrFail();
        $customer = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($customer);
        $day = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court, '2026-11-20');
        $unknown = collect($day['slots'])->firstWhere('starts_at', '12:00');
        $this->assertSame('unknown', $unknown['status']);
        $this->assertTrue($unknown['inquiry_allowed']);
        $this->assertFalse($unknown['selectable']);
        $knownDay = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court, '2026-11-14');
        $blocked = collect($knownDay['slots'])->firstWhere('starts_at', '09:00');
        $this->assertSame('unavailable', $blocked['status']);
        $this->assertFalse($blocked['inquiry_allowed']);
        $url = route('venues.pre-requests.store', $venue->id);
        $payload = ['venue_court_id' => $court->id, 'starts_at' => '2026-11-20T12:00:00+03:00',
            'duration_minutes' => 60, 'scope' => 'whole', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid()];
        $response = $this->postJson($url, $payload);
        $response->assertCreated();
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->postJson($url, [...$payload, 'starts_at' => '2026-11-14T08:00:00+03:00',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid()])->assertConflict();
        $this->assertDatabaseCount('venue_rental_pre_requests', 1);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $start = CarbonImmutable::parse('2026-11-20 12:00', 'Europe/Moscow');
        $this->expectException(\InvalidArgumentException::class);
        app(VenueEventAvailability::class)->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court);
    }

    public function test_day_occupancy_bar_becomes_fully_red_when_all_slots_are_booked(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        foreach ($report['days'][0]['slots'] as &$slot) {
            $slot['status'] = 'booked';
        }
        unset($slot);

        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)
            ->record($source, $actor, $report);
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);

        $summary = app(VenueScheduleDayOccupancy::class)->forDays(
            $venue, $venue->courts()->firstOrFail(),
            [['date' => '2026-11-13', 'intervals' => []]], 'Europe/Moscow',
        );

        $this->assertSame(100, $summary['2026-11-13']);

        // Fully booked is not closed. Only the informational hours projection
        // ignores the exactly matched imported free-run exception.
        $court = $venue->courts()->firstOrFail();
        $handler = app(\App\Modules\Venue\Application\UseCases\ShowVenueHandler::class);
        $details = $handler->handle($venue->routeIdentifier(), null);
        $this->assertTrue($details->courts[0]['isOpenNow']);
        $this->assertSame([['startsAt' => '07:00', 'endsAt' => '23:59']], $details->courtSchedules[0]['days'][0]['intervals']);
        $this->assertFalse($details->courtSchedules[0]['days'][0]['isClosed']);
        $this->assertSame(100, $details->courtSchedules[0]['days'][0]['occupancyPercent']);

        // The authoritative rental path still sees the booked day.
        $this->assertTrue(app(\App\Modules\Venue\Application\Services\EffectiveVenueHours::class)
            ->intervals($venue->fresh(), $court, CarbonImmutable::now('Europe/Moscow'))->isEmpty());

        // A separately changed exception must not be hidden by the projection.
        $exceptions = collect($court->schedule->exceptions)->reject(fn ($row) => $row['date'] === '2026-11-13')->values()->all();
        $exceptions[] = ['date' => '2026-11-13', 'is_closed' => false, 'starts_at' => '18:30', 'ends_at' => '19:00'];
        $court->schedule()->update(['exceptions' => $exceptions]);
        $changed = $handler->handle($venue->routeIdentifier(), null);
        $this->assertFalse($changed->courts[0]['isOpenNow']);
        $this->assertSame([['startsAt' => '18:30', 'endsAt' => '19:00']], $changed->courtSchedules[0]['days'][0]['intervals']);

    }

    public function test_native_import_rejects_partial_and_does_not_change_court(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create();
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        $report['days'][1]['complete'] = false;
        foreach ($report['days'][1]['slots'] as &$slot) {
            $slot['status'] = 'unknown';
        }
        unset($slot);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $report);

        try {
            app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
            $this->fail('Incomplete snapshot was applied');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('неполный', $exception->getMessage());
        }

        $this->assertDatabaseCount('venue_court_external_schedule_imports', 0);
        $this->assertDatabaseCount('venue_court_calendar_slot_prices', 0);
    }

    public function test_native_import_is_disabled_outside_staging(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', false);
        $actor = $this->actor();
        $source = $this->source($actor, Venue::factory()->create());
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('отключено конфигурацией сервера');
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
    }

    public function test_public_day_modal_reads_applied_native_schedule_and_reuses_recent_snapshot(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        // The HTTP response must not issue an external request in tests.
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('features.venue_rental.rental_flow', false);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        $court = $venue->courts()->firstOrFail();
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);

        $path = route('venues.schedule.day', ['venue' => $venue->id,
            'date' => '2026-11-13', 'venue_court_id' => $court->id]);

        $this->getJson($path)->assertOk()
            ->assertJsonPath('date', '2026-11-13')
            ->assertJsonPath('step_minutes', 30)
            ->assertJsonPath('minimum_minutes', 60)
            ->assertJsonPath('refresh_interval_seconds', 300)
            ->assertJsonPath('refresh_state', 'disabled')
            ->assertJsonPath('booking_enabled', false)
            ->assertJsonPath('slots.0.starts_at', '07:00')
            ->assertJsonPath('slots.0.status', 'available')
            ->assertJsonPath('slots.0.price_minor', 162500)
            ->assertJsonPath('slots.2.status', 'booked')
            ->assertJsonPath('slots.2.selectable', false)
            ->assertJsonCount(34, 'slots');

        $this->getJson($path)->assertOk()
            ->assertJsonPath('refresh_state', 'disabled');
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertDatabaseCount('venue_court_external_schedule_imports', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_schedule_studio_reads_external_coverage_without_refresh_or_assuming_unknown_is_free(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $contract = \App\Modules\Contract\Domain\Models\Contract::query()->create([
            'family' => \App\Modules\Contract\Domain\Enums\ContractFamilyEnum::MEMBERSHIP,
            'name' => 'Integration schedule manager',
            'status' => \App\Modules\Contract\Domain\Enums\ContractStatusEnum::ACTIVE,
            'assigner' => \App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum::OTHER->value,
            'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id, 'user_id' => $actor->id,
            'access_level' => \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->value,
        ]);
        $contract->permissions()->createMany(array_map(fn ($permission) => ['permission' => $permission->value],
            \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->defaultPermissions()));

        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $this->report($source));
        $court = $venue->courts()->firstOrFail();
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $url = route('account.venues.schedule-studio.read', ['venue' => $venue->id, 'court_id' => $court->id,
            'from' => '2026-11-13', 'to' => '2026-11-20']);
        $read = $this->actingAs($actor)->getJson($url)->assertOk()
            ->assertJsonPath('integration.provider', 'FindSport')
            ->assertJsonPath('integration.last_date', '2026-11-19')
            ->assertJsonPath('days.0.slots.14.external_status', 'available')
            ->assertJsonPath('days.0.slots.16.status', 'booked')
            ->assertJsonPath('days.0.slots.16.protected', true)
            ->assertJsonPath('days.7.slots.14.status', 'unknown')
            ->assertJsonPath('days.7.slots.14.protected', true);
        $read->assertJsonPath('permissions.hours', true)->assertJsonPath('permissions.occupancy', false)
            ->assertJsonPath('days.0.slots.14.occupancy_editable', false)
            ->assertJsonPath('days.7.slots.14.occupancy_editable', false);
        $this->postJson(route('account.venues.schedule-studio.occupancy', $venue->id), [
            'court_id' => $court->id, 'from' => '2026-11-13', 'to' => '2026-11-20',
            'version' => $read->json('version'), 'operation' => 'available',
            'slots' => [['date' => '2026-11-20', 'start' => 420]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('venue_manual_occupancy', 0);
        $this->travel(20)->minutes();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('integration.stale', true)
            ->assertJsonPath('days.0.slots.14.status', 'unknown')
            ->assertJsonPath('days.0.slots.14.protected', true);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
    }

    public function test_schedule_studio_scoped_apply_preserves_neighbor_and_global_freshness(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('features.venue_rental.rental_flow', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $contract = \App\Modules\Contract\Domain\Models\Contract::query()->create([
            'family' => \App\Modules\Contract\Domain\Enums\ContractFamilyEnum::MEMBERSHIP,
            'name' => 'Integration schedule manager',
            'status' => \App\Modules\Contract\Domain\Enums\ContractStatusEnum::ACTIVE,
            'assigner' => \App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum::OTHER->value,
            'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id, 'user_id' => $actor->id,
            'access_level' => \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->value,
        ]);
        $contract->permissions()->createMany(array_map(fn ($permission) => ['permission' => $permission->value],
            \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->defaultPermissions()));
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 100000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(), 'active_marker' => true,
        ]);
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $report);
        $court = $venue->courts()->firstOrFail();
        $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $this->travel(1)->minutes();
        $report = $this->report($source);
        $report['days'][1]['slots'][0]['status'] = 'booked';
        $report['days'][1]['slots'][0]['price_minor'] = 175000;
        $report['days'][1]['slots'][1]['price_minor'] = 190000;
        $report['days'][1]['counts']['available']--;
        $report['days'][1]['counts']['booked']++;
        $cacheKey = 'venue-integration:findsport:preview:'.$source->id.':2026-11-13';
        Cache::put($cacheKey, $report, now()->addMinute());
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $preview = route('account.venues.schedule-studio.integration-preview', $venue->id);
        $apply = route('account.venues.schedule-studio.integration-apply', $venue->id);
        $payload = ['court_id' => $court->id, 'scope' => 'cell', 'date' => '2026-11-14', 'start' => 420];
        $this->actingAs($actor);
        $backofficePreview = route('backoffice.venues.schedule-studio.integration-preview', $venue->id);
        $backofficeApply = route('backoffice.venues.schedule-studio.integration-apply', $venue->id);
        $staff = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED,
            'system_role' => UserSystemRoleEnum::ADMIN]);
        foreach ([\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_ACCESS,
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_MANAGE] as $permission) {
            $staff->operationalPermissions()->updateOrCreate(['permission' => $permission->value], ['is_allowed' => true]);
        }
        $this->actingAs($staff)->postJson($backofficePreview, $payload)->assertForbidden();
        $execute = \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE;
        $staff->operationalPermissions()->updateOrCreate(['permission' => $execute->value], ['is_allowed' => true]);
        $this->postJson($preview, $payload)->assertForbidden();
        $staffToken = $this->postJson($backofficePreview, $payload)->assertOk()
            ->assertJsonPath('apply_supported', true)->json('preview_token');
        $staff->operationalPermissions()->where('permission', $execute->value)->update(['is_allowed' => false]);
        $this->postJson($backofficeApply, ['court_id' => $court->id, 'preview_token' => $staffToken])->assertForbidden();
        $this->actingAs($actor);
        $token = $this->postJson($preview, $payload)->assertOk()->assertJsonPath('apply_supported', true)
            ->assertJsonPath('eligible_count', 1)->json('preview_token');
        $this->assertNotNull($token);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->actingAs(User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]))
            ->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertForbidden();
        $this->actingAs($actor);
        $manual = app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class);
        $manual->write($court, [['date' => '2026-11-14', 'start' => 420, 'end' => 450]], 'unknown', $actor->id);
        $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertConflict();
        $manual->write($court, [['date' => '2026-11-14', 'start' => 420, 'end' => 450]], 'clear', $actor->id);
        $token = $this->postJson($preview, $payload)->assertOk()->assertJsonPath('apply_supported', true)->json('preview_token');
        $this->postJson($backofficeApply, ['court_id' => $court->id, 'preview_token' => $token])->assertForbidden();
        $token = $this->postJson($backofficePreview, $payload)->assertOk()->assertJsonPath('apply_supported', true)->json('preview_token');
        $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertForbidden();
        $id = $this->postJson($backofficeApply, ['court_id' => $court->id, 'preview_token' => $token])->assertOk()
            ->assertJsonPath('changed', 1)->json('snapshot_id');
        $this->postJson($backofficeApply, ['court_id' => $court->id, 'preview_token' => $token])->assertConflict();
        $next = ExternalAvailabilitySnapshot::query()->findOrFail($id);
        $this->assertSame($snapshot->observed_at->getTimestamp(), $next->observed_at->getTimestamp());
        $this->assertCount(1, $next->diagnostic['scoped_observations']);
        foreach ([$snapshot, $next] as $notFull) {
            try {
                app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $notFull, $actor);
                $this->fail('Older or composite snapshot cannot replace current scoped import.');
            } catch (RuntimeException $exception) {
                $this->assertTrue(str_contains($exception->getMessage(), 'старше') || str_contains($exception->getMessage(), 'Составной'));
            }
        }

        $this->assertSame($next->id, $import->fresh()->external_availability_snapshot_id);
        $this->assertDatabaseCount('external_availability_snapshots', 2);
        $day = fn () => collect(app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), '2026-11-14')['slots'])->keyBy('starts_at');
        $this->assertSame('booked', $day()['07:00']['status']);
        $this->assertSame('available', $day()['07:30']['status']);
        $this->assertSame(162500, $day()['07:30']['price_minor']);
        $this->assertDatabaseHas('venue_court_calendar_slot_prices', ['venue_court_id' => $court->id, 'date' => '2026-11-14', 'starts_at' => '07:00:00', 'whole_price_per_step_minor' => 175000]);
        $start = CarbonImmutable::parse('2026-11-14 07:00', 'Europe/Moscow');
        try {
            app(VenueEventAvailability::class)->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
            $this->fail('Scoped booked must block real rental.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('занято', $exception->getMessage());
        }
        // Reopening the exact same cell still does not refresh its neighbor.
        $this->travel(1)->minutes();
        $report = $this->report($source);
        $report['days'][1]['slots'][0]['price_minor'] = 180000;
        Cache::put($cacheKey, $report, now()->addMinute());
        $token = $this->postJson($preview, $payload)->assertOk()->assertJsonPath('apply_supported', true)->json('preview_token');
        $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertOk();
        $this->assertSame('available', $day()['07:00']['status']);
        $this->assertSame(180000, $day()['07:00']['price_minor']);
        $this->assertSame(162500, $day()['07:30']['price_minor']);
        app(VenueEventAvailability::class)->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseHas('venue_integration_audit_events', ['action' => 'source.scoped_snapshot_applied']);
        $this->travel(20)->minutes();
        $report = $this->report($source);
        $report['days'][1]['slots'][0]['price_minor'] = 185000;
        Cache::put($cacheKey, $report, now()->addMinute());
        $token = $this->postJson($preview, $payload)->assertOk()->assertJsonPath('apply_supported', true)
            ->assertJsonPath('rows.0.refresh_needed', true)->json('preview_token');
        $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertOk();
        $dayData = $day();
        $this->assertFalse($dayData['07:00']['stale']);
        $this->assertTrue($dayData['07:00']['selectable']);
        $this->assertTrue($dayData['07:30']['stale']);
        $this->assertFalse($dayData['07:30']['selectable']);
        $this->assertTrue($dayData['07:30']['inquiry_allowed']);
        $availability = app(VenueEventAvailability::class);
        $availability->assertAvailable($venue->fresh(), $start, $start->addMinutes(30), court: $court->fresh());
        try {
            $availability->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
            $this->fail('A fresh cell cannot refresh its neighbor.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('обновление', $exception->getMessage());
        }
        $quotes = app(\App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler::class);
        $scope = \App\Modules\Event\Domain\Enums\VenueBookingScopeEnum::WHOLE;
        try {
            $quotes->preview($venue->fresh(), $start, 60, $scope, court: $court->fresh());
            $this->fail('A quote must not accept a partly stale range.');
        } catch (\App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException $exception) {
            $this->assertStringContainsString('обновление', $exception->getMessage());
        }
        // Confirm unchanged neighboring source value independently.
        $payload['start'] = 450;
        $token = $this->postJson($preview, $payload)->assertOk()->assertJsonPath('rows.0.changed', false)
            ->assertJsonPath('rows.0.refresh_needed', true)->assertJsonPath('apply_supported', true)->json('preview_token');
        $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])->assertOk();
        $availability->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
        $this->assertTrue($day()['08:00']['stale']);
        $this->assertFalse($day()['07:30']['stale']);
        $this->assertDatabaseCount('external_availability_snapshots', 5);
        $price = $quotes->preview($venue->fresh(), $start, 60, $scope, court: $court->fresh());
        $this->assertSame(347500, $price['amount_minor']);
        $this->assertDatabaseCount('venue_booking_quotes', 0);


    }

    public function test_campus_scoped_update_preserves_neighbor_and_full_snapshot_clock(): void
    {
        config()->set('venue_integrations.apply_campus_native_enabled', true);
        config()->set('venue_integrations.campus_preview_enabled', true);
        config()->set('venue_integrations.apply_findsport_native_enabled', false);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $oldSource = $this->source($actor, $venue, '4805', true);
        $court = $venue->courts()->firstOrFail();
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 100000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(), 'active_marker' => true,
        ]);
        $source = app(VenueIntegrationManager::class)->saveSource($oldSource->integration, $actor, [
            'name' => 'Campus', 'adapter_key' => 'campus', 'external_id' => '69',
            'endpoint_url' => 'https://sportcampus.ru/molnia_1_booking',
            'priority' => 100, 'capabilities' => ['availability', 'pricing'],
            'permission_status' => 'testing_only', 'permission_reference' => 'Offline fixture',
            'court_ids' => [$court->id], 'enabled' => false,
        ]);
        $report = $this->report($source, '00:00', 96, '69', 15);
        $report['provider'] = 'Campus';
        $report['days'][0]['slots'][2]['status'] = 'unavailable';
        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $importer = app(ApplyFindSportSnapshotToNativeSchedule::class);
        $snapshot = $recorder->record($source, $actor, $report);
        $import = $importer->apply($source, $snapshot, $actor);
        $this->travel(1)->minutes();
        $report['observed_at'] = now()->toIso8601String();
        $report['days'][1]['slots'][48]['price_minor'] = 100000;
        $report['days'][1]['slots'][49]['price_minor'] = 137500;
        $report['days'][1]['slots'][49]['status'] = 'unavailable';
        $report['days'][1]['slots'][50]['price_minor'] = 50000;
        $identity = hash('sha256', implode('|', [$source->id, $source->version,
            $source->endpoint_url, $source->external_id, '2026-11-13']));
        Cache::put('venue-integration:campus:preview:'.$identity, $report, now()->addMinute());
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $preview = route('backoffice.venues.schedule-studio.integration-preview', $venue->id);
        $apply = route('backoffice.venues.schedule-studio.integration-apply', $venue->id);
        $payload = ['court_id' => $court->id, 'scope' => 'cell', 'date' => '2026-11-14', 'start' => 720];
        $token = $this->actingAs($actor)->postJson($preview, $payload)->assertOk()
            ->assertJsonPath('provider', 'Campus')->assertJsonPath('apply_supported', true)
            ->assertJsonPath('eligible_count', 1)->json('preview_token');
        $id = $this->postJson($apply, ['court_id' => $court->id, 'preview_token' => $token])
            ->assertOk()->assertJsonPath('changed', 1)->json('snapshot_id');
        $next = ExternalAvailabilitySnapshot::query()->findOrFail($id);
        $this->assertSame('campus-scoped-v1', $next->parser_version);
        $this->assertSame($snapshot->observed_at->getTimestamp(), $next->observed_at->getTimestamp());
        $this->assertCount(2, $next->diagnostic['scoped_observations']);
        $this->assertSame($next->id, $import->fresh()->external_availability_snapshot_id);
        $day = collect(app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), '2026-11-14')['slots'])->keyBy('starts_at');
        $this->assertSame('unavailable', $day['12:00']['status']);
        $this->assertSame(237500, $day['12:00']['price_minor']);
        $this->assertSame(325000, $day['12:30']['price_minor']);
        try {
            $importer->apply($source, $next, $actor);
            $this->fail('A composite cannot become a full import.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Составной', $exception->getMessage());
        }
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_schedule_studio_integration_preview_is_scoped_and_never_imports(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $contract = \App\Modules\Contract\Domain\Models\Contract::query()->create([
            'family' => \App\Modules\Contract\Domain\Enums\ContractFamilyEnum::MEMBERSHIP,
            'name' => 'Integration schedule manager',
            'status' => \App\Modules\Contract\Domain\Enums\ContractStatusEnum::ACTIVE,
            'assigner' => \App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum::OTHER->value,
            'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id, 'user_id' => $actor->id,
            'access_level' => \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->value,
        ]);
        $contract->permissions()->createMany(array_map(fn ($permission) => ['permission' => $permission->value],
            \App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum::OWNER->defaultPermissions()));
        $source = $this->source($actor, $venue);
        $report = $this->report($source);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $report);
        $court = $venue->courts()->firstOrFail();
        $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $read = route('account.venues.schedule-studio.read', ['venue' => $venue->id, 'court_id' => $court->id,
            'from' => '2026-11-13', 'to' => '2026-11-19']);
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($court,
            [['date' => '2026-11-13', 'start' => 420, 'end' => 450]], 'unknown', $actor->id);
        $initial = $this->actingAs($actor)->getJson($read)->assertOk()->assertJsonPath('integration_preview_allowed', true)->json();
        $report['days'][0]['slots'][0]['status'] = 'booked';
        $report['days'][0]['slots'][0]['price_minor'] = 175000;
        $report['days'][0]['counts']['available']--;
        $report['days'][0]['counts']['booked']++;
        $cacheKey = 'venue-integration:findsport:preview:'.$source->id.':2026-11-13';
        Cache::put($cacheKey, $report, now()->addMinute());
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $url = route('account.venues.schedule-studio.integration-preview', $venue->id);
        $payload = ['court_id' => $court->id, 'scope' => 'cell', 'date' => '2026-11-13', 'start' => 420];
        $this->postJson($url, $payload)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.previous_source.status', 'available')
            ->assertJsonPath('rows.0.incoming.status', 'booked')
            ->assertJsonPath('rows.0.incoming.price_minor', 175000)
            ->assertJsonPath('rows.0.changed', true)->assertJsonPath('rows.0.protected', true)
            ->assertJsonPath('rows.0.protection', 'manual')->assertJsonPath('apply_supported', false);
        $this->postJson($url, [...$payload, 'scope' => 'day'])->assertOk()->assertJsonCount(48, 'rows');
        $this->postJson($url, [...$payload, 'scope' => 'coverage'])->assertOk()->assertJsonCount(336, 'rows');
        $this->postJson($url, [...$payload, 'date' => '2026-11-20'])->assertOk()
            ->assertJsonPath('rows.0.incoming.status', 'unknown')->assertJsonPath('rows.0.incoming.price_minor', null);
        $this->postJson($url, [...$payload, 'start' => 421])->assertUnprocessable();
        $this->assertSame($initial['version'], $this->getJson($read)->assertOk()->json('version'));
        $this->assertDatabaseHas('venue_manual_occupancy', ['venue_court_id' => $court->id, 'start_minute' => 420, 'status' => 'unknown']);
        $this->assertDatabaseCount('venue_manual_occupancy', 1);
        $this->assertSame($snapshot->id, $import->fresh()->external_availability_snapshot_id);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->actingAs(User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]))
            ->postJson($url, $payload)->assertForbidden();
        $this->actingAs($actor);
        $report['venue_court_id'] = $court->id + 9999;
        Cache::put($cacheKey, $report, now()->addMinute());
        $this->postJson($url, $payload)->assertStatus(503);
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        $this->assertSame($snapshot->id, $import->fresh()->external_availability_snapshot_id);
    }

    public function test_public_calendar_batch_reuses_tariff_inputs_and_matches_single_days(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('features.venue_rental.rental_flow', false);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source, slotsPerDay: 204, sourceStep: 5),
        );
        $court = $venue->courts()->firstOrFail();
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 200000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(),
            'active_marker' => true,
        ]);

        $params = ['venue' => $venue->id, 'venue_court_id' => $court->id, 'date' => '2026-11-13'];
        $db = \Illuminate\Support\Facades\DB::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $batch = $this->getJson(route('venues.schedule.day', $params + ['calendar_until' => '2026-11-21']))
                ->assertOk()->assertJsonCount(9, 'days')->json('days');
            $queries = $db->getQueryLog();
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
        $tariffQueries = array_filter($queries, static fn (array $q): bool =>
            str_contains(strtolower($q['query']), 'venue_court_manual_slot_prices'));
        $this->assertCount(2, $tariffQueries, 'Weekly and dated manual tariff inputs are read only once per batch.');
        foreach ($batch as $day) {
            $single = $this->getJson(route('venues.schedule.day', array_replace($params, ['date' => $day['date']])))->assertOk()->json();
            $this->assertSame(
                array_map(static fn ($slot) => array_intersect_key($slot, array_flip(['starts_at','ends_at','status','price_minor','selectable','stale','inquiry_allowed'])), $single['slots']),
                array_map(static fn ($slot) => array_intersect_key($slot, array_flip(['starts_at','ends_at','status','price_minor','selectable','stale','inquiry_allowed'])), $day['slots']),
                $day['date'],
            );
        }
    }

    public function test_public_imported_prices_use_native_manual_overrides_and_venue_minimum(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', false);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('features.venue_rental.rental_flow', false);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        $court = $venue->courts()->firstOrFail();
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
            'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 0,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 200000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'published_by_user_id' => $actor->id, 'published_at' => now(),
            'active_marker' => true,
        ]);

        $path = route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-13', 'venue_court_id' => $court->id,
        ]);
        // FindSport reports 1625 ₽, but the venue's minimum is 2000 ₽.
        $this->getJson($path)->assertOk()->assertJsonMissingPath('slots.0.pricing_breakdown')->assertJsonPath('slots.0.price_minor', 200000);
        $court->calendarSlotPrices()->whereDate('date', '2026-11-13')
            ->where('starts_at', '07:00:00')
            ->update(['whole_price_per_step_minor' => 250000]);

        // Local manual price wins over the previously imported tariff.
        $this->getJson($path)->assertOk()->assertJsonMissingPath('slots.0.pricing_breakdown')->assertJsonPath('slots.0.price_minor', 250000);

        // A parent calendar value is inherited only when the court has
        // no individual tariff. It is not a new minimum for this date.
        $venue->calendarSlotPrices()->create([
            'date' => '2026-11-13', 'starts_at' => '07:00:00',
            'whole_price_per_step_minor' => 777700,
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('slots.0.price_minor', 250000);

        // Schedule Studio writes its independent manual overlay, not the
        // imported calendar. Verify the actual public cell and neighbor.
        \Illuminate\Support\Facades\DB::table('venue_court_manual_slot_prices')->insert([
            'venue_court_id' => $court->id, 'date' => '2026-11-13',
            'starts_at' => '07:00:00', 'whole_price_per_step_minor' => 777700,
            'updated_by_user_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('slots.0.starts_at', '07:00')
            ->assertJsonPath('slots.0.price_minor', 777700)
            ->assertJsonPath('slots.1.price_minor', 200000);
        $this->assertSame(162500, (int) $snapshot->slots()->orderBy('starts_at')
            ->firstOrFail()->price_minor);

    }

    public function test_public_day_refresh_uses_one_shared_lock_after_five_minutes(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        $court = $venue->courts()->firstOrFail();
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);

        $this->assertSame('cached', app(FindSportOnDemandRefresh::class)
            ->forCourt($court, $snapshot->observed_at->addMinute())['state']);
        $lock = Cache::lock("venue-integration:findsport:refresh-lock:{$source->id}", 45);
        $this->assertTrue($lock->get());
        try {
            $result = app(FindSportOnDemandRefresh::class)
                ->forCourt($court, $snapshot->observed_at->addMinutes(6));
            $this->assertSame('updating', $result['state']);
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('external_availability_snapshots', 1);
    }

    public function test_public_page_enqueues_one_refresh_for_stale_applied_source(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('venue_integrations.visit_schedule_refresh_enabled', true);
        Bus::fake([RefreshVisitedCourtSchedule::class]);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $this->report($source));
        $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail();
        $source->update(['enabled' => true]);
        $source->integration()->update(['enabled' => true, 'refresh_on_visit' => true]);

        $refresh = app(VisitScheduleRefresh::class);
        $this->assertSame('cached', $refresh->forVenue($venue->id, enqueue: true)[$court->id]['state']);
        Bus::assertNotDispatched(RefreshVisitedCourtSchedule::class);

        $this->travel(6)->minutes();
        $this->assertSame('stale', $refresh->forVenue($venue->id)[$court->id]['state']);
        Bus::assertNotDispatched(RefreshVisitedCourtSchedule::class);

        $this->get(route('venues.show', $venue->routeIdentifier()))->assertOk()
            ->assertSee('Обновляем…')
            ->assertSee('data-venue-refresh-spinner', false)
            ->assertSee('data-refresh-state="updating"', false);
        for ($i = 0; $i < 9; $i++) {
            $this->assertSame('updating', $refresh->forVenue($venue->id, enqueue: true)[$court->id]['state']);
        }
        Bus::assertDispatchedTimes(RefreshVisitedCourtSchedule::class, 1);
        $this->getJson(route('venues.schedule.refresh-status', $venue->id))
            ->assertOk()->assertJsonPath("courts.{$court->id}.state", 'updating');
        $this->assertDatabaseCount('external_availability_snapshots', 1);

        $source->update(['enabled' => false]);
        $this->assertSame([], $refresh->forVenue($venue->id, enqueue: true));
        $job = new RefreshVisitedCourtSchedule((int) $import->id, (int) $source->id,
            Cache::get(VisitScheduleRefresh::pendingKey($source->id)));
        $job->handle($refresh, app(FindSportOnDemandRefresh::class));
        $this->assertFalse(Cache::has(VisitScheduleRefresh::pendingKey($source->id)));
        $this->assertDatabaseCount('external_availability_snapshots', 1);
        Bus::assertDispatchedTimes(RefreshVisitedCourtSchedule::class, 1);
    }

    public function test_app_schedule_locks_only_updating_court_days_and_renders_inline_status(): void
    {
        $day = [
            'date' => '2026-11-13',
            'label' => '13 ноя',
            'weekday' => 'Пт',
            'intervals' => [['startsAt' => '07:00', 'endsAt' => '23:00']],
            'occupancyPercent' => 50,
        ];
        $venue = new class($day)
        {
            public int $id = 1;

            public bool $isCourtPage = false;

            public array $selectedCourt = ['environment' => 'indoor'];

            public array $courtSchedules;

            public function __construct(array $day)
            {
                $this->courtSchedules = array_map(fn ($id) => [
                    'id' => $id,
                    'name' => 'Игровая зона '.$id,
                    'routeIdentifier' => $id.'-court',
                    'bookingEnabled' => true,
                    'days' => [$day],
                ], [1, 2, 3]);
            }

            public function routeIdentifier(): string
            {
                return '1-venue';
            }
        };
        $html = view()->file(resource_path('themes/mskba_app/views/pages/venues/schedule-fragment.blade.php'), [
            'venue' => $venue,
            'scheduleRefresh' => [
                1 => ['state' => 'updating', 'observed_at' => null],
                2 => ['state' => 'failed', 'observed_at' => null],
                3 => ['state' => 'cached', 'observed_at' => null],
            ],
        ])->render();

        $this->assertMatchesRegularExpression('/data-venue-day-open data-court-id="1"\s+disabled data-venue-refresh-disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-venue-day-open data-court-id="[23]"\s+disabled/', $html);
        $this->assertStringContainsString('Обновляем…', $html);
        $this->assertStringContainsString('Не удалось обновить', $html);
        $this->assertStringContainsString('Расписание актуально', $html);
        $this->assertSame(1, substr_count($html, 'disabled data-venue-refresh-disabled'));
    }

    public function test_visit_worker_applies_a_new_snapshot_and_broadcasts_public_invalidation(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);
        config()->set('venue_integrations.visit_schedule_refresh_enabled', true);
        Bus::fake([RefreshVisitedCourtSchedule::class]);
        EventFacade::fake([VisitedCourtScheduleRefreshed::class]);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED, 'is_published' => true]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $this->report($source));
        $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
        $court = $venue->courts()->firstOrFail();
        $source->update(['enabled' => true]);
        $source->integration()->update(['enabled' => true, 'refresh_on_visit' => true]);
        $this->travel(6)->minutes();

        // Use the adapter's existing validated preview cache to exercise the
        // real recorder/importer without external network access in CI.
        $report = $this->report($source);
        $report['days'][0]['slots'][0]['status'] = 'booked';
        $report['days'][0]['counts']['available']--;
        $report['days'][0]['counts']['booked']++;
        Cache::put("venue-integration:findsport:preview:{$source->id}:2026-11-13", $report, 120);

        $refresh = app(VisitScheduleRefresh::class);
        $this->assertSame('updating', $refresh->forVenue($venue->id, enqueue: true)[$court->id]['state']);
        $job = new RefreshVisitedCourtSchedule((int) $import->id, (int) $source->id,
            Cache::get(VisitScheduleRefresh::pendingKey($source->id)));
        $job->handle($refresh, app(FindSportOnDemandRefresh::class));

        $this->assertDatabaseCount('external_availability_snapshots', 2);
        $this->assertNotSame($snapshot->id, $import->fresh()->external_availability_snapshot_id);
        $this->assertSame('cached', $refresh->forVenue($venue->id)[$court->id]['state']);
        EventFacade::assertDispatched(VisitedCourtScheduleRefreshed::class,
            fn (VisitedCourtScheduleRefreshed $event) => $event->broadcastWith() === ['venue_id' => $venue->id]);
        $this->get(route('venues.show', [$venue->routeIdentifier(), 'schedule_refresh_fragment' => 1]))
            ->assertOk()->assertSee('Расписание актуально');
        Bus::assertDispatchedTimes(RefreshVisitedCourtSchedule::class, 1);
    }

    public function test_public_refresh_can_save_and_apply_without_admin_actor(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);

        // A public refresh may replace an existing source, never activate a new one.
        config()->set('venue_integrations.findsport_preview_enabled', true);
        $initial = app(ExternalAvailabilitySnapshotRecorder::class)->record($source, $actor, $this->report($source));
        app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $initial, $actor);
        $this->travel(6)->minutes();
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)
            ->recordFromPublicSchedule($source, $this->report($source));

        $this->assertNull($snapshot->created_by_user_id);
        $applied = app(ApplyFindSportSnapshotToNativeSchedule::class)
            ->applyFromPublicSchedule($source, $snapshot);

        $this->assertSame($snapshot->id, $applied->external_availability_snapshot_id);
        $this->assertNull($applied->applied_by_user_id);
        $this->assertDatabaseCount('venue_court_external_schedule_imports', 1);
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_production_requires_approved_source_for_native_import_and_public_refresh(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        config()->set('venue_integrations.public_schedule_refresh_enabled', true);
        config()->set('venue_integrations.findsport_preview_enabled', true);

        $actor = $this->actor();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $source = $this->source($actor, $venue);
        $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
            $source, $actor, $this->report($source),
        );
        $court = $venue->courts()->firstOrFail();
        $originalEnvironment = app()->environment();
        app()->detectEnvironment(static fn (): string => 'production');

        try {
            $this->assertSame('not_configured', app(FindSportOnDemandRefresh::class)
                ->forCourt($court, $snapshot->observed_at->addMinute())['state']);
            try {
                app(ApplyFindSportSnapshotToNativeSchedule::class)->apply($source, $snapshot, $actor);
                $this->fail('A testing-only source must never modify production schedules.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('проверенный', $exception->getMessage());
            }

            $source->update(['permission_status' => 'mskba_allowed']);
            $applied = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply(
                $source, $snapshot, $actor,
            );
            $this->assertSame($snapshot->id, $applied->external_availability_snapshot_id);
            $this->assertSame('cached', app(FindSportOnDemandRefresh::class)
                ->forCourt($court, $snapshot->observed_at->addMinute())['state']);

            config()->set('venue_integrations.public_schedule_refresh_enabled', false);
            $this->assertSame('disabled', app(FindSportOnDemandRefresh::class)
                ->forCourt($court, $snapshot->observed_at->addMinute())['state']);
            $this->assertDatabaseCount('venue_bookings', 0);
        } finally {
            app()->detectEnvironment(static fn (): string => $originalEnvironment);
        }
    }

    public function test_public_day_endpoint_rejects_another_court_and_out_of_range_date(): void
    {
        config()->set('venue_integrations.apply_findsport_native_enabled', true);
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $another = Venue::factory()->create();
        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2026-11-13',
            'venue_court_id' => $another->courts()->firstOrFail()->id,
        ]))->assertUnprocessable();

        $this->getJson(route('venues.schedule.day', [
            'venue' => $venue->id, 'date' => '2027-02-01',
        ]))->assertUnprocessable();
    }

    public function test_different_sources_for_same_court_are_not_merged(): void
    {
        $actor = $this->actor();
        $venue = Venue::factory()->create();
        $sourceA = $this->source($actor, $venue);
        $manager = app(VenueIntegrationManager::class);
        $sourceB = $manager->saveSource($sourceA->integration, $actor, [
            'name' => 'Second test source',
            'adapter_key' => 'api',
            'external_id' => '4805',
            'endpoint_url' => 'https://findsport.ru/playground/4805',
            'priority' => 200,
            'capabilities' => ['availability', 'pricing'],
            'permission_status' => 'testing_only',
            'permission_reference' => 'Verified offline fixture',
            'court_ids' => [$venue->courts()->firstOrFail()->id],
            'enabled' => false,
        ]);

        $recorder = app(ExternalAvailabilitySnapshotRecorder::class);
        $recorder->record($sourceA, $actor, $this->report($sourceA));
        $recorder->record($sourceB, $actor, $this->report($sourceB));

        $this->assertDatabaseCount('external_availability_snapshots', 2);
        $this->assertSame(2, ExternalAvailabilitySnapshot::query()
            ->where('venue_court_id', $venue->courts()->firstOrFail()->id)->distinct()
            ->count('venue_integration_source_id'));
    }
}
