<?php

namespace Tests\Feature\Venue;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class VenueCourtPublicContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_hidden_primary_is_not_exposed_and_parent_remains_public_without_courts(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();

        $venue = Venue::factory()->create(['name' => 'Публичная площадка', 'status' => VenueStatusEnum::CONFIRMED]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $primary->update(['name' => 'Скрытый основной зал', 'is_published' => false]);
        $visible = $venue->courts()->create([
            'name' => 'Открытый дополнительный зал', 'alias' => 'visible-hall',
            'sort_order' => 20, 'environment' => 'indoor', 'allows_whole' => true,
        ]);
        $handler = app(\App\Modules\Venue\Application\UseCases\ShowVenueHandler::class);
        $details = $handler->handle($venue->routeIdentifier(), null);
        $this->assertSame([$visible->id], array_column($details->courts, 'id'));
        $this->assertSame($visible->id, $details->selectedCourt['id']);
        $this->assertTrue($primary->fresh()->is_primary);
        $this->assertTrue($visible->is_published);
        $this->get(route('venues.show', $venue->routeIdentifier()))->assertOk()
            ->assertSee('Открытый дополнительный зал')->assertDontSee('Скрытый основной зал');
        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $primary->routeIdentifier()]))->assertNotFound();
        $this->getJson(route('venues.activities', ['venue' => $venue->routeIdentifier(), 'court' => $primary->routeIdentifier()]))->assertNotFound();

        $visible->update(['is_published' => false]);
        $details = $handler->handle($venue->routeIdentifier(), null);
        $this->assertSame([], $details->courts);
        $this->assertSame([], $details->courtSchedules);
        $this->assertSame([], $details->selectedCourt);
        $this->assertNull($details->rental);
        $this->assertTrue($venue->fresh()->is_published);
        $this->assertSame(2, $venue->courts()->count());
        $this->get(route('venues.show', $venue->routeIdentifier()))->assertOk()
            ->assertDontSee('Скрытый основной зал')->assertDontSee('Открытый дополнительный зал');

        $visible->update(['is_published' => true]);
        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $visible->routeIdentifier()]))->assertOk();
    }

    public function test_court_short_and_full_descriptions_override_parent_and_can_inherit(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $venue = Venue::factory()->create([
            'name' => 'Школа №1794',
            'status' => VenueStatusEnum::CONFIRMED,
            'short_description' => 'Общая информация о школе',
            'full_description' => 'Школьный комплекс с несколькими игровыми зонами.',
        ]);
        $outdoor = $venue->primaryCourt()->firstOrFail();
        $outdoor->update([
            'name' => 'Уличная площадка',
            'short_description' => 'Уличная площадка уровня американского колледжа',
            'full_description' => 'Открытый баскетбольный корт с двумя кольцами.',
        ]);

        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Общая информация о школе')
            ->assertSee('Школьный комплекс с несколькими игровыми зонами.')
            ->assertDontSee('Уличная площадка уровня американского колледжа');

        $courtUrl = route('venues.courts.show', [$venue->routeIdentifier(), $outdoor->routeIdentifier()]);
        $this->get($courtUrl)
            ->assertOk()
            ->assertSee('Уличная площадка уровня американского колледжа')
            ->assertSee('Открытый баскетбольный корт с двумя кольцами.')
            ->assertDontSee('Общая информация о школе')
            ->assertDontSee('Школьный комплекс с несколькими игровыми зонами.');

        $outdoor->update(['short_description' => null, 'full_description' => null]);
        $this->get($courtUrl)
            ->assertOk()
            ->assertSee('Общая информация о школе')
            ->assertSee('Школьный комплекс с несколькими игровыми зонами.');
    }

    public function test_non_primary_court_has_compact_picker_and_own_characteristics(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Кампус на Яхромской',
            'alias' => 'kampus-na-yakhromskoy',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $venue->characteristics()->create(['hoops_count' => 2]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $primary->update([
            'name' => 'Универсальный зал 1',
            'hoops_count' => 2,
            'supports_halves' => true,
            'surface_type' => VenueSurfaceTypeEnum::PARQUET,
        ]);
        $second = VenueCourt::query()->create([
            'venue_id' => $venue->id,
            'name' => 'Малый зал с очень длинным названием',
            'alias' => 'malyi-zal',
            'sort_order' => 20,
            'is_primary' => false,
            'hoops_count' => 1,
            'surface_type' => VenueSurfaceTypeEnum::RUBBER,
            'supports_halves' => false,
            'allows_whole' => true,
            'allows_halves' => false,
        ]);

        $response = $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]))
            ->assertOk()
            ->assertSee('Количество залов')
            ->assertSee('Количество колец')
            ->assertSee('Резиновое покрытие')
            ->assertSee('Малый зал...')
            ->assertSee('data-venue-court-dropdown', false)
            ->assertSee('venue-court-picker-trigger__status', false)
            ->assertSee('venue-court-dropdown__status', false)
            ->assertSee('role="menu"', false)
            ->assertSee('Выбрать зал')
            ->assertSee('data-modal="venue-court-picker-'.$venue->id.'"', false)
            ->assertSee('ti-layout-grid', false)
            ->assertDontSee('data-venue-court-selector', false)
            ->assertSee('Универсальный зал 1')
            ->assertSee('Малый зал с очень длинным названием')
            ->assertSee(route('venues.show', $venue->routeIdentifier()), false)
            ->assertSee(route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]), false);

        $response->assertSee('Основной');
    }

    public function test_selected_court_photos_override_venue_gallery_and_empty_court_falls_back_to_venue_gallery(): void
    {
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $parentPhoto = $venue->media()->create([
            'collection' => 'gallery',
            'source' => 'upload',
            'disk' => 'public',
            'path' => 'venues/parent.webp',
            'mime' => 'image/webp',
            'size' => 100,
            'is_featured' => true,
            'sort_order' => 0,
        ]);

        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee($parentPhoto->publicUrl(), false);

        $second = VenueCourt::query()->create([
            'venue_id' => $venue->id,
            'name' => 'Зал 2',
            'alias' => 'zal-2',
            'sort_order' => 20,
            'is_primary' => false,
            'hoops_count' => 2,
            'supports_halves' => true,
            'allows_whole' => true,
            'allows_halves' => true,
        ]);

        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]))
            ->assertOk()
            ->assertSee($parentPhoto->publicUrl(), false);

        $courtPhoto = $second->media()->create([
            'collection' => 'gallery',
            'source' => 'upload',
            'disk' => 'public',
            'path' => 'venues/'.$venue->id.'/courts/'.$second->id.'/court.webp',
            'mime' => 'image/webp',
            'size' => 100,
            'is_featured' => true,
            'sort_order' => 0,
        ]);

        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]))
            ->assertOk()
            ->assertSee($courtPhoto->publicUrl(), false)
            ->assertDontSee($parentPhoto->publicUrl(), false);

        $this->assertNotNull($primary);
    }

    public function test_primary_court_has_its_own_url_and_general_venue_has_overview_selector(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $venue->courts()->create([
            'name' => 'Второй зал', 'alias' => 'second', 'sort_order' => 20,
            'allows_whole' => true,
        ]);

        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()->assertSee('Вся площадка')
            ->assertSee('data-venue-court-dropdown', false);

        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $primary->routeIdentifier()]))
            ->assertOk()->assertSee($primary->publicName())
            ->assertSee('data-venue-court-dropdown', false);
    }

    public function test_activity_endpoint_is_scoped_to_selected_court_and_keeps_legacy_public_events(): void
    {
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $second = VenueCourt::query()->create([
            'venue_id' => $venue->id,
            'name' => 'Зал 2',
            'alias' => 'zal-2',
            'sort_order' => 20,
            'is_primary' => false,
            'hoops_count' => 2,
            'supports_halves' => true,
            'allows_whole' => true,
            'allows_halves' => true,
        ]);

        $selectedEvent = $this->futureEvent($venue, 'Игра во втором зале', $second->id);
        $otherCourtEvent = $this->futureEvent($venue, 'Игра в основном зале', $primary->id);
        $legacyEvent = $this->futureEvent($venue, 'Старое мероприятие без зала', $primary->id);
        Event::query()->whereKey($legacyEvent->id)->update(['venue_court_id' => null]);
        $privateEvent = $this->futureEvent($venue, 'Закрытая тренировка', $second->id);
        $privateEvent->update(['visibility' => EventVisibilityEnum::PRIVATE]);

        $response = $this->getJson(route('venues.activities', [
            'venue' => $venue->routeIdentifier(),
            'court' => $second->routeIdentifier(),
        ]))->assertOk();

        $response
            ->assertJsonPath('venue_court_id', $second->id)
            ->assertJsonPath('venue_court_name', 'Зал 2')
            ->assertJsonFragment(['title' => $selectedEvent->title])
            ->assertJsonFragment(['title' => $legacyEvent->title])
            ->assertJsonMissing(['title' => $otherCourtEvent->title])
            ->assertJsonMissing(['title' => $privateEvent->title]);
    }

    public function test_mixed_indoor_and_outdoor_courts_are_reflected_in_venue_eyebrow(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $venue = Venue::factory()->create([
            'name' => 'Школа тестовая',
            'type' => VenueTypeEnum::SCHOOL,
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $primary = $venue->primaryCourt()->firstOrFail();
        $primary->update(['environment' => VenueCourtEnvironmentEnum::OUTDOOR]);
        $second = $venue->courts()->create([
            'name' => 'Школьный зал',
            'alias' => 'indoor-zone',
            'sort_order' => 20,
            'is_primary' => false,
            'environment' => VenueCourtEnvironmentEnum::INDOOR,
            'supports_halves' => false,
            'allows_whole' => true,
            'allows_halves' => false,
        ]);

        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Школа: крытый зал и уличный корт')
            ->assertSee('Крытая площадка')
            ->assertSee('Уличная площадка');

        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]))
            ->assertOk()
            ->assertSee('<h1 id="app-venue-title"><a class="app-venue-parent-link" href="'.route('venues.show', $venue->routeIdentifier()).'">Школа тестовая</a></h1>', false)
            ->assertDontSee('app-venue-intro__court-name');

        $second->delete();
        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Школа: уличный корт');

        $primary->update(['environment' => VenueCourtEnvironmentEnum::INDOOR]);
        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Школа: крытый зал');
    }

    public function test_legacy_court_aliases_are_backfilled_without_overwriting_explicit_or_unknown_types(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));

        $venue = Venue::factory()->create([
            'name' => 'Школа №1794',
            'type' => VenueTypeEnum::SCHOOL,
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $outdoor = $venue->primaryCourt()->firstOrFail();
        $outdoor->update(['name' => 'Уличная площадка', 'alias' => 'outdoor', 'environment' => null]);
        $indoor = $venue->courts()->create([
            'name' => 'Школьный зал',
            'alias' => 'indoor',
            'sort_order' => 20,
            'environment' => null,
            'allows_whole' => true,
        ]);
        $unknown = $venue->courts()->create([
            'name' => 'Дополнительная зона',
            'alias' => 'other',
            'sort_order' => 30,
            'environment' => null,
        ]);
        $otherVenue = Venue::factory()->create();
        $explicit = $otherVenue->primaryCourt()->firstOrFail();
        $explicit->update([
            'name' => 'Явно заданная уличная зона',
            'alias' => 'indoor',
            'environment' => VenueCourtEnvironmentEnum::OUTDOOR,
        ]);

        (require database_path('migrations/2026_10_25_000300_backfill_venue_court_environments_from_alias.php'))->up();

        $this->assertSame(VenueCourtEnvironmentEnum::OUTDOOR, $outdoor->refresh()->environment);
        $this->assertSame(VenueCourtEnvironmentEnum::INDOOR, $indoor->refresh()->environment);
        $this->assertNull($unknown->refresh()->environment);
        $this->assertSame(VenueCourtEnvironmentEnum::OUTDOOR, $explicit->refresh()->environment);

        $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Школа: крытый зал и уличный корт');
    }

    public function test_nearby_map_requires_bounded_radius_and_returns_only_close_confirmed_venues(): void
    {
        $home = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $near = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $far = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $blocked = Venue::factory()->create(['status' => VenueStatusEnum::BLOCKED]);
        foreach ([
            [$home, 55.7558, 37.6173],
            [$near, 55.7570, 37.6173],
            [$far, 55.8558, 37.6173],
            [$blocked, 55.7565, 37.6173],
        ] as [$venue, $lat, $lon]) {
            $venue->location->address()->update(['latitude' => $lat, 'longitude' => $lon]);
        }
        $route = route('venues.nearby-map', $home->routeIdentifier());
        $this->getJson($route.'?radius_km=0')->assertUnprocessable();
        $this->getJson($route.'?radius_km=11')->assertUnprocessable();
        $response = $this->getJson($route.'?radius_km=2')->assertOk();
        $ids = collect($response->json('venues'))->pluck('id')->all();
        $this->assertContains($near->id, $ids);
        $this->assertNotContains($far->id, $ids);
        $this->assertNotContains($blocked->id, $ids);
        $this->assertNotContains($home->id, $ids);
    }

    private function futureEvent(Venue $venue, string $title, int $courtId): Event
    {
        return Event::factory()->create([
            'venue_id' => $venue->id,
            'venue_court_id' => $courtId,
            'title' => $title,
            'type' => EventTypeEnum::TRAINING,
            'status' => EventStatusEnum::PUBLISHED,
            'visibility' => EventVisibilityEnum::PUBLIC,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
        ]);
    }
}
