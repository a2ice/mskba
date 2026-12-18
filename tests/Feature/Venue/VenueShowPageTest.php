<?php

namespace Tests\Feature\Venue;

use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\Profile;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Location\Domain\Models\Location;
use App\Modules\Location\Domain\Models\MetroLine;
use App\Modules\Location\Domain\Models\MetroStation;
use App\Modules\Media\Domain\Models\Media;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Amenity;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueReview;
use App\Modules\Venue\Domain\Models\VenueSchedule;
use App\Modules\Venue\Domain\Models\VenueScheduleException;
use App\Modules\Venue\Domain\Models\VenueScheduleInterval;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class VenueShowPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_public_venue_show_page_returns_not_found_error_page(): void
    {
        $this
            ->get(route('venues.show', 'missing-venue'))
            ->assertNotFound()
            ->assertSee('Площадка не найдена');
    }

    public function test_public_venue_show_page_renders_location_and_placeholder_sections(): void
    {
        config(['integrations.yandex.api_key' => null]);

        $location = Location::factory()->create();
        $location->address->update(['city' => 'Москва', 'street' => 'Тушинская улица', 'building' => '16А', 'full_address' => 'Москва, Тушинская улица, 16А']);
        $line = MetroLine::factory()->create([
            'name' => 'Серпуховско-Тимирязевская линия',
            'color' => '#9ca0a8',
        ]);
        $station = MetroStation::factory()->create([
            'metro_line_id' => $line->id,
            'name' => 'Верхние Лихоборы',
        ]);
        $location->metroStations()->attach($station->id);

        $venue = Venue::factory()->create([
            'location_id' => $location->id,
            'name' => 'Зал на Дубнинской',
            'alias' => 'na-dubninskoi',
            'type' => VenueTypeEnum::SPORTS_HALL,
            'status' => VenueStatusEnum::CONFIRMED,
            'short_description' => 'Баскетбольный зал для тренировок и игр.',
            'full_description' => 'Полное описание зала, покрытия и условий игры.',
            'raw_address' => 'Тушинская улица, 16А',
        ]);

        $this
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertSee('Зал на Дубнинской')
            ->assertSee('Баскетбольный зал для тренировок и игр.')
            ->assertSee('Полное описание зала, покрытия и условий игры.')
            ->assertSee('О площадке')
            ->assertDontSee('venue-hero__address-metro', false)
            ->assertSee('href="#address"', false)
            ->assertSee('href="#activities"', false)
            ->assertSee('Игры и мероприятия')
            ->assertSee('data-venue-mobile-nav', false)
            ->assertSee('section-sidebar-layout__mobile-sticky-navigation', false)
            ->assertSee('venue-mobile-sticky-nav', false)
            ->assertSee('data-venue-anchor-link', false)
            ->assertSee('data-quick-venue-map-open', false)
            ->assertSee('Маршрут')
            ->assertDontSee('Открыть в Яндекс Картах')
            ->assertDontSee('<dt>Индекс</dt>', false)
            ->assertSee('Площадки рядом')
            ->assertSee('data-venue-nearby-open', false)
            ->assertDontSee('data-venue-nearby-modal', false)
            ->assertSee('Тушинская улица, 16А')
            ->assertSee('Верхние Лихоборы')
            ->assertSee('title="Серпуховско-Тимирязевская линия"', false)
            ->assertDontSee('venue-metro__line', false)
            ->assertSee('Опции')
            ->assertSee('Расписание')
            ->assertSee('Посты')
            ->assertSee('Отзывы')
            ->assertSee('Открыта')
            ->assertSee('Не установлено')
            ->assertDontSee('Свободные слоты появятся')
            ->assertSee('Онлайн-бронирование через портал недоступно.')
            ->assertDontSee('data-venue-occupancy-modal', false)
            ->assertDontSee('data-venue-occupancy-day', false)
            ->assertSee('venue-star-rating', false)
            ->assertSee('venue-star-rating__compact', false)
            ->assertDontSee('venue-booking-action__icon', false)
            ->assertDontSee('aria-label="Забронировать"', false)
            ->assertSee('venue-heading-status--confirmed', false)
            ->assertSee('ti-check', false)
            ->assertSee('Статус площадки: Подтверждён')
            ->assertDontSee('venue-pill venue-pill--muted', false)
            ->assertSee('data-venue-hero-image', false)
            ->assertDontSee('data-venue-hero-thumbnail', false)
            ->assertDontSee('venue-hero-thumbnail', false)
            ->assertDontSee('venue-hero__placeholder-content', false)
            ->assertSee('Ключ Яндекс Карт не настроен.');
    }

    public function test_public_venue_show_page_renders_yandex_map_container_when_coordinates_and_api_key_exist(): void
    {
        config(['integrations.yandex.api_key' => 'test-yandex-key']);

        $location = Location::factory()->create();
        $venue = Venue::factory()->create([
            'location_id' => $location->id,
            'name' => 'Площадка с картой',
            'alias' => 'venue-with-map',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $this
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertSee('data-venue-map', false)
            ->assertSee('data-yandex-map-api-key="test-yandex-key"', false)
            ->assertSee('data-latitude="'.$location->address->latitude.'"', false)
            ->assertSee('data-longitude="'.$location->address->longitude.'"', false)
            ->assertSee('data-venue-map-fallback', false)
            ->assertSee('hidden', false);
    }

    public function test_public_venue_show_page_exposes_nearest_confirmed_venues_to_the_map(): void
    {
        config(['integrations.yandex.api_key' => 'test-yandex-key']);

        $currentLocation = Location::factory()->create();
        $currentLocation->address->update(['latitude' => 55.7500000, 'longitude' => 37.6200000]);
        $current = Venue::factory()->create([
            'location_id' => $currentLocation->id,
            'name' => 'Текущая площадка',
            'alias' => 'current-map-venue',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $nearby = collect([
            ['Ближайшая 1', 'nearby-1', 55.7510000, 37.6200000],
            ['Ближайшая 2', 'nearby-2', 55.7490000, 37.6200000],
            ['Ближайшая 3', 'nearby-3', 55.7500000, 37.6220000],
        ])->map(function (array $data): Venue {
            [$name, $alias, $latitude, $longitude] = $data;
            $location = Location::factory()->create();
            $location->address->update(compact('latitude', 'longitude'));

            return Venue::factory()->create([
                'location_id' => $location->id,
                'name' => $name,
                'alias' => $alias,
                'status' => VenueStatusEnum::CONFIRMED,
            ]);
        });

        $hiddenLocation = Location::factory()->create();
        $hiddenLocation->address->update(['latitude' => 55.7501000, 'longitude' => 37.6200000]);
        $hidden = Venue::factory()->create([
            'location_id' => $hiddenLocation->id,
            'name' => 'Неподтверждённая рядом',
            'alias' => 'hidden-nearby',
            'status' => VenueStatusEnum::UNCONFIRMED,
        ]);

        $response = $this->get(route('venues.show', $current->routeIdentifier()))
            ->assertOk()
            ->assertSee('data-venue-nearby-points', false)
            ->assertDontSee(str_replace('/', '\\/', route('venues.preview', $hidden->routeIdentifier())), false);

        foreach ($nearby as $venue) {
            $response->assertSee(str_replace('/', '\\/', route('venues.preview', $venue->routeIdentifier())), false);
        }
    }

    public function test_unconfirmed_active_venue_is_open_without_schedule(): void
    {
        $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
        $venue = Venue::factory()->create([
            'created_by_actor_id' => app(CurrentActorResolver::class)->resolve($owner, null)->id,
            'status' => VenueStatusEnum::UNCONFIRMED,
        ]);

        $this
            ->actingAs($owner)
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertSee('Открыта')
            ->assertSee('Не установлено')
            ->assertSee('venue-heading-status--unconfirmed', false)
            ->assertSee('ti-clock', false)
            ->assertSee('data-tooltip-variant="title"', false);
    }

    public function test_temporarily_closed_venue_is_closed_even_during_working_hours(): void
    {
        Carbon::setTestNow('2026-06-15 10:00:00');

        try {
            $venue = Venue::factory()->create([
                'status' => VenueStatusEnum::CONFIRMED,
                'operational_status' => VenueOperationalStatusEnum::TEMPORARILY_CLOSED,
            ]);
            $schedule = VenueSchedule::factory()->for($venue)->create(['timezone' => 'Europe/Moscow']);
            VenueScheduleInterval::factory()->for($schedule, 'schedule')->create([
                'day_of_week' => 1,
                'starts_at' => '09:00',
                'ends_at' => '22:00',
            ]);

            $this->get(route('venues.show', $venue->routeIdentifier()))
                ->assertOk()
                ->assertSee('Закрыта')
                ->assertSee('09:00–22:00');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_venue_show_page_renders_featured_media_as_hero_slider_and_modal(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Площадка с фото',
            'alias' => 'venue-with-media',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        Media::factory()->for($venue, 'mediable')->create([
            'collection' => 'gallery',
            'disk' => 'public',
            'path' => 'venues/main-photo.jpg',
            'title' => 'Главное фото',
            'description' => 'Вид на игровую площадку',
            'is_featured' => true,
            'sort_order' => 10,
        ]);
        Media::factory()->for($venue, 'mediable')->create([
            'collection' => 'gallery',
            'disk' => 'public',
            'path' => 'venues/second-photo.jpg',
            'title' => 'Второе фото',
            'is_featured' => false,
            'sort_order' => 20,
        ]);

        $this
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertDontSee('<h2>Галерея</h2>', false)
            ->assertSee('/storage/venues/main-photo.jpg', false)
            ->assertSee('/storage/venues/second-photo.jpg', false)
            ->assertSee('Главное фото')
            ->assertSee('Вид на игровую площадку')
            ->assertSee('data-venue-gallery-item', false)
            ->assertSee('data-venue-gallery-modal', false)
            ->assertSee('data-venue-gallery-prev', false)
            ->assertSee('data-venue-gallery-next', false)
            ->assertSee('data-venue-hero-prev', false)
            ->assertSee('data-venue-hero-next', false)
            ->assertDontSee('2 фото');
    }

    public function test_public_venue_sections_and_navigation_follow_the_product_order(): void
    {
        $venue = Venue::factory()->create([
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $html = $this
            ->get(route('venues.show', $venue->routeIdentifier()))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('href="#gallery"', $html);
        $this->assertStringContainsString('href="#activities"', $html);
        $this->assertTrue(strpos($html, 'id="address"') < strpos($html, 'id="activities"'));
        $this->assertTrue(strpos($html, 'id="activities"') < strpos($html, 'id="amenities"'));
    }

    public function test_venue_heading_is_only_shortened_after_thirty_characters(): void
    {
        $longName = 'Площадка с очень длинным понятным названием';
        $venue = Venue::factory()->create([
            'name' => $longName,
            'alias' => 'venue-with-long-name',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $longResponse = $this->get(route('venues.show', $venue->alias))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<h1[^>]*title="'.preg_quote($longName, '/').'"[^>]*>\s*'.preg_quote(mb_substr($longName, 0, 30).'…', '/').'\s*<\/h1>/',
            $longResponse->getContent(),
        );

        $shortName = str_repeat('А', 30);
        $shortVenue = Venue::factory()->create([
            'name' => $shortName,
            'alias' => 'venue-with-short-name',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);

        $shortResponse = $this->get(route('venues.show', $shortVenue->alias))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<h1(?![^>]*title=)[^>]*>\s*'.preg_quote($shortName, '/').'\s*<\/h1>/',
            $shortResponse->getContent(),
        );
    }

    public function test_public_venue_show_page_renders_active_amenities(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Площадка с опциями',
            'alias' => 'venue-with-amenities',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $activeAmenity = Amenity::factory()->create([
            'name' => 'Раздевалки',
            'alias' => 'locker-rooms',
            'description' => 'Есть отдельные мужские и женские раздевалки.',
            'icon' => 'ti-shirt',
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $inactiveAmenity = Amenity::factory()->create([
            'name' => 'Скрытая опция',
            'alias' => 'hidden-amenity',
            'is_active' => false,
        ]);

        $venue->amenities()->attach($activeAmenity->id, [
            'note' => 'Доступны перед тренировкой и после игры.',
        ]);
        $venue->amenities()->attach($inactiveAmenity->id);

        $this
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertSee('Раздевалки')
            ->assertSee('Доступны перед тренировкой и после игры.')
            ->assertSee('ti-shirt', false)
            ->assertSee('1 опций')
            ->assertDontSee('Скрытая опция');
    }

    public function test_public_venue_show_page_renders_schedule_intervals(): void
    {
        Carbon::setTestNow('2026-06-15 10:00:00 Europe/Moscow');

        try {
            $venue = Venue::factory()->create([
                'name' => 'Площадка с расписанием',
                'alias' => 'venue-with-schedule',
                'status' => VenueStatusEnum::CONFIRMED,
            ]);
            $schedule = VenueSchedule::factory()->for($venue)->create([
                'timezone' => 'Europe/Moscow',
            ]);

            VenueScheduleInterval::factory()->for($schedule, 'schedule')->create([
                'day_of_week' => 1,
                'starts_at' => '10:00',
                'ends_at' => '12:30',
                'sort_order' => 10,
            ]);
            VenueScheduleInterval::factory()->for($schedule, 'schedule')->create([
                'day_of_week' => 3,
                'starts_at' => '18:00',
                'ends_at' => '21:00',
                'sort_order' => 10,
            ]);

            $response = $this
                ->get(route('venues.show', $venue->alias))
                ->assertOk()
                ->assertSee('Расписание')
                ->assertSee('Недельный график')
                ->assertSee('Открыта')
                ->assertSee('10:00–12:30')
                ->assertSee('Смотреть расписание')
                ->assertSee('Режим работы залов и кортов с учётом исключений.')
                ->assertSee('Онлайн-бронирование через портал недоступно.')
                ->assertSee('Пн')
                ->assertSee('Ср')
                ->assertSee('18:00–21:00')
                ->assertDontSee('data-venue-day-card', false)
                ->assertDontSee('data-venue-day-modal', false)
                ->assertDontSee('data-venue-rental-cell-open', false);

            $html = $response->getContent();

            $this->assertDoesNotMatchRegularExpression(
                '/data-label="\\d{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)"/',
                $html,
            );
            $this->assertDoesNotMatchRegularExpression(
                '/data-weekday="(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)"/',
                $html,
            );

            Carbon::setTestNow('2026-06-15 13:00:00 Europe/Moscow');

            $this
                ->get(route('venues.show', $venue->alias))
                ->assertOk()
                ->assertSee('Закрыта')
                ->assertSee('10:00–12:30');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_date_exception_overrides_regular_schedule_on_public_page(): void
    {
        Carbon::setTestNow('2026-06-15 10:00:00');

        try {
            $venue = Venue::factory()->create(['status' => VenueStatusEnum::CONFIRMED]);
            $schedule = VenueSchedule::factory()->for($venue)->create(['timezone' => 'Europe/Moscow']);
            VenueScheduleInterval::factory()->for($schedule, 'schedule')->create([
                'day_of_week' => 1, 'starts_at' => '08:00', 'ends_at' => '22:00',
            ]);
            VenueScheduleException::query()->create([
                'venue_schedule_id' => $schedule->id, 'date' => '2026-06-15', 'is_closed' => true,
            ]);

            $this->get(route('venues.show', $venue->routeIdentifier()))
                ->assertOk()
                ->assertSee('Закрыта')
                ->assertSee('Закрыто');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_occupancy_popup_renders_bookable_rtc_cells_from_schedule(): void
    {
        Carbon::setTestNow('2026-09-14 08:00:00 Europe/Moscow');
        config()->set('features.venue_rental.rental_flow', true);

        try {
            $owner = User::factory()->create(['status' => UserStatusEnum::CONFIRMED]);
            $venue = Venue::factory()->create([
                'status' => VenueStatusEnum::CONFIRMED,
                'operational_status' => VenueOperationalStatusEnum::ACTIVE,
            ]);
            $schedule = VenueSchedule::factory()->for($venue)->create(['timezone' => 'Europe/Moscow']);
            VenueScheduleInterval::factory()->for($schedule, 'schedule')->create([
                'day_of_week' => 1, 'starts_at' => '10:00', 'ends_at' => '12:00',
            ]);
            VenueBookingPolicy::query()->create([
                'venue_id' => $venue->id, 'version' => 1, 'is_enabled' => true,
                'allows_whole' => true, 'allows_halves' => false,
                'minimum_duration_minutes' => 60, 'maximum_duration_minutes' => 180,
                'time_step_minutes' => 30, 'minimum_lead_time_minutes' => 30,
                'maximum_advance_days' => 90, 'currency' => 'RUB',
                'whole_price_per_step_minor' => 50000, 'half_price_per_step_minor' => null,
                'hold_duration_minutes' => 15, 'requires_payment' => true,
                'payment_window_minutes' => 30, 'quote_validity_minutes' => 15,
                'published_by_user_id' => $owner->id, 'published_at' => now(), 'active_marker' => true,
            ]);

            $this->get(route('venues.show', $venue->routeIdentifier()))
                ->assertOk()
                ->assertSee('data-venue-rental-timeline', false)
                ->assertSee('data-start="10:00"', false)
                ->assertSee('data-end="10:30"', false)
                ->assertSee('data-available-minutes="120"', false)
                ->assertSee('Забронировать')
                ->assertDontSee('Свободно · Забронировать')
                ->assertSee('"wholePricePerStepMinor":50000', false)
                ->assertSee('data-venue-booking-auth', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_venue_show_page_renders_published_reviews_and_rating(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Площадка с отзывами',
            'alias' => 'venue-with-reviews',
            'status' => VenueStatusEnum::CONFIRMED,
        ]);
        $author = User::factory()->create([
            'username' => 'review_author',
        ]);
        Profile::factory()->for($author)->create([
            'first_name' => 'Иван',
            'last_name' => 'Петров',
        ]);

        VenueReview::factory()->for($venue)->for($author)->create([
            'rating' => 5,
            'body' => 'Хороший паркет и удобные раздевалки.',
            'is_published' => true,
            'published_at' => '2026-06-14 12:00:00',
        ]);
        VenueReview::factory()->for($venue)->create([
            'rating' => 3,
            'body' => 'Нормальный зал для тренировок.',
            'is_published' => true,
            'published_at' => '2026-06-13 12:00:00',
        ]);
        VenueReview::factory()->for($venue)->create([
            'rating' => 1,
            'body' => 'Этот отзыв еще не опубликован.',
            'is_published' => false,
            'published_at' => null,
        ]);

        $this
            ->get(route('venues.show', $venue->alias))
            ->assertOk()
            ->assertSee('Отзывы')
            ->assertSee('4,0')
            ->assertSee('width: 80%', false)
            ->assertSee('title="Рейтинг: 4,0 из 5"', false)
            ->assertSee('data-tooltip-variant="title"', false)
            ->assertSee('2 оценок')
            ->assertSee('Иван Петров')
            ->assertSee('14 июн 2026')
            ->assertSee('Хороший паркет и удобные раздевалки.')
            ->assertSee('Нормальный зал для тренировок.')
            ->assertDontSee('Этот отзыв еще не опубликован.')
            ->assertDontSee('14 Jun 2026');
    }
}
