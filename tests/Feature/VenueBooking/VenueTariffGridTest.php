<?php

namespace Tests\Feature\VenueBooking;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Enums\VenueMembershipAccessLevelEnum;
use App\Modules\Contract\Domain\Models\Contract;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\Services\VenueSlotPricing;
use App\Modules\VenueBooking\Application\Services\VenueTariffGrid;
use App\Modules\VenueBooking\Application\UseCases\PublishVenueBookingPolicyHandler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use App\Presentation\Theming\ThemeResolver;
use Tests\TestCase;

final class VenueTariffGridTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.venue_rental.rental_flow', true);
    }

    public function test_app_schedule_embeds_venue_grid_before_collapsible_court_grids_and_returns_to_schedule(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner);

        $url = route('account.venues.edit', ['alias' => $venue->routeIdentifier(), 'tab' => 'schedule']);
        $response = $this->get($url)->assertOk()
            ->assertSee('Тарифная сетка площадки')
            ->assertSee('Тарифы залов и кортов')
            ->assertSee('venue-tariff-panel-venue', false)
            ->assertSee('venue-tariff-panel-court-'.$court->id, false)
            ->assertSee('data-venue-court-tariffs', false)
            ->assertSee('return_to_schedule', false);
        $body = $response->getContent();
        $this->assertLessThan(
            strpos($body, 'Тарифы залов и кортов'),
            strpos($body, 'Тарифная сетка площадки'),
        );

        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id,
            'return_to_schedule' => 1,
            'mode' => 'weekly',
            'ranges' => [
                [
                    'days' => [1], 'starts_at' => '07:00', 'ends_at' => '08:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
            ],
        ])->assertRedirect(
            route('account.venues.edit', [
                'alias' => $venue->routeIdentifier(),
                'tab' => 'schedule',
                'court' => $court->id,
                'mode' => 'weekly',
            ]).'#venue-tariff-panel-court-'.$court->id,
        )->assertSessionHas('status');

        $reopened = $this->get($url.'&court='.$court->id)
            ->assertOk()->assertSee('Понедельник');
        $this->assertMatchesRegularExpression(
            '/id="venue-tariff-panel-court-'.$court->id.'"\\s+open\\b/',
            $reopened->getContent(),
        );
    }

    public function test_court_inherits_both_parent_time_ranges_and_restores_them_after_override_reset(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner);

        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'mode' => 'weekly',
            'ranges' => [
                [
                    'days' => [1],
                    'starts_at' => '07:00', 'ends_at' => '16:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
                [
                    'days' => [1],
                    'starts_at' => '16:00', 'ends_at' => '23:30',
                    'operation' => 'set', 'whole_price_per_step' => '1500',
                ],
            ],
        ])->assertRedirect();

        $quote = fn (): array => app(VenueSlotPricing::class)->calculate(
            $venue, $policy,
            CarbonImmutable::parse('2026-11-30 15:30:00', 'Europe/Moscow'),
            60, VenueBookingScopeEnum::WHOLE, $court,
            ['time_step_minutes' => 30, 'requires_payment' => true],
        )['prices_per_step_minor'];
        $this->assertSame([100000, 150000], $quote());

        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'weekly',
            'days' => [1], 'starts_at' => '16:00', 'ends_at' => '16:30',
            'operation' => 'set', 'whole_price_per_step' => '1900',
        ])->assertRedirect();
        $this->assertSame([100000, 190000], $quote());

        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'weekly',
            'days' => [1], 'starts_at' => '16:00', 'ends_at' => '16:30',
            'operation' => 'clear',
        ])->assertRedirect();

        $this->assertSame([100000, 150000], $quote());
        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')
            ->where('venue_court_id', $court->id)->count());
    }

    public function test_public_schedule_renders_real_saved_prices_in_editable_fields_after_reload(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner);
        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [
                [
                    'days' => [1, 2], 'starts_at' => '07:00', 'ends_at' => '16:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
                [
                    'days' => [1, 2], 'starts_at' => '16:00', 'ends_at' => '23:30',
                    'operation' => 'set', 'whole_price_per_step' => '1500',
                ],
            ],
        ])->assertRedirect();

        $schedule = route('account.venues.edit', ['alias' => $venue->routeIdentifier(), 'tab' => 'schedule']);
        $this->get($schedule)->assertOk()
            ->assertSee('name="ranges[0][starts_at]"', false)
            ->assertSee('name="ranges[1][starts_at]"', false)
            ->assertSee('name="ranges[0][whole_price_per_step]" inputmode="decimal" placeholder="Наследовать" value="1000"', false)
            ->assertSee('name="ranges[1][whole_price_per_step]" inputmode="decimal" placeholder="Наследовать" value="1500"', false)
            ->assertSee('data-tariff-range-item', false);

        $this->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [[
                'days' => [1], 'starts_at' => '16:00', 'ends_at' => '18:00',
                'operation' => 'set', 'whole_price_per_step' => '1800',
            ]],
        ])->assertRedirect();

        $courtResponse = $this->get($schedule.'&court='.$court->id)->assertOk();
        $courtResponse->assertSee('name="ranges[0][whole_price_per_step]" inputmode="decimal" placeholder="Наследовать" value="1800"', false);
        $this->assertStringContainsString(
            'id="venue-tariff-panel-court-'.$court->id.'"',
            $courtResponse->getContent(),
        );
    }

    public function test_saved_venue_bands_are_reloaded_into_editor_and_deleting_one_removes_only_its_price_steps(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner);
        $url = route('account.venues.tariff-grid.store', $venue->id);

        $first = [
            'days' => [1, 2], 'starts_at' => '07:00', 'ends_at' => '16:00',
            'operation' => 'set', 'whole_price_per_step' => '1000',
        ];
        $second = [
            'days' => [1, 2], 'starts_at' => '16:00', 'ends_at' => '23:30',
            'operation' => 'set', 'whole_price_per_step' => '1500',
        ];

        $this->post($url, [
            'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [$first, $second],
        ])->assertRedirect()->assertSessionHas('status');

        $grid = app(VenueTariffGrid::class);
        $stored = $grid->editableRanges($venue, $policy, null);
        $this->assertCount(2, $stored);
        $this->assertSame([1, 2], $stored[0]['days']);
        $this->assertSame('07:00', $stored[0]['starts_at']);
        $this->assertSame('16:00', $stored[0]['ends_at']);
        $this->assertSame('1000', $stored[0]['whole_price_per_step']);
        $this->assertSame('1500', $stored[1]['whole_price_per_step']);

        $this->assertSame([], $grid->editableRanges($venue, $policy, $court));

        // Replacing the grid with only the second range must remove the first,
        // even if it used to be present in the database.
        $this->post($url, [
            'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [$second],
        ])->assertRedirect()->assertSessionHas('status');

        $stored = $grid->editableRanges($venue, $policy, null);
        $this->assertCount(1, $stored);
        $this->assertSame('16:00', $stored[0]['starts_at']);
        $this->assertSame(30, DB::table('venue_schedule_slot_prices')->count());
        $this->assertDatabaseMissing('venue_schedule_slot_prices', [
            'venue_id' => $venue->id, 'day_of_week' => 1, 'starts_at' => '07:00:00',
        ]);

        // Removing all displayed ranges is an intentional empty snapshot.
        $this->post($url, [
            'mode' => 'weekly', 'replace_existing' => '1',
        ])->assertRedirect()->assertSessionHas('status');
        $this->assertSame([], $grid->editableRanges($venue, $policy, null));
        $this->assertSame(0, DB::table('venue_schedule_slot_prices')->count());
    }

    public function test_court_price_snapshot_edit_and_reset_do_not_mutate_imported_source_prices(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner);
        $url = route('account.venues.tariff-grid.store', $venue->id);

        $this->post($url, [
            'court_id' => $court->id,
            'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [
                [
                    'days' => [1], 'starts_at' => '07:00', 'ends_at' => '16:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
                [
                    'days' => [1], 'starts_at' => '16:00', 'ends_at' => '23:30',
                    'operation' => 'set', 'whole_price_per_step' => '1500',
                ],
            ],
        ])->assertRedirect()->assertSessionHas('status');

        $saved = app(VenueTariffGrid::class)->editableRanges($venue, $policy, $court);
        $this->assertCount(2, $saved);
        $this->assertSame('1000', $saved[0]['whole_price_per_step']);
        $this->assertSame('1500', $saved[1]['whole_price_per_step']);

        $this->post($url, [
            'court_id' => $court->id, 'mode' => 'weekly', 'replace_existing' => '1',
        ])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')->count());
    }

    public function test_snapshot_validation_error_does_not_delete_existing_tariffs(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $this->actingAs($owner);
        $url = route('account.venues.tariff-grid.store', $venue->id);

        $this->post($url, [
            'mode' => 'weekly',
            'ranges' => [[
                'days' => [1], 'starts_at' => '07:00', 'ends_at' => '08:00',
                'operation' => 'set', 'whole_price_per_step' => '1000',
            ]],
        ])->assertRedirect();

        $this->post($url, [
            'mode' => 'weekly', 'replace_existing' => '1',
            'ranges' => [[
                'days' => [1], 'starts_at' => '07:00', 'ends_at' => '08:00',
                'operation' => 'set', 'whole_price_per_step' => '100',
            ]],
        ])->assertSessionHasErrors('ranges.0.whole_price_per_step');

        $this->assertCount(1, app(VenueTariffGrid::class)->editableRanges($venue, $policy, null));
        $this->assertDatabaseHas('venue_schedule_slot_prices', [
            'venue_id' => $venue->id, 'day_of_week' => 1,
            'starts_at' => '07:00:00', 'whole_price_per_step_minor' => 100000,
        ]);
    }

    public function test_two_non_overlapping_ranges_save_together_with_a_day_specific_exception(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();

        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'weekly',
            'ranges' => [
                [
                    'days' => [1, 2], 'starts_at' => '07:00', 'ends_at' => '16:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
                [
                    'days' => [1, 2], 'starts_at' => '16:00', 'ends_at' => '23:30',
                    'operation' => 'set', 'whole_price_per_step' => '1500',
                    'exceptions' => [
                        [
                            'starts_at' => '18:00', 'day_of_week' => 2,
                            'operation' => 'set', 'whole_price_per_step' => '2200',
                        ],
                    ],
                ],
            ],
        ])->assertRedirect()->assertSessionHas('status');

        // (18 + 15) steps per day, on two days.
        $this->assertSame(66, DB::table('venue_court_manual_slot_prices')->count());
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'day_of_week' => 1,
            'starts_at' => '15:30:00', 'whole_price_per_step_minor' => 100000,
        ]);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'day_of_week' => 1,
            'starts_at' => '16:00:00', 'whole_price_per_step_minor' => 150000,
        ]);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'day_of_week' => 2,
            'starts_at' => '18:00:00', 'whole_price_per_step_minor' => 220000,
        ]);
    }

    public function test_overlapping_bulk_ranges_are_rejected_without_partial_saves(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();

        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'weekly',
            'ranges' => [
                [
                    'days' => [1], 'starts_at' => '07:00', 'ends_at' => '16:00',
                    'operation' => 'set', 'whole_price_per_step' => '1000',
                ],
                [
                    'days' => [1], 'starts_at' => '15:30', 'ends_at' => '23:30',
                    'operation' => 'set', 'whole_price_per_step' => '1500',
                ],
            ],
        ])->assertSessionHasErrors('ranges.1.starts_at');

        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')->count());
    }

    public function test_weekly_range_is_expanded_into_steps_with_an_exception(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id,
            'mode' => 'weekly',
            'days' => [1, 2],
            'starts_at' => '18:00',
            'ends_at' => '20:00',
            'operation' => 'set',
            'whole_price_per_step' => '1200',
            'exceptions' => [
                ['starts_at' => '19:00', 'day_of_week' => 2, 'operation' => 'set', 'whole_price_per_step' => '1500'],
            ],
        ])->assertRedirect();

        $this->assertSame(8, DB::table('venue_court_manual_slot_prices')->count());
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'day_of_week' => 2,
            'starts_at' => '19:00:00', 'whole_price_per_step_minor' => 150000,
        ]);
        $grid = app(VenueTariffGrid::class)->read($venue, $policy, $court, 'weekly', '2026-11-23');
        $monday = collect($grid)->firstWhere('day', 1);
        $this->assertNotNull($monday);
        $prices = collect($monday['ranges'])->flatMap(fn (array $r) => $r['cells'])
            ->keyBy('time');
        $this->assertSame(120000, $prices['18:00']['whole']);
        $this->assertSame(120000, $prices['19:00']['whole']);
        $tuesday = collect($grid)->firstWhere('day', 2);
        $tuesdayPrices = collect($tuesday['ranges'])->flatMap(fn (array $r) => $r['cells'])->keyBy('time');
        $this->assertSame(150000, $tuesdayPrices['19:00']['whole']);
        $this->assertSame(120000, $prices['19:30']['whole']);
    }

    public function test_imported_prices_remain_immutable_after_manual_overrides_and_refresh(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $source = $court->calendarSlotPrices()->create([
            'date' => '2026-11-25', 'starts_at' => '18:00',
            'whole_price_per_step_minor' => 75000,
        ]);
        $court->calendarSlotPrices()->create([
            'date' => '2026-11-25', 'starts_at' => '18:30',
            'whole_price_per_step_minor' => 75000,
        ]);

        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'date', 'date' => '2026-11-25',
            'starts_at' => '18:00', 'ends_at' => '18:30',
            'operation' => 'set', 'whole_price_per_step' => '900',
        ])->assertRedirect();

        $this->assertSame(75000, $source->fresh()->whole_price_per_step_minor);
        $quote = fn () => app(VenueSlotPricing::class)->calculate(
            $venue, $policy,
            CarbonImmutable::parse('2026-11-25 18:00:00', 'Europe/Moscow'),
            60, VenueBookingScopeEnum::WHOLE, $court,
            ['time_step_minutes' => 30, 'requires_payment' => true],
        );
        $this->assertSame([90000, 75000], $quote()['prices_per_step_minor']);

        // External import replaces its own slot, but not the manual overlay.
        $source->update(['whole_price_per_step_minor' => 80000]);
        $this->assertSame([90000, 75000], $quote()['prices_per_step_minor']);

        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'court_id' => $court->id, 'mode' => 'date', 'date' => '2026-11-25',
            'starts_at' => '18:00', 'ends_at' => '18:30', 'operation' => 'clear',
        ])->assertRedirect();
        $this->assertSame([80000, 75000], $quote()['prices_per_step_minor']);
        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')->count());
    }

    public function test_price_grid_uses_existing_venue_calendar_tables_without_an_integration(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $this->actingAs($owner)->post(route('account.venues.tariff-grid.store', $venue->id), [
            'mode' => 'date', 'date' => '2026-11-25',
            'starts_at' => '18:00', 'ends_at' => '19:00',
            'operation' => 'set', 'whole_price_per_step' => '1400',
        ])->assertRedirect();
        $this->assertSame(2, $venue->calendarSlotPrices()->count());
        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')->count());
    }

    public function test_misaligned_slots_under_minimum_prices_and_unauthorized_writes_are_rejected(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $url = route('account.venues.tariff-grid.store', $venue->id);
        $payload = [
            'court_id' => $court->id,
            'mode' => 'weekly', 'days' => [1],
            'starts_at' => '18:10', 'ends_at' => '19:00',
            'operation' => 'set', 'whole_price_per_step' => '900',
        ];
        $this->actingAs($owner)->post($url, $payload)
            ->assertSessionHasErrors('starts_at');
        $this->actingAs($owner)->post($url, array_replace($payload, [
            'starts_at' => '18:00', 'whole_price_per_step' => '100',
        ]))->assertSessionHasErrors('whole_price_per_step');
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::CONFIRMED]))
            ->post($url, array_replace($payload, ['starts_at' => '18:00']))
            ->assertForbidden();
        $this->assertSame(0, DB::table('venue_court_manual_slot_prices')->count());
    }

    public function test_schedule_studio_occupancy_is_independent_of_hours_and_blocks_real_booking(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $this->actingAs($owner);
        $date = '2026-12-14';
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $url = route('account.venues.schedule-studio.occupancy', $venue->id);
        $initial = $read();
        $command = ['court_id' => $court->id, 'from' => $date, 'to' => $date, 'version' => $initial['version'],
            'operation' => 'unknown', 'slots' => [['date' => $date, 'start' => 600], ['date' => $date, 'start' => 630]]];
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 2, 'skipped' => 0]);
        $this->postJson($url, $command)->assertConflict();
        $after = $read();
        $slot = $after['days'][0]['slots'][20];
        $this->assertSame('unknown', $slot['status']);
        $this->assertTrue($slot['hours_open']);
        $this->assertSame('manual', $slot['occupancy_source']);
        $this->assertNotNull($slot['occupancy_observed_at']);
        $this->assertSame(50000, $slot['tariffs']['whole']['minor']);
        $this->assertDatabaseHas('venue_manual_occupancy', ['venue_court_id' => $court->id,
            'start_minute' => 600, 'end_minute' => 660, 'status' => 'unknown', 'observed_by_user_id' => $owner->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'schedule_studio_occupancy_changed']);
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow');
        $availability = app(\App\Modules\Event\Application\Services\VenueEventAvailability::class);
        $assertBlocked = function (bool $inquiry, string $reason) use ($venue, $court, $start, $availability): void {
            try {
                if ($inquiry) {
                    $availability->assertInquiryAllowed($venue->fresh(), $start, $start->addHour(), VenueBookingScopeEnum::WHOLE, $court->fresh());
                } else {
                    $availability->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
                }
                $this->fail('Interval must be blocked.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        };
        $assertBlocked(false, 'уточнения');
        $availability->assertInquiryAllowed($venue->fresh(), $start, $start->addHour(), VenueBookingScopeEnum::WHOLE, $court->fresh());
        $day = fn () => collect(app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), $date)['slots'])->keyBy('starts_at');
        $this->assertTrue($day()['10:00']['inquiry_allowed']);
        $this->assertFalse($day()['10:00']['selectable']);
        $this->postJson($url, [...$command, 'version' => $after['version'], 'operation' => 'booked',
            'slots' => [['date' => $date, 'start' => 600]]])->assertOk()->assertJson(['changed' => 1]);
        $assertBlocked(true, 'занято');
        $this->assertSame('booked', $day()['10:00']['status']);
        $this->assertFalse($day()['10:00']['inquiry_allowed']);
        $this->assertSame('unknown', $day()['10:30']['status']);
        $this->assertDatabaseCount('venue_bookings', 0);
        $range = app(\App\Modules\VenueBooking\Application\Queries\GetVenueAvailability::class)
            ->handle($venue, $start, $start->addHour(), $court);
        $this->assertSame(['booked', 'unknown'], array_column($range['busy'], 'status'));
        $this->travel(1)->minutes();
        $beforeClear = $read();
        $this->postJson($url, [...$command, 'version' => $beforeClear['version'], 'operation' => 'available',
            'slots' => [['date' => $date, 'start' => 600]]])->assertOk();
        $free = $read();
        $this->assertSame('available', $day()['10:00']['status']);
        $this->assertSame('unknown', $free['days'][0]['slots'][21]['occupancy_status']);
        $this->assertSame($after['days'][0]['slots'][21]['occupancy_observed_at'], $free['days'][0]['slots'][21]['occupancy_observed_at']);
        $this->postJson($url, [...$command, 'version' => $free['version'], 'operation' => 'clear',
            'slots' => [['date' => $date, 'start' => 630]]])->assertOk();
        $this->assertSame('available', $day()['10:30']['status']);
        $availability->assertAvailable($venue->fresh(), $start, $start->addHour(), court: $court->fresh());
        $this->assertDatabaseCount('venue_manual_occupancy', 1);
    }

    public function test_schedule_studio_occupancy_protects_existing_booking_and_closed_hours(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $date = '2026-12-14';
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow')->setTimezone(config('app.timezone'));
        \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($owner, null)->id,
            'status' => \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE, 'starts_at' => $start, 'ends_at' => $start->addMinutes(30),
        ]);
        $this->actingAs($owner);
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $data = $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $command = ['court_id' => $court->id, 'from' => $date, 'to' => $date, 'version' => $data['version'],
            'operation' => 'available', 'slots' => [
                ['date' => $date, 'start' => 480], ['date' => $date, 'start' => 600], ['date' => $date, 'start' => 630],
            ]];
        $url = route('account.venues.schedule-studio.occupancy', $venue->id);
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 1, 'skipped' => 2]);
        $this->assertDatabaseCount('venue_manual_occupancy', 1);
        $this->assertDatabaseHas('venue_manual_occupancy', ['start_minute' => 630, 'end_minute' => 660, 'status' => 'available']);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::CONFIRMED]))->postJson($url, $command)->assertForbidden();
    }

    public function test_schedule_studio_groups_only_one_fully_covering_booking_without_identity(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $date = '2026-12-14';
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow')->setTimezone(config('app.timezone'));
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($owner, null);
        $make = fn ($from, $to) => \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'venue_id' => $venue->id, 'venue_court_id' => $court->id, 'created_by_actor_id' => $actor->id,
            'status' => \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE, 'starts_at' => $start->addMinutes($from), 'ends_at' => $start->addMinutes($to),
        ]);
        $make(0, 60);
        $make(60, 90);
        $make(105, 120);
        $this->actingAs($owner);
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = fn ($p) => $this->getJson(route('account.venues.schedule-studio.read', $p))->assertOk()->json('days.0.slots');
        $slots = $read($params);
        $key = $slots[20]['booking_group_key'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $key);
        $this->assertSame($key, $slots[21]['booking_group_key']);
        $this->assertNotNull($slots[22]['booking_group_key']);
        $this->assertNotSame($key, $slots[22]['booking_group_key']);
        $this->assertNull($slots[23]['booking_group_key']);
        $this->assertArrayNotHasKey('booking_id', $slots[20]);
        $this->assertArrayNotHasKey('requester_user_id', $slots[20]);
        $this->assertNull($read([...$params, 'court_id' => null])[20]['booking_group_key']);
    }

    public function test_external_rental_records_occupancy_without_mskba_commerce_and_keeps_private_metadata(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $date = '2026-12-07';
        $range = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $interval = ['venue' => $venue->id, 'court_id' => $court->id, 'date' => $date, 'start' => 600, 'end' => 660];
        $url = route('account.venues.schedule-studio.external-rentals.store', $venue->id);
        $list = route('account.venues.schedule-studio.external-rentals', $interval);
        $this->actingAs($owner);
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $range))->assertOk()->json();
        $initial = $read();
        $this->assertTrue($initial['external_records_allowed']);
        $this->assertSame('available', $initial['days'][0]['slots'][20]['status']);
        $command = [
            ...$range, ...$interval, 'operation' => 'record', 'record_key' => (string) \Illuminate\Support\Str::uuid(),
            'record_confirmed' => true, 'version' => $initial['version'], 'scope' => 'whole',
            'renter_kind' => 'label', 'renter_label' => 'Private team 418', 'internal_note' => 'Private note 518',
            'agreed_amount_minor' => 700000, 'currency' => 'RUB',
        ];
        unset($command['venue']);
        $this->postJson($url, [...$command, 'record_confirmed' => false])->assertUnprocessable();
        $this->postJson($url, $command)->assertOk()
            ->assertJsonPath('channel', 'external')->assertJsonPath('source', 'manual')
            ->assertJsonPath('status', 'confirmed')->assertJsonPath('version', 1)
            ->assertJsonPath('financial.agreed_amount_minor', 700000);
        $this->postJson($url, $command)->assertOk()->assertJsonPath('version', 1);
        $this->postJson($url, [...$command, 'internal_note' => 'Different'])->assertConflict();
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_external_rental_records', 1);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('venue_booking_conversations', 0);
        $booking = \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->sole();
        $this->assertSame('external', $booking->flow);
        $this->assertNull($booking->public_id);
        $this->assertNull($booking->requester_user_id);
        $this->assertNull($booking->quote_id);
        $this->assertNull($booking->quote_snapshot);
        $this->assertNull($booking->event_id);

        $occupied = $read();
        $slots = $occupied['days'][0]['slots'];
        $this->assertSame('booked', $slots[20]['status']);
        $this->assertNotNull($slots[20]['booking_group_key']);
        $this->assertSame($slots[20]['booking_group_key'], $slots[21]['booking_group_key']);
        $this->assertStringNotContainsString('Private team 418', json_encode($occupied));
        $this->assertStringNotContainsString('Private note 518', json_encode($occupied));
        $this->postJson($url, [...$command, 'record_key' => (string) \Illuminate\Support\Str::uuid(),
            'version' => $occupied['version']])->assertConflict();
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($owner, null);
        $public = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->refresh(), $court->refresh(), $date, viewer: $owner, viewerActor: $actor);
        $publicSlot = collect($public['slots'])->firstWhere('starts_at', '10:00');
        $this->assertSame('booked', $publicSlot['status']);
        $this->assertFalse($publicSlot['selectable']);
        $this->assertNull($publicSlot['booking_group']['request_url']);
        $this->assertNull($publicSlot['booking_group']['requester_login']);
        $this->assertStringNotContainsString('Private team 418', json_encode($public));
        $this->assertStringNotContainsString('Private note 518', json_encode($public));

        $this->getJson($list)->assertOk()->assertJsonCount(1, 'records')
            ->assertJsonPath('records.0.renter_label', 'Private team 418');
        $this->getJson(route('account.venues.schedule-studio.requests', $interval))
            ->assertOk()->assertJsonCount(0, 'bookings');

        $grant = function (VenueMembershipAccessLevelEnum $role) use ($venue): User {
            $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
            $contract = Contract::query()->create([
                'family' => ContractFamilyEnum::MEMBERSHIP, 'name' => 'External rental test role',
                'status' => ContractStatusEnum::ACTIVE, 'assigner' => UserParticipationRoleAssignerEnum::OTHER->value,
                'starts_at' => now()->subDay(),
            ]);
            $contract->membership()->create([
                'scope_type' => ContractMembershipScopeTypeEnum::VENUE, 'scope_id' => $venue->id,
                'user_id' => $user->id, 'access_level' => $role->value,
            ]);
            $contract->permissions()->createMany(array_map(fn ($p) => ['permission' => $p->value], $role->defaultPermissions()));
            return $user;
        };
        $manager = $grant(VenueMembershipAccessLevelEnum::MANAGER);
        $update = ['operation' => 'update', 'court_id' => $court->id,
            'record_key' => $command['record_key'], 'record_version' => 1, 'internal_note' => 'Updated note'];
        $this->actingAs($manager)->getJson($list)->assertOk()->assertJsonPath('records.0.financial', null);
        $this->postJson($url, [...$update, 'agreed_amount_minor' => 1, 'currency' => 'RUB'])->assertForbidden();
        $this->postJson($url, $update)->assertOk()->assertJsonPath('version', 2)
            ->assertJsonPath('renter_label', 'Private team 418')->assertJsonPath('financial', null);
        $this->postJson($url, $update)->assertConflict();
        $this->actingAs($grant(VenueMembershipAccessLevelEnum::ADMIN))->getJson($list)->assertForbidden();
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::CONFIRMED]))->postJson($url, $command)->assertForbidden();
        $this->actingAs($owner)->getJson($list)->assertOk()
            ->assertJsonPath('records.0.financial.agreed_amount_minor', 700000);
        $foreign = Venue::factory()->create()->primaryCourt()->firstOrFail();
        $this->postJson($url, [...$update, 'court_id' => $foreign->id])->assertNotFound();

        $cancel = [
            'operation' => 'cancel', 'court_id' => $court->id, 'record_key' => $command['record_key'],
            'record_version' => 2, 'reason' => 'Отменено вне платформы',
        ];
        $this->postJson($url, $cancel)->assertUnprocessable()->assertJsonValidationErrors('cancel_confirmed');
        $this->postJson($url, [...$cancel, 'cancel_confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('cancel_confirmed');
        $this->assertSame('confirmed', $booking->fresh()->status->value);
        $this->assertSame(2, $booking->fresh()->optimistic_version);
        $this->postJson($url, [...$cancel, 'cancel_confirmed' => true])
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('version', 3);
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'records');
        $this->assertSame('available', $read()['days'][0]['slots'][20]['status']);
        $this->assertDatabaseCount('venue_bookings', 1);
        $this->assertDatabaseCount('venue_booking_transitions', 2);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_external_rental_cancellation_releases_link_without_cancelling_event(): void
    {
        config()->set('features.venue_rental.booking_events', true);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $court = $venue->primaryCourt()->firstOrFail();
        $renter = User::factory()->withVerifiedContact()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actors = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class);
        $actor = $actors->resolve($renter, null);
        $start = CarbonImmutable::now()->addDay();
        $booking = \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'flow' => 'external', 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $actors->resolve($owner, null)->id, 'status' => 'confirmed',
            'scope' => 'whole', 'starts_at' => $start, 'ends_at' => $start->addHour(),
            'payment_state' => 'not_required', 'optimistic_version' => 1,
        ]);
        $record = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->create([
            'venue_booking_id' => $booking->id, 'record_key' => (string) \Illuminate\Support\Str::uuid(),
            'creation_hash' => str_repeat('a', 64), 'renter_kind' => 'user', 'renter_user_id' => $renter->id,
        ]);
        $event = app(\App\Modules\Event\Application\UseCases\CreateEventHandler::class)->handle($actor, [
            'title' => 'External cancellation', 'type' => 'game', 'visibility' => 'public',
            'draft_first' => true, 'event_first_funnel' => true, 'is_paid' => false,
        ]);
        $event->forceFill(['status' => 'published', 'venue_id' => $venue->id,
            'venue_court_id' => $court->id, 'starts_at' => $start, 'ends_at' => $start->addHour(),
            'planned_booking_scope' => 'whole'])->save();
        $this->actingAs($renter)->postJson(route('events.booking.attach', $event->routeIdentifier()),
            ['booking_id' => $booking->id])->assertOk();
        $url = route('account.venues.schedule-studio.external-rentals.store', $venue->id);
        $cancel = ['operation' => 'cancel', 'court_id' => $court->id, 'record_key' => $record->record_key,
            'record_version' => 2, 'reason' => 'Отменено вне платформы', 'cancel_confirmed' => true];
        $this->actingAs($owner)->postJson($url, $cancel)->assertConflict();
        $this->postJson($url, [...$cancel, 'detach_event' => true])->assertUnprocessable();
        $this->assertSame($booking->id, $event->fresh()->booking_id);
        $this->postJson($url, [...$cancel, 'detach_event' => true, 'detach_event_confirmed' => true])
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('event_linked', false)
            ->assertJsonPath('version', 3);
        $this->assertNull($booking->fresh()->event_id);
        $this->assertNull($event->fresh()->booking_id);
        $this->assertSame('published', $event->fresh()->status->value);
        $this->assertTrue($event->fresh()->starts_at->equalTo($start));
        $this->assertDatabaseHas('user_notifications', ['user_id' => $renter->id, 'title' => 'Внешняя аренда отменена']);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_schedule_studio_hours_inherit_live_parent_and_clear_only_selected_minutes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $schedule = $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        $monday = $schedule->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $this->actingAs($owner);
        $date = '2026-12-14';
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $url = route('account.venues.schedule-studio.hours', $venue->id);
        $before = $read();
        $this->assertSame('venue', $before['days'][0]['slots'][20]['hours_level']);
        $this->assertTrue($before['days'][0]['slots'][20]['hours_open']);
        $command = [
            'court_id' => $court->id, 'from' => $date, 'to' => $date, 'version' => $before['version'],
            'operation' => 'closed', 'slots' => [['date' => $date, 'start' => 600], ['date' => $date, 'start' => 630]],
        ];
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 2, 'skipped' => 0]);
        $this->postJson($url, $command)->assertConflict();
        $this->assertDatabaseHas('venue_manual_hours_overrides', [
            'venue_court_id' => $court->id, 'date' => $date, 'start_minute' => 600, 'end_minute' => 660, 'is_open' => false,
        ]);
        $this->assertNull($court->schedule()->first());
        $after = $read();
        $this->assertFalse($after['days'][0]['slots'][20]['hours_open']);
        $this->assertSame('manual', $after['days'][0]['slots'][20]['hours_source']);
        $this->assertTrue($after['days'][0]['slots'][22]['hours_open']);
        $this->assertSame('venue', $after['days'][0]['slots'][22]['hours_level']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'schedule_studio_hours_changed']);
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow');
        $availability = app(\App\Modules\Event\Application\Services\VenueEventAvailability::class);
        try {
            $availability->assertAvailable($venue->fresh(), $start, $start->addMinutes(30), court: $court->fresh());
            $this->fail('A manually closed interval must reject booking.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('часы работы', $exception->getMessage());
        }
        // Later parent changes remain live outside the precise exception.
        $monday->update(['ends_at' => '23:00']);
        $updated = $read();
        $this->assertTrue($updated['days'][0]['slots'][45]['hours_open']);
        $this->postJson($url, [...$command, 'version' => $updated['version'], 'operation' => 'clear',
            'slots' => [['date' => $date, 'start' => 600]]])->assertOk()->assertJson(['changed' => 1]);
        $cleared = $read();
        $this->assertTrue($cleared['days'][0]['slots'][20]['hours_open']);
        $this->assertNull($cleared['days'][0]['slots'][20]['hours_override']);
        $this->assertFalse($cleared['days'][0]['slots'][21]['hours_open']);
        // Reopening the hours does not independently confirm occupancy.
        app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class)->write($court,
            [['date' => $date, 'start' => 600, 'end' => 630]], 'available', $owner->id);
        $availability->assertAvailable($venue->fresh(), $start, $start->addMinutes(30), court: $court->fresh());
        $this->assertDatabaseHas('venue_manual_hours_overrides', ['venue_court_id' => $court->id,
            'start_minute' => 630, 'end_minute' => 660, 'is_open' => false]);
    }

    public function test_schedule_studio_parent_closure_wins_and_booking_protects_shared_hours(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $schedule = $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        $schedule->intervals()->create(['day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0]);
        $court->schedule()->create(['weekly_intervals' => [
            ['day_of_week' => 1, 'starts_at' => '08:00', 'ends_at' => '23:00'],
        ], 'exceptions' => []]);
        $date = '2026-12-14';
        $start = CarbonImmutable::parse($date.' 10:30', 'Europe/Moscow');
        \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($owner, null)->id,
            'status' => \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $start->setTimezone(config('app.timezone')), 'ends_at' => $start->addMinutes(30)->setTimezone(config('app.timezone')),
        ]);
        $this->actingAs($owner);
        $params = ['venue' => $venue->id, 'from' => $date, 'to' => $date];
        $url = route('account.venues.schedule-studio.hours', $venue->id);
        $initial = $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $command = ['from' => $date, 'to' => $date, 'version' => $initial['version'], 'operation' => 'closed',
            'slots' => [['date' => $date, 'start' => 600], ['date' => $date, 'start' => 630]]];
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 1, 'skipped' => 1]);
        $courtRead = $this->getJson(route('account.venues.schedule-studio.read', [...$params, 'court_id' => $court->id]))->assertOk()->json();
        $this->assertFalse($courtRead['days'][0]['slots'][20]['hours_open']);
        $this->assertTrue($courtRead['days'][0]['slots'][21]['hours_open']);
        $this->assertFalse($courtRead['days'][0]['slots'][20]['hours_open_allowed']);
        $this->postJson($url, [...$command, 'court_id' => $court->id, 'version' => $courtRead['version'],
            'operation' => 'open', 'slots' => [['date' => $date, 'start' => 600]]])->assertUnprocessable();
        $this->assertSame(1, DB::table('venue_manual_hours_overrides')->count());
        $this->actingAs(User::factory()->create(['status' => UserStatusEnum::CONFIRMED]))
            ->postJson($url, $command)->assertForbidden();
    }

    public function test_schedule_studio_does_not_invent_hours_on_unknown_native_day(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->actingAs($owner);
        $date = '2026-12-14';
        $params = ['venue' => $venue->id, 'from' => $date, 'to' => $date];
        $data = $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $this->assertNull($data['days'][0]['slots'][20]['hours_open']);
        $this->assertFalse($data['days'][0]['slots'][20]['hours_editable']);
        $this->postJson(route('account.venues.schedule-studio.hours', $venue->id), [
            'from' => $date, 'to' => $date, 'version' => $data['version'], 'operation' => 'closed',
            'slots' => [['date' => $date, 'start' => 600]],
        ])->assertUnprocessable();
        $this->assertSame(0, DB::table('venue_manual_hours_overrides')->count());
    }

    public function test_schedule_studio_schedule_only_access_does_not_grant_tariff_access(): void
    {
        $user = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($user, null);
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::UNCONFIRMED, 'created_by_actor_id' => $actor->id]);
        $params = ['venue' => $venue->id, 'from' => '2026-12-07', 'to' => '2026-12-07'];
        $this->actingAs($user);
        $data = $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()
            ->assertJsonPath('permissions.hours', true)->assertJsonPath('permissions.prices', false)
            ->assertJsonPath('currency', null)->json();
        $this->assertSame([], $data['days'][0]['slots'][0]['tariffs']);
        $this->postJson(route('account.venues.schedule-studio.tariffs', $venue->id), [
            'from' => $params['from'], 'to' => $params['to'], 'version' => $data['version'],
            'scope' => 'whole', 'operation' => 'set', 'amount' => '1200',
            'slots' => [['date' => $params['from'], 'start' => 600]],
        ])->assertForbidden();
    }

    public function test_management_projection_batches_hours_occupancy_and_tariffs_for_the_visible_range(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $projection = app(\App\Modules\Venue\Application\Services\ManagementScheduleProjection::class);
        $queries = function (string $to) use ($venue, $court, $projection): array {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $data = $projection->read($venue->fresh(), $court->fresh(), '2026-12-07', $to, true, true);
                return [$data, count(DB::getQueryLog())];
            } finally {
                DB::disableQueryLog();
            }
        };
        [$single, $oneDayQueries] = $queries('2026-12-07');
        [$month, $monthQueries] = $queries('2027-01-06');
        $this->assertCount(31, $month['days']);
        $this->assertSame($single['days'][0], $month['days'][0]);
        $this->assertLessThanOrEqual($oneDayQueries + 2, $monthQueries);
    }

    public function test_schedule_studio_reads_inherited_prices_and_applies_only_one_calendar_field(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $policy = $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        app(VenueTariffGrid::class)->apply($venue, $policy, $court, [
            'mode' => 'date', 'date' => '2026-12-07', 'starts_at' => '10:00', 'ends_at' => '10:30',
            'operation' => 'set', 'half_price_per_step' => '600',
        ], $owner->id);
        $this->actingAs($owner);
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => '2026-12-07', 'to' => '2026-12-17'];
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $initial = $read();
        $this->assertCount(11, $initial['days']);
        $slot = $initial['days'][0]['slots'][20];
        $this->assertSame('venue', $slot['hours_level']);
        $this->assertTrue($slot['hours_open']);
        $this->assertSame('venue', $slot['tariffs']['whole']['level']);
        $this->assertSame('manual', $slot['tariffs']['half']['source']);
        $this->assertSame(60000, $slot['tariffs']['half']['minor']);
        $command = [
            'court_id' => $court->id, 'from' => $params['from'], 'to' => $params['to'], 'version' => $initial['version'],
            'scope' => 'whole', 'operation' => 'set', 'amount' => '1200',
            'slots' => [['date' => '2026-12-07', 'start' => 600], ['date' => '2026-12-14', 'start' => 600]],
        ];
        $url = route('account.venues.schedule-studio.tariffs', $venue->id);
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 2, 'skipped' => 0]);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => \App\Modules\Venue\Domain\Models\VenueCourt::class, 'auditable_id' => $court->id, 'event' => 'schedule_studio_tariff_changed']);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'date' => '2026-12-07', 'starts_at' => '10:00:00',
            'whole_price_per_step_minor' => 120000, 'half_price_per_step_minor' => 60000,
        ]);
        $this->postJson($url, $command)->assertConflict();
        $after = $read();
        $this->assertSame(120000, $after['days'][0]['slots'][20]['tariffs']['whole']['minor']);
        $this->assertSame(50000, $after['days'][0]['slots'][21]['tariffs']['whole']['minor']);
        $command['version'] = $after['version'];
        $command['operation'] = 'clear';
        $command['amount'] = null;
        $command['slots'] = [['date' => '2026-12-07', 'start' => 600]];
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 1]);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'date' => '2026-12-07', 'starts_at' => '10:00:00',
            'whole_price_per_step_minor' => null, 'half_price_per_step_minor' => 60000,
        ]);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', [
            'venue_court_id' => $court->id, 'date' => '2026-12-14', 'whole_price_per_step_minor' => 120000,
        ]);
    }

    public function test_schedule_studio_rejects_outsider_foreign_court_invalid_range_and_protected_slots(): void
    {
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $other = Venue::factory()->create();
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => '2026-12-07', 'to' => '2026-12-07'];
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->actingAs($outsider)->getJson(route('account.venues.schedule-studio.read', $params))->assertForbidden();
        $this->actingAs($owner);
        $this->getJson(route('account.venues.schedule-studio.read', [...$params, 'court_id' => $other->primaryCourt()->firstOrFail()->id]))->assertNotFound();
        $this->getJson(route('account.venues.schedule-studio.read', [...$params, 'to' => '2027-01-08']))->assertUnprocessable();
        $start = CarbonImmutable::parse('2026-12-07 10:00:00', config('app.timezone'));
        \App\Modules\VenueBooking\Domain\Models\VenueBooking::query()->create([
            'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($owner, null)->id,
            'status' => \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CONFIRMED,
            'scope' => VenueBookingScopeEnum::WHOLE,
            'starts_at' => $start, 'ends_at' => $start->addMinutes(30),
        ]);
        $initial = $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $this->assertTrue($initial['days'][0]['slots'][20]['protected']);
        $this->assertSame('booking', $initial['days'][0]['slots'][20]['protection']);
        $command = ['court_id' => $court->id, 'from' => $params['from'], 'to' => $params['to'],
            'version' => $initial['version'], 'scope' => 'whole', 'operation' => 'set', 'amount' => '1200',
            'slots' => [['date' => '2026-12-07', 'start' => 600], ['date' => '2026-12-07', 'start' => 630]],
        ];
        $url = route('account.venues.schedule-studio.tariffs', $venue->id);
        $this->postJson($url, [...$command, 'slots' => [['date' => '2026-12-08', 'start' => 630]]])->assertUnprocessable();
        $this->postJson($url, [...$command, 'amount' => '1'])->assertUnprocessable();
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 1, 'skipped' => 1]);
        $this->assertDatabaseMissing('venue_court_manual_slot_prices', ['venue_court_id' => $court->id, 'starts_at' => '10:00:00']);
        $this->assertDatabaseHas('venue_court_manual_slot_prices', ['venue_court_id' => $court->id, 'starts_at' => '10:30:00', 'whole_price_per_step_minor' => 120000]);
        $this->actingAs($outsider)->postJson($url, $command)->assertForbidden();
    }

    /** @return array{User, Venue} */
    public function test_direct_rental_uses_known_working_hours_but_preserves_explicit_occupancy_and_price_only_guards(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $venue->update(['occupancy_requires_confirmation' => false]);
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $this->actingAs($owner);
        $date = '2026-12-14';
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow');
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $dayParams = ['venue' => $venue->id, 'venue_court_id' => $court->id, 'date' => $date];
        $day = fn ($extra = []) => $this->getJson(route('venues.schedule.day', [...$dayParams, ...$extra]))->assertOk()->json();
        $slot = fn ($day, $time) => collect($day['slots'])->firstWhere('starts_at', $time);
        $initial = $read();
        $this->assertFalse($initial['occupancy_evidence_required']);
        $this->assertSame('available', $initial['days'][0]['slots'][20]['status']);
        $this->assertFalse($day()['occupancy_evidence_required']);
        $this->assertTrue($slot($day(), '10:00')['selectable']);
        $range = app(\App\Modules\VenueBooking\Application\Queries\GetVenueAvailability::class);
        $this->assertSame([], $range->handle($venue, $start, $start->addHour(), $court)['busy']);
        $quotes = app(\App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler::class);
        $this->assertSame(100000, $quotes->preview($venue->fresh(), $start, 60,
            VenueBookingScopeEnum::WHOLE, $owner, $court->fresh())['amount_minor']);

        $facts = app(\App\Modules\Venue\Application\Services\ManualCourtOccupancy::class);
        $facts->write($court, [['date' => $date, 'start' => 600, 'end' => 660]], 'unknown', $owner->id);
        $facts->write($court, [['date' => $date, 'start' => 660, 'end' => 690]], 'booked', $owner->id);
        $this->assertSame('unknown', $slot($day(), '10:00')['status']);
        $this->assertFalse($slot($day(), '10:00')['selectable']);
        $this->assertTrue($slot($day(), '10:00')['inquiry_allowed']);
        $this->assertSame('booked', $slot($day(), '11:00')['status']);
        $this->assertSame('unknown', $read()['days'][0]['slots'][20]['status']);
        $this->assertSame('booked', $read()['days'][0]['slots'][22]['status']);
        $this->assertSame(['unknown', 'booked'], array_column($range->handle($venue, $start, $start->addMinutes(90), $court)['busy'], 'status'));
        try {
            $quotes->preview($venue->fresh(), $start, 60, VenueBookingScopeEnum::WHOLE, $owner, $court->fresh());
            $this->fail('Explicit unknown must block an ordinary quote.');
        } catch (\App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException $exception) {
            $this->assertStringContainsString('уточнения', $exception->getMessage());
        }
        $preview = $day(['price_preview_only' => 1, 'preview_start' => '10:00', 'preview_duration_minutes' => 60]);
        $this->assertSame(100000, $preview['price_preview']['total_minor']);
        $this->assertSame('unknown', $slot($preview, '10:00')['status']);
        $this->assertTrue($slot($preview, '10:00')['selectable']);
        $this->assertFalse($slot($preview, '10:00')['inquiry_allowed']);
        $this->assertFalse($slot($preview, '11:00')['selectable']);
        $this->getJson(route('venues.schedule.day', [...$dayParams, 'price_preview_only' => 1,
            'preview_start' => '10:30', 'preview_duration_minutes' => 60]))->assertUnprocessable();
        $this->getJson(route('venues.schedule.day', [...$dayParams, 'price_preview_only' => 1,
            'preview_start' => '22:00', 'preview_duration_minutes' => 60]))->assertUnprocessable();
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
        $this->assertDatabaseCount('venue_booking_payment_attempts', 0);
    }

    public function test_schedule_studio_confirmation_mode_requires_complete_occupancy_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $venue->update(['occupancy_requires_confirmation' => true]);
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $this->actingAs($owner);
        $date = '2026-12-14';
        $start = CarbonImmutable::parse($date.' 10:00', 'Europe/Moscow');
        $params = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = fn () => $this->getJson(route('account.venues.schedule-studio.read', $params))->assertOk()->json();
        $day = fn () => collect(app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), $date)['slots'])->keyBy('starts_at');
        $initial = $read();
        $this->assertTrue($initial['occupancy_evidence_required']);
        $this->assertSame('unknown', $initial['days'][0]['slots'][20]['status']);
        $this->assertTrue($initial['days'][0]['slots'][20]['hours_open']);
        $this->assertSame(50000, $initial['days'][0]['slots'][20]['tariffs']['whole']['minor']);
        $this->assertSame('unknown', $day()['10:00']['status']);
        $this->assertTrue($day()['10:00']['inquiry_allowed']);
        $this->assertFalse($day()['10:00']['selectable']);

        $availability = app(\App\Modules\Event\Application\Services\VenueEventAvailability::class);
        $availability->assertInquiryAllowed($venue->fresh(), $start, $start->addHour(), VenueBookingScopeEnum::WHOLE, $court->fresh());
        $quotes = app(\App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler::class);
        $assertNoQuote = function () use ($quotes, $venue, $court, $owner, $start): void {
            try {
                $quotes->preview($venue->fresh(), $start, 60, VenueBookingScopeEnum::WHOLE, $owner, $court->fresh());
                $this->fail('Incomplete evidence must not authorize a quote.');
            } catch (\App\Modules\VenueBooking\Domain\Exceptions\VenueBookingPolicyException $exception) {
                $this->assertStringContainsString('уточнения', $exception->getMessage());
            }
        };
        $assertNoQuote();
        $estimate = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)
            ->forDate($venue->fresh(), $court->fresh(), $date, '10:00', 60, pricePreviewOnly: true);
        $this->assertSame(100000, $estimate['price_preview']['total_minor']);

        $url = route('account.venues.schedule-studio.occupancy', $venue->id);
        $command = ['court_id' => $court->id, 'from' => $date, 'to' => $date,
            'operation' => 'available', 'version' => $initial['version'], 'slots' => [['date' => $date, 'start' => 600]]];
        $this->postJson($url, $command)->assertOk()->assertJson(['changed' => 1]);
        $this->assertSame('requestable', $day()['10:00']['status']);
        $this->assertSame('unknown', $day()['10:30']['status']);
        $assertNoQuote();

        $range = app(\App\Modules\VenueBooking\Application\Queries\GetVenueAvailability::class)
            ->handle($venue, $start, $start->addHour(), $court);
        $this->assertTrue($range['occupancy_evidence_required']);
        $this->assertCount(1, $range['busy']);
        $this->assertSame('undetermined', $range['busy'][0]['source']);
        $this->assertSame('unknown', $range['busy'][0]['status']);
        $this->assertSame($start->addMinutes(30)->utc()->toIso8601String(), $range['busy'][0]['starts_at']);

        $this->postJson($url, [...$command, 'version' => $read()['version'],
            'slots' => [['date' => $date, 'start' => 630]]])->assertOk()->assertJson(['changed' => 1]);
        $this->assertSame(100000, $quotes->preview($venue->fresh(), $start, 60,
            VenueBookingScopeEnum::WHOLE, $owner, $court->fresh())['amount_minor']);
        $this->assertSame('requestable', $day()['10:30']['status']);
        $this->postJson($url, [...$command, 'version' => $read()['version'], 'operation' => 'clear',
            'slots' => [['date' => $date, 'start' => 630]]])->assertOk()->assertJson(['changed' => 1]);
        $this->assertSame('unknown', $day()['10:30']['status']);
        $assertNoQuote();
        $this->assertDatabaseCount('venue_bookings', 0);
        $this->assertDatabaseCount('venue_booking_quotes', 0);
    }

    public function test_backoffice_schedule_studio_permissions_are_separate_and_rechecked_on_write(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow'])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $date = '2026-12-14';
        $range = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $read = route('backoffice.venues.schedule-studio.read', $range);
        $account = route('account.venues.schedule-studio.read', $range);
        $hours = route('backoffice.venues.schedule-studio.hours', $venue->id);
        $occupancy = route('backoffice.venues.schedule-studio.occupancy', $venue->id);
        $tariffs = route('backoffice.venues.schedule-studio.tariffs', $venue->id);
        $this->actingAs($owner)->getJson($account)->assertOk();
        $this->getJson($read)->assertForbidden();

        $staff = User::factory()->create(['status' => UserStatusEnum::CONFIRMED,
            'system_role' => \App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::ADMIN]);
        foreach ([
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_ACCESS,
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_MANAGE,
        ] as $permission) {
            $staff->operationalPermissions()->updateOrCreate(['permission' => $permission->value], ['is_allowed' => true]);
        }
        $this->actingAs($staff)->getJson($account)->assertForbidden();
        $grid = $this->getJson($read)->assertOk()
            ->assertJsonPath('permissions.hours', true)->assertJsonPath('permissions.prices', true)
            ->assertJsonPath('permissions.occupancy', true)->assertJsonPath('integration_preview_allowed', false)->json();
        $command = ['court_id' => $court->id, 'from' => $date, 'to' => $date,
            'version' => $grid['version'], 'slots' => [['date' => $date, 'start' => 600]]];
        // Staff permission is never accepted on the account routes.
        $this->postJson(route('account.venues.schedule-studio.occupancy', $venue->id),
            [...$command, 'operation' => 'available', 'backoffice' => true])->assertForbidden();
        $this->actingAs($owner)->postJson($occupancy, [...$command, 'operation' => 'available'])->assertForbidden();
        $this->actingAs($staff)->postJson($occupancy, [...$command, 'operation' => 'available'])
            ->assertOk()->assertJsonPath('changed', 1);
        $this->assertDatabaseHas('venue_manual_occupancy', ['venue_court_id' => $court->id,
            'start_minute' => 600, 'end_minute' => 630, 'status' => 'available', 'observed_by_user_id' => $staff->id]);
        $this->postJson($tariffs, [...$command, 'scope' => 'whole', 'operation' => 'set', 'amount' => '1800'])
            ->assertConflict();
        $fresh = $this->getJson($read)->assertOk()->json();
        $this->postJson($tariffs, [...$command, 'version' => $fresh['version'], 'scope' => 'whole', 'operation' => 'set', 'amount' => '1800'])
            ->assertOk()->assertJsonPath('changed', 1);
        $this->actingAs($owner)->getJson($account)->assertOk()->assertJsonPath('days.0.slots.20.tariffs.whole.minor', 180000);
        $this->actingAs($staff);
        $fresh = $this->getJson($read)->assertOk()->json();
        $this->postJson($hours, [...$command, 'version' => $fresh['version'], 'operation' => 'closed',
            'slots' => [['date' => $date, 'start' => 630]]])->assertOk()->assertJsonPath('changed', 1);
        $fresh = $this->getJson($read)->assertOk()->assertJsonPath('days.0.slots.21.hours_open', false)->json();
        $foreign = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED])->primaryCourt()->firstOrFail();
        $this->getJson(route('backoffice.venues.schedule-studio.read', [...$range, 'court_id' => $foreign->id]))->assertNotFound();
        $this->postJson($occupancy, [...$command, 'court_id' => $foreign->id, 'version' => $fresh['version'],
            'operation' => 'available'])->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['event' => 'schedule_studio_hours_changed', 'auditable_id' => $court->id]);
        $staff->operationalPermissions()->where('permission',
            \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_MANAGE->value)
            ->update(['is_allowed' => false]);
        $this->postJson($hours, [...$command, 'version' => $fresh['version'], 'operation' => 'closed'])->assertForbidden();
        $this->getJson($read)->assertForbidden();
        $this->assertDatabaseCount('venue_bookings', 0);
    }

    public function test_filament_drawer_keeps_schedule_booking_and_financial_permissions_separate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Moscow'));
        [$owner, $venue] = $this->ownedVenue();
        $this->policy($venue, $owner);
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => config('app.timezone')])->intervals()->create([
            'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '22:00', 'sort_order' => 0,
        ]);
        $date = '2026-12-14';
        $range = ['venue' => $venue->id, 'court_id' => $court->id, 'from' => $date, 'to' => $date];
        $interval = ['venue' => $venue->id, 'court_id' => $court->id, 'date' => $date, 'start' => 600, 'end' => 660];
        $read = route('backoffice.venues.schedule-studio.read', $range);
        $requests = route('backoffice.venues.schedule-studio.requests', $interval);
        $external = route('backoffice.venues.schedule-studio.external-rentals', $interval);
        $store = route('backoffice.venues.schedule-studio.external-rentals.store', $venue->id);
        $staff = User::factory()->create(['status' => UserStatusEnum::CONFIRMED,
            'system_role' => \App\Modules\Identity\Domain\Enums\UserSystemRoleEnum::ADMIN]);
        $grant = function (\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum $permission, bool $allowed = true) use ($staff): void {
            $staff->operationalPermissions()->updateOrCreate(['permission' => $permission->value], ['is_allowed' => $allowed]);
        };
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_ACCESS);
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_MANAGE);
        $this->actingAs($owner)->getJson($requests)->assertForbidden();
        $this->getJson($external)->assertForbidden();
        $this->actingAs($staff)->getJson($read)->assertOk()
            ->assertJsonPath('requests_allowed', false)->assertJsonPath('external_records_allowed', false);
        $this->getJson($requests)->assertForbidden();
        $this->getJson($external)->assertForbidden();
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_VIEW);
        $grid = $this->getJson($read)->assertOk()
            ->assertJsonPath('requests_allowed', true)->assertJsonPath('external_records_allowed', true)->json();
        $this->getJson($requests)->assertOk()->assertJsonCount(0, 'bookings');
        $this->getJson($external)->assertOk()->assertJsonPath('can_create', false)->assertJsonPath('can_view_payments', false);
        $command = [
            ...$range, ...$interval, 'operation' => 'record', 'record_key' => (string) \Illuminate\Support\Str::uuid(),
            'record_confirmed' => true, 'version' => $grid['version'], 'scope' => 'whole',
            'renter_kind' => 'label', 'renter_label' => 'Backoffice private record',
        ];
        unset($command['venue']);
        $this->postJson($store, $command)->assertForbidden();
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_MANAGE);
        $this->getJson($external)->assertOk()->assertJsonPath('can_create', true);
        $this->postJson(route('account.venues.schedule-studio.external-rentals.store', $venue->id),
            [...$command, 'backoffice' => true])->assertForbidden();
        $this->postJson($store, [...$command, 'agreed_amount_minor' => 100, 'currency' => 'RUB'])->assertForbidden();
        $this->postJson($store, $command)->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('financial', null);
        $this->getJson($external)->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.link_url', null);
        $this->getJson($read)->assertOk()->assertJsonPath('days.0.slots.20.status', 'booked');
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_MANAGE, false);
        $this->postJson($store, ['court_id' => $court->id, 'record_key' => $command['record_key'], 'record_version' => 1,
            'operation' => 'cancel', 'reason' => 'Test cancellation', 'cancel_confirmed' => true])->assertForbidden();
        $grant(\App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::BACKOFFICE_VENUE_BOOKINGS_VIEW, false);
        $this->getJson($external)->assertForbidden();
        $this->getJson($requests)->assertForbidden();
        $this->assertDatabaseCount('venue_external_rental_records', 1);
    }

    public function test_schedule_context_link_preserves_interval_and_requires_editor_access(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        [$owner, $venue] = $this->ownedVenue();
        $court = $venue->primaryCourt()->firstOrFail();
        $venue->schedule()->create(['timezone' => 'Europe/Moscow']);
        $record = new \App\Modules\VenueBooking\Domain\Models\VenueBooking;
        $record->forceFill(['venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'starts_at' => CarbonImmutable::parse('2026-12-14 21:00:00', 'UTC')->setTimezone(config('app.timezone')),
            'ends_at' => CarbonImmutable::parse('2026-12-14 22:00:00', 'UTC')->setTimezone(config('app.timezone'))]);
        $record->setRelation('venue', $venue);
        $record->setRelation('court', $court);
        $links = app(\App\Modules\Venue\Application\Services\ScheduleStudioLink::class);
        $this->actingAs($owner);
        $url = $links->forRecord($owner, $record);
        $this->assertNotNull($url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('schedule', $params['tab']);
        $this->assertSame((string) $court->id, $params['court']);
        $this->assertSame('2026-12-15', $params['focus_date']);
        $this->assertSame('0', $params['focus_start']);
        $this->assertSame('60', $params['focus_end']);
        $this->assertSame('schedule-studio', parse_url($url, PHP_URL_FRAGMENT));
        $outsider = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $this->assertNull($links->forRecord($outsider, $record));
        $this->assertNull($links->forRecord($owner, $record, backoffice: true));
        $record->ends_at = CarbonImmutable::parse('2026-12-15 22:00:00', 'UTC')->setTimezone(config('app.timezone'));
        $this->assertNull($links->forRecord($owner, $record));
        $record->ends_at = CarbonImmutable::parse('2026-12-14 22:00:00', 'UTC')->setTimezone(config('app.timezone'));
        $foreign = Venue::factory()->create()->primaryCourt()->firstOrFail();
        $record->venue_court_id = $foreign->id;
        $record->setRelation('court', $foreign);
        $this->assertNull($links->forRecord($owner, $record));
    }

    private function ownedVenue(): array
    {
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $contract = Contract::query()->create([
            'family' => ContractFamilyEnum::MEMBERSHIP,
            'name' => 'Test owner', 'status' => ContractStatusEnum::ACTIVE,
            'assigner' => UserParticipationRoleAssignerEnum::OTHER->value,
            'starts_at' => now()->subDay(),
        ]);
        $contract->membership()->create([
            'scope_type' => ContractMembershipScopeTypeEnum::VENUE,
            'scope_id' => $venue->id,
            'user_id' => $owner->id,
            'access_level' => VenueMembershipAccessLevelEnum::OWNER->value,
        ]);
        $contract->permissions()->createMany(array_map(
            fn ($p): array => ['permission' => $p->value],
            VenueMembershipAccessLevelEnum::OWNER->defaultPermissions(),
        ));

        return [$owner, $venue];
    }

    private function policy(Venue $venue, User $owner): \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy
    {
        return app(PublishVenueBookingPolicyHandler::class)->handle($venue, $owner, [
            'is_enabled' => true, 'allows_whole' => true, 'allows_halves' => false,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
            'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 120,
            'maximum_advance_days' => 90, 'currency' => 'RUB',
            'whole_price_per_step_minor' => 50000, 'half_price_per_step_minor' => null,
            'hold_duration_minutes' => 30, 'requires_payment' => true,
            'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
            'cancellation_before_minutes' => 1440,
        ]);
    }
}
