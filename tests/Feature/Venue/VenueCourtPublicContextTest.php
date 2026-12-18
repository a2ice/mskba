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

    public function test_r57_public_scene_uses_only_selected_court_and_its_visual_media(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        \Illuminate\Support\Facades\View::getFinder()->flush();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update([
            'environment' => 'indoor', 'length_meters' => 30, 'width_meters' => 18, 'ceiling_height_meters' => 8,
            'hoops_count' => 2, 'marking_condition' => 'good',
            'visual_settings' => [
                'center_circle' => 'outline', 'three_point' => false, 'key_marking' => false, 'bench_position' => 'short',
                'line_color' => '#123456', 'key_line_color' => '#abcdef', 'free_throw_inner' => 'dashed',
                'inner_marking' => 'rectangle', 'inner_marking_length' => 18, 'inner_marking_width' => 9,
                'entrance' => ['enabled' => true, 'wall' => 'long_1', 'width_meters' => 1.2, 'height_meters' => 2.1, 'position_percent' => 75],
                'walls' => ['long_1' => ['mode' => 'two', 'bottom_color' => '#111111', 'top_color' => '#ffffff', 'bottom_percent' => 40]],
                'banner' => ['mode' => 'text', 'wall' => 'long_1', 'width_meters' => 4, 'height_meters' => 1,
                    'text' => 'Public court', 'background_mode' => 'transparent', 'text_color' => '#ffffff'],
                'center_logo' => ['enabled' => true, 'background_mode' => 'transparent', 'circle_size' => 3.6,
                    'logo_scale' => 150, 'rotation_deg' => 45, 'allow_overflow' => true],
            ],
        ]);
        $court->media()->create(['collection' => 'court_center_logo', 'source' => 'upload', 'disk' => 'public',
            'path' => 'court-test/selected-logo.webp', 'mime' => 'image/webp', 'sort_order' => 0]);
        $other = VenueCourt::query()->create(['venue_id' => $venue->id, 'name' => 'Other hall', 'alias' => 'other',
            'environment' => 'outdoor', 'hoops_count' => 1, 'sort_order' => 20, 'is_primary' => false]);
        $other->media()->create(['collection' => 'court_center_logo', 'source' => 'upload', 'disk' => 'public',
            'path' => 'court-test/other-logo.webp', 'mime' => 'image/webp', 'sort_order' => 0]);
        $response = $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $court->routeIdentifier()]))
            ->assertOk()->assertSee('data-public-court-scene', false)->assertDontSee('other-logo.webp');
        preg_match('~<script type="application/json" data-court-scene-config>(.*?)</script>~s', $response->getContent(), $matches);
        $config = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(30, $config['L']);
        $this->assertSame('good', $config['marking']);
        $this->assertSame('#111111', $config['walls']['long_1']['bottomColor']);
        $this->assertSame('Public court', $config['banner']['text']);
        $this->assertSame('/storage/court-test/selected-logo.webp', $config['centerLogo']['url']);
        $this->assertSame(45, $config['centerLogo']['rotation']);
        $this->assertSame('outline', $config['centerCircle']);
        $this->assertFalse($config['threePoint']);
        $this->assertFalse($config['keyMarking']);
        $this->assertSame('short', $config['benchPosition']);
        $this->assertSame('#123456', $config['threePointColor']);
        $this->assertSame('#abcdef', $config['keyLineColor']);
        $this->assertSame('dashed', $config['freeThrowInner']);
        $this->assertSame('rectangle', $config['innerMarking']);
        $this->assertEquals(18, $config['innerMarkingLength']);
        $this->assertSame('long_1', $config['entrance']['wall']);
        $this->assertEquals(1.2, $config['entrance']['width']);
        $this->assertSame(75, $config['entrance']['position']);
        $response->assertSee('data-public-scene-expand', false)
            ->assertSee('data-public-scene-static', false)
            ->assertDontSee('data-court-game-id=', false)
            ->assertSee(route('venues.courts.3d', [$venue->routeIdentifier(), $court->routeIdentifier()]));
        $this->get(route('venues.courts.3d', [$venue->routeIdentifier(), $court->routeIdentifier()]))
            ->assertOk()->assertSee('data-court-game-id="'.$court->id.'"', false);
        $this->get(route('venues.show', $venue->routeIdentifier()))->assertOk()
            ->assertSee('data-public-scene-static', false)
            ->assertDontSee('data-court-game-id=', false)
            ->assertDontSee('data-court-game-players', false);
        $this->get(route('venues.courts.show', [$venue->routeIdentifier(), $other->routeIdentifier()]))->assertOk()
            ->assertSee('data-public-court-scene', false)->assertDontSee('Схематичная модель')
            ->assertDontSee('selected-logo.webp')->assertDontSee('other-logo.webp');
    }

    public function test_r59_compact_court_summary_omits_price_and_duplicate_labels(): void
    {
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        \Illuminate\Support\Facades\View::getFinder()->flush();
        $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
        $court = $venue->primaryCourt()->firstOrFail();
        $court->update(['environment' => 'indoor', 'surface_type' => VenueSurfaceTypeEnum::PARQUET,
            'hoops_count' => 2, 'requires_payment' => true, 'requires_booking' => true,
            'requires_booking_approval' => true, 'whole_price_per_step_minor' => 350000,
            'time_step_minutes' => 30]);
        \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::query()->create([
            'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true, 'allows_whole' => true,
            'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 480,
            'time_step_minutes' => 60, 'currency' => 'RUB', 'whole_price_per_step_minor' => 100000,
            'hold_duration_minutes' => 30, 'requires_payment' => true, 'payment_window_minutes' => 30,
            'published_by_user_id' => \App\Modules\Identity\Domain\Models\User::factory()->create()->id,
            'published_at' => now(), 'active_marker' => true,
        ]);
        $url = route('venues.courts.show', [$venue->routeIdentifier(), $court->routeIdentifier()]);
        $html = $this->get($url)->assertOk()->getContent();
        preg_match('~<dl class="app-venue-court-properties">(.*?)</dl>~s', $html, $matches);
        $facts = $matches[1];
        $this->assertStringContainsString('<dt>Покрытие</dt><dd>Паркет</dd>', $facts);
        $this->assertStringContainsString('<dt>Колец</dt><dd>2</dd>', $facts);
        $this->assertStringContainsString('<dt>Доступ</dt><dd>Платно</dd>', $facts);
        $this->assertStringNotContainsString('<dt>Стоимость</dt>', $facts);
        $this->assertStringNotContainsString('3 500 руб. / 30 мин', $facts);
        foreach (['Необходимо бронирование', 'Подтверждение', 'Базовая цена', 'RUB'] as $label) {
            $this->assertStringNotContainsString($label, $facts);
        }
        $court->update(['requires_payment' => false]);
        $html = $this->get($url)->assertOk()->getContent();
        preg_match('~<dl class="app-venue-court-properties">(.*?)</dl>~s', $html, $matches);
        $this->assertStringContainsString('<dt>Доступ</dt><dd>Бесплатно</dd>', $matches[1]);
        $this->assertStringNotContainsString('<dt>Стоимость</dt>', $matches[1]);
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

        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(\App\Presentation\Theming\ThemeResolver::class);
        \Illuminate\Support\Facades\View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        \Illuminate\Support\Facades\View::getFinder()->flush();
        $past = $this->futureEvent($venue, 'Completed activity fixture', $second->id);
        $past->update(['starts_at' => now()->subDay(), 'ends_at' => now()->subHour()]);
        $this->get(route('venues.courts.show', [
            $venue->routeIdentifier(), $second->routeIdentifier(), 'venue_events_fragment' => 1,
        ]))->assertOk()
            ->assertSee($selectedEvent->title)
            ->assertSee($legacyEvent->title)
            ->assertSee(route('events.show', $selectedEvent->routeIdentifier()))
            ->assertDontSee($otherCourtEvent->title)
            ->assertDontSee($privateEvent->title)
            ->assertDontSee($past->title);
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

        $response = $this->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->assertSee('Школа: крытый зал и уличный корт')
            ->assertSee('app-venue-court-summary-text', false)
            ->assertSee('href="'.route('venues.courts.show', [$venue->routeIdentifier(), $second->routeIdentifier()]).'">1 крытый зал</a>', false)
            ->assertSee('href="'.route('venues.courts.show', [$venue->routeIdentifier(), $primary->routeIdentifier()]).'">1 уличный корт</a>', false);

        $summary = explode('<p class="app-venue-court-summary-text">', $response->getContent(), 2)[1] ?? '';
        $summary = explode('</p>', $summary, 2)[0];
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($summary)));
        $this->assertMatchesRegularExpression('/^На площадке «Школа тестовая» есть 1 (?:крытый зал и 1 уличный корт|уличный корт и 1 крытый зал)\. /u', $text);
        $css = file_get_contents(resource_path('themes/mskba_app/css/venue-detail.css'));
        $this->assertMatchesRegularExpression('/#app-venue-about \.app-venue-court-summary-text\{[^}]*white-space:normal/', $css);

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
