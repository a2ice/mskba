<?php

namespace Tests\Feature\Content;

use App\Modules\Content\Domain\Models\ContentItem;
use App\Modules\Event\Domain\Enums\EventTypeEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Tournament\Domain\Models\Tournament;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class UnifiedAppCategoryCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'themes.active' => 'mskba_app',
            'features.sports_sections.enabled' => true,
            'seo.indexable_hosts' => ['mskba.ru', 'www.mskba.ru'],
        ]);
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
        $this->withoutVite();
    }

    public function test_all_seven_catalogs_use_one_app_theme_category_layout(): void
    {
        foreach ([
            ['url' => route('venues'), 'heading' => 'Площадки'],
            ['url' => route('shop.index'), 'heading' => 'Магазин'],
            ['url' => route('news.index'), 'heading' => 'Новости', 'view' => 'list'],
            ['url' => route('events.index'), 'heading' => 'Мероприятия'],
            ['url' => route('tournaments.index'), 'heading' => 'Турниры'],
            ['url' => route('sports-sections.index'), 'heading' => 'Секции'],
            ['url' => route('leagues.index'), 'heading' => 'Лиги'],
        ] as $catalog) {
            $this->get($catalog['url'])
                ->assertOk()
                ->assertSee('data-default-category', false)
                ->assertSee('data-default-category-view="'.($catalog['view'] ?? 'cards').'"', false)
                ->assertSee('data-default-category-results="'.($catalog['view'] ?? 'cards').'"', false)
                ->assertSee('app-catalog-tools__views', false)
                ->assertSee($catalog['heading'])
                ->assertSee('id="mskba-app"', false)
                ->assertDontSee('MSKBA App theme');
        }

        $this->assertSame('mskba_app', app(ThemeResolver::class)->active());
        $this->assertTrue(View::exists('theme::layouts.category'));
    }

    public function test_compact_toolbar_search_belongs_to_the_desktop_filter_form(): void
    {
        foreach ([
            ['url' => route('shop.index'), 'form' => 'shop-filters-desktop'],
            ['url' => route('news.index'), 'form' => 'news-category-filter-desktop'],
            ['url' => route('events.index'), 'form' => 'events-category-filter-desktop'],
            ['url' => route('tournaments.index'), 'form' => 'tournaments-category-filter-desktop'],
            ['url' => route('sports-sections.index'), 'form' => 'sections-category-filter-desktop'],
            ['url' => route('leagues.index'), 'form' => 'leagues-category-filter-desktop'],
            ['url' => route('participants.index'), 'form' => 'participants-category-filter-desktop'],
            ['url' => route('participants.players'), 'form' => 'participants-category-filter-desktop'],
            ['url' => route('participants.coaches'), 'form' => 'participants-category-filter-desktop'],
            ['url' => route('teams.index'), 'form' => 'teams-category-filter-desktop'],
        ] as $catalog) {
            $this->get($catalog['url'])->assertOk()
                ->assertSee('app-category-toolbar--compact', false)
                ->assertSee('form="'.$catalog['form'].'"', false)
                ->assertSee('id="'.$catalog['form'].'"', false)
                ->assertSee('app-catalog-tools__reset', false);
        }
    }

    public function test_venue_infinite_scroll_and_shop_card_hooks_survive_shared_layout(): void
    {
        $this->get(route('venues'))
            ->assertOk()
            ->assertSee('data-venue-infinite-catalog', false)
            ->assertSee('data-venue-items', false)
            ->assertSee('data-venue-sentinel', false)
            ->assertSee('id="venue-catalog-title"', false);

        $this->get(route('shop.index'))
            ->assertOk()
            ->assertSee('app-shop__products', false)
            ->assertSee('shop-filters-desktop', false)
            ->assertSee('shop-filters-mobile', false)
            ->assertSee('id="app-shop-title"', false);
    }

    public function test_filter_controls_match_guideline_and_have_mobile_equivalents(): void
    {
        foreach ([
            ['url' => route('news.index'), 'prefix' => 'news'],
            ['url' => route('events.index'), 'prefix' => 'events'],
            ['url' => route('tournaments.index'), 'prefix' => 'tournaments'],
            ['url' => route('sports-sections.index'), 'prefix' => 'sections'],
            ['url' => route('leagues.index'), 'prefix' => 'leagues'],
        ] as $catalog) {
            $this->get($catalog['url'])
                ->assertOk()
                ->assertSee('select-control', false)
                ->assertSee($catalog['prefix'].'-category-filter-desktop', false)
                ->assertSee($catalog['prefix'].'-category-filter-mobile', false)
                ->assertSee('app-category__mobile-filters', false)
                ->assertSee('app-category__layout', false);
        }
    }

    public function test_cards_and_list_use_same_layout_and_preserve_query_on_switch(): void
    {
        foreach ([
            route('news.index', ['type' => 'material', 'view' => 'list']),
            route('events.index', ['type' => 'game', 'view' => 'list']),
            route('tournaments.index', ['period' => 'upcoming', 'view' => 'list']),
            route('sports-sections.index', ['recruiting' => 1, 'view' => 'list']),
            route('leagues.index', ['status' => 'archived', 'view' => 'list']),
        ] as $url) {
            $response = $this->get($url)->assertOk()
                ->assertSee('data-default-category-view="list"', false)
                ->assertSee('data-default-category-results="list"', false)
                ->assertSee('app-category__items--list', false);
            if (! str_contains($url, '/feed')) {
                $response->assertSee('name="view" value="list"', false);
            }
        }
    }

    public function test_news_defaults_to_list_and_cards_are_explicit(): void
    {
        $this->get(route('news.index'))->assertOk()
            ->assertSee('data-default-category-view="list"', false)
            ->assertSee('href="'.route('news.index', ['view' => 'cards']).'"', false)
            ->assertDontSee('name="view" value="list"', false);
        $this->get(route('news.index', ['view' => 'cards']))->assertOk()
            ->assertSee('data-default-category-view="cards"', false)
            ->assertSee('name="view" value="cards"', false);
        $this->get(route('news.index', ['view' => 'list']))->assertOk()
            ->assertSee('data-default-category-view="list"', false)
            ->assertDontSee('name="view" value="list"', false);
    }

    public function test_news_search_and_type_filter_real_records_only(): void
    {
        $owner = User::factory()->create();
        foreach ([
            ['title' => 'Уникальный мяч в новости', 'type' => 'material', 'alias' => 'unique-ball-news'],
            ['title' => 'Другая публикация', 'type' => 'user', 'alias' => 'another-news'],
        ] as $item) {
            ContentItem::query()->create([
                'created_by_user_id' => $owner->id,
                'updated_by_user_id' => $owner->id,
                'status' => 'published',
                'short_description' => 'Описание из базы.',
                'full_description' => 'Содержимое из базы.',
                'publish_in_feed' => true,
                'publish_in_telegram' => false,
                'feed_published_at' => now()->subDay(),
                ...$item,
            ]);
        }

        $this->get(route('news.index', ['q' => 'мяч', 'type' => 'material']))
            ->assertOk()
            ->assertSee('Уникальный мяч в новости')
            ->assertDontSee('Другая публикация')
            ->assertSee(route('news.show', 'unique-ball-news'), false);

        $this->get(route('news.show', 'unique-ball-news'))->assertOk()
            ->assertSee('id="news-article"', false)
            ->assertSee('news-category-filter-desktop', false)
            ->assertSee('news-category-filter-mobile', false)
            ->assertSee('app-news-meta', false)
            ->assertSee('id="news-comments"', false)
            ->assertSee('data-news-count="views"', false)
            ->assertSee('data-favorite-type="content"', false)
            ->assertSee('Расширенные фильтры')
            ->assertDontSee('aria-label="Вернуться к новостям"', false);

        $this->get(route('news.index', ['q' => 'отсутствует']))
            ->assertOk()
            ->assertSee('Публикации не найдены');
    }

    public function test_system_updates_are_accessible_only_from_their_sidebar_category(): void
    {
        $owner = User::factory()->create();
        foreach ([
            ['title' => 'Обычная новость о турнире', 'type' => 'material', 'alias' => 'general-feed-tournament'],
            ['title' => 'Системная запись об обновлении', 'type' => 'system_update', 'alias' => 'system-update-feed-visibility'],
        ] as $item) {
            ContentItem::query()->create([
                'created_by_user_id' => $owner->id,
                'updated_by_user_id' => $owner->id,
                'status' => 'published',
                'short_description' => 'Описание публикации.',
                'full_description' => 'Текст публикации.',
                'publish_in_feed' => true,
                'publish_in_telegram' => false,
                'feed_published_at' => now()->subMinute(),
                ...$item,
            ]);
        }

        $general = $this->get(route('news.index'))
            ->assertOk()
            ->assertSee('Обычная новость о турнире')
            ->assertDontSee('Системная запись об обновлении')
            ->assertSee('href="'.route('news.index', ['type' => 'system_update']).'"', false);
        $this->assertStringNotContainsString('<option value="system_update"', $general->getContent());

        $this->get(route('news.index', ['q' => 'Системная запись']))
            ->assertOk()
            ->assertDontSee('Системная запись об обновлении');

        $updates = $this->get(route('news.index', ['type' => 'system_update']))
            ->assertOk()
            ->assertSee('Системная запись об обновлении')
            ->assertDontSee('Обычная новость о турнире')
            ->assertSee('name="type" value="system_update"', false);
        $this->assertStringNotContainsString('<option value="system_update"', $updates->getContent());

        $this->get(route('news.index', ['type' => 'system_update', 'q' => 'Системная запись']))
            ->assertOk()
            ->assertSee('Системная запись об обновлении');

        $this->get(route('news.show', 'system-update-feed-visibility'))
            ->assertOk()
            ->assertSee('Системная запись об обновлении');
    }

    public function test_event_type_filter_and_tournament_section_data_use_live_models(): void
    {
        Event::factory()->create([
            'type' => EventTypeEnum::GAME,
            'title' => 'Открытая игра категории',
            'ends_at' => now()->addDays(3),
        ]);
        Event::factory()->create([
            'type' => EventTypeEnum::GAME_TRAINING,
            'title' => 'Игровая тренировка категории',
            'ends_at' => now()->addDays(3),
        ]);

        $this->get(route('events.index', ['type' => 'games']))
            ->assertStatus(301)->assertRedirect(route('events.index', ['type' => 'game']));
        $this->get(route('events.index'))
            ->assertOk()
            ->assertSee('Открытая игра категории')
            ->assertSee('Игровая тренировка категории');

        $this->get(route('events.index', ['type' => EventTypeEnum::GAME->value]))
            ->assertOk()
            ->assertSee('Открытая игра категории')
            ->assertDontSee('Игровая тренировка категории');

        $tournament = Tournament::factory()->create(['title' => 'Турнир единого каталога']);
        $this->get(route('tournaments.index'))
            ->assertOk()
            ->assertSee('Турнир единого каталога')
            ->assertSee(route('tournaments.show', $tournament->routeIdentifier()), false);

        $section = SportsSection::factory()->create([
            'name' => 'Секция единого каталога',
            'status' => SportsSectionStatusEnum::ACTIVE,
        ]);
        $this->get(route('sports-sections.index'))
            ->assertOk()
            ->assertSee('Секция единого каталога')
            ->assertSee(route('sports-sections.show', $section), false);
    }

    public function test_event_catalog_dates_are_authoritative_and_count_matches_results(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 12:00:00', 'Europe/Moscow'));
        foreach ([
            ['Прошлая игра диапазона', '2026-11-28 15:00:00', EventTypeEnum::GAME],
            ['Текущая игра диапазона', '2026-12-01 15:00:00', EventTypeEnum::GAME],
            ['Последняя игра месяца', '2026-12-31 15:00:00', EventTypeEnum::GAME],
            ['За пределами месяца', '2027-01-01 15:00:00', EventTypeEnum::GAME],
            ['Тренировка диапазона', '2026-12-15 15:00:00', EventTypeEnum::TRAINING],
        ] as [$title, $date, $type]) {
            $start = \Illuminate\Support\Carbon::parse($date, 'Europe/Moscow')->utc();
            Event::factory()->create(['title' => $title, 'type' => $type, 'starts_at' => $start,
                'ends_at' => $start->copy()->addHour(),
                'status' => \App\Modules\Event\Domain\Enums\EventStatusEnum::PUBLISHED,
                'visibility' => \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC]);
        }
        $this->get(route('events.index', ['type' => 'game']))->assertOk()
            ->assertSee('<h1 id="events-catalog-title">Игры</h1>', false)
            ->assertSee('<title>Баскетбольные игры в Москве · MSKBA</title>', false)
            ->assertSee('rel="canonical" href="'.route('events.index', ['type' => 'game']).'"', false)
            ->assertSee('name="date_from" value="2026-12-01"', false)
            ->assertSee('name="date_to" value="2026-12-31"', false)
            ->assertSee('Текущая игра диапазона')->assertSee('Последняя игра месяца')
            ->assertDontSee('Прошлая игра диапазона')->assertDontSee('За пределами месяца')
            ->assertDontSee('Тренировка диапазона')
            ->assertDontSee('<select name="period">', false)->assertDontSee('<select name="type">', false);
        $this->getJson(route('events.index', ['type' => 'game', 'fragment' => 'count']))
            ->assertOk()->assertExactJson(['total' => 2]);
        $this->getJson(route('events.index', ['type' => 'game', 'has_mini_games' => 1, 'fragment' => 'count']))
            ->assertOk()->assertExactJson(['total' => 2]);
        $this->get(route('events.index', ['type' => 'game', 'has_mini_games' => 1]))->assertOk()
            ->assertSee('создай свою — пригласи друзей')
            ->assertSee('Текущая игра диапазона')
            ->assertDontSee('name="has_mini_games"', false);
        $this->get(route('events.index'))->assertOk()
            ->assertSee('создай своё — пригласи друзей')
            ->assertDontSee('name="has_mini_games"', false)
            ->assertDontSee('С играми в программе')
            ->assertDontSee('С мини-играми');
        $this->getJson(route('events.index', ['type' => 'training', 'has_mini_games' => 1, 'fragment' => 'count']))
            ->assertOk()->assertExactJson(['total' => 1]);
        $range = ['type' => 'game', 'date_from' => '2026-11-28', 'date_to' => '2026-12-01'];
        $this->get(route('events.index', $range))->assertOk()
            ->assertSee('Прошлая игра диапазона')->assertSee('Текущая игра диапазона')
            ->assertDontSee('Последняя игра месяца');
        $this->getJson(route('events.index', [...$range, 'fragment' => 'count']))
            ->assertOk()->assertExactJson(['total' => 2]);
        $this->get(route('events.index', ['type' => 'training']))->assertOk()
            ->assertSee('<h1 id="events-catalog-title">Тренировки</h1>', false)
            ->assertSee('организуй свою — пригласи друзей')
            ->assertDontSee('name="has_mini_games"', false)
            ->assertSee('Тренировка диапазона')->assertDontSee('Текущая игра диапазона');
        $this->travelBack();
    }

    public function test_all_category_urls_remain_noindex_on_dev(): void
    {
        foreach (['/feed', '/events', '/tournaments', '/sections', '/shop', '/venues', '/leagues'] as $path) {
            $this->get('https://dev.mskba.ru'.$path)
                ->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }
    }
}
