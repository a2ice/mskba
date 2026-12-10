<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\PlayInterest\Domain\Models\PlayIntent;
use App\Presentation\Navigation\AdaptiveMenuGroup;
use App\Presentation\Navigation\MenuResolver;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class MskbaAppAccountNavigationTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTheme = (string) config('themes.active');
        $this->setActiveTheme('mskba_app');
    }

    protected function tearDown(): void
    {
        $this->setActiveTheme($this->previousTheme);
        parent::tearDown();
    }

    private function setActiveTheme(string $theme): void
    {
        config()->set('themes.active', $theme);
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/'.$theme.'/views'));
    }

    public function test_app_account_overview_and_profile_have_distinct_routes_and_active_items(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => null,
        ]);

        $overview = $this->actingAs($user)->get(route('account'))->assertOk();
        $overview->assertSee('Привет,');
        $overview->assertSee('class="app-account-nav__icon"', false)
            ->assertSee('<use href="#home"/>', false)
            ->assertSee('<use href="#contact-mail"/>', false);
        $this->assertStringContainsString('aria-current="page"', $overview->getContent());

        $items = app(MenuResolver::class)->resolve('account');
        $this->assertSame('Дашборд', $items[0]['label']);
        $this->assertSame('home', $items[0]['icon']);
        $this->assertSame(route('account'), $items[0]['url']);
        $this->assertTrue($items[0]['active']);
        $this->assertSame('Профиль', $items[1]['label']);
        $this->assertSame(route('account.profile.overview'), $items[1]['url']);
        $this->assertSame(route('account.profile'), $items[1]['children'][0]['url']);
        $this->assertFalse($items[1]['active']);

        $profile = $this->actingAs($user)->get(route('account.profile'))->assertOk();
        $profile->assertSee(route('account.settings').'#app-profile-address-heading', false);
        $this->assertStringContainsString('aria-label="Навигационная цепочка"', $profile->getContent());

        $profileItems = app(MenuResolver::class)->resolve('account');
        $this->assertFalse($profileItems[0]['active']);
        $this->assertTrue($profileItems[1]['active']);
        $this->assertTrue($profileItems[1]['children'][0]['active']);
    }

    public function test_top_level_account_sections_render_the_new_theme_skeleton(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => null,
        ]);

        foreach ([
            'account.profile',
            'account.wallet',
            'account.roles',
            'account.teams',
            'account.notifications',
            'account.contacts',
            'account.settings',
        ] as $name) {
            $response = $this->actingAs($user)->get(route($name));
            $response->assertOk()
                ->assertSee($name === 'account.teams' ? 'id="account-teams-heading"' : 'id="account-section-title"', false);
            $response->assertDontSee('View for page');
        }
    }

    public function test_legacy_account_keeps_original_profile_menu_and_new_route_redirects_to_old_page(): void
    {
        $this->setActiveTheme('mskba_dark');
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('account.profile'))
            ->assertRedirect(route('account'));

        $items = app(MenuResolver::class)->resolve('account');
        $this->assertSame('Профиль', $items[0]['label']);
        $this->assertSame(route('account'), $items[0]['url']);
    }

    private function giveRole(User $user, UserParticipationRoleEnum $role, UserParticipationRoleStatusEnum $status = UserParticipationRoleStatusEnum::ACTIVE): void
    {
        $user->participationRoles(false)->create([
            'role' => $role,
            'status' => $status,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'assigner' => UserParticipationRoleAssignerEnum::USER,
        ]);
    }

    /** @return array<int, string> */
    private function childLabels(): array
    {
        $group = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Участие');

        return $group === null ? [] : array_column($group['children'], 'label');
    }

    private function roleItem(): array
    {
        $profile = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Профиль');

        return collect($profile['children'])->firstWhere('label', 'Роли в проекте');
    }

    public function test_a_single_conditional_destination_is_flat_and_marks_collapsed_mobile_sidebar_when_active(): void
    {
        // Today's roles normally expose >=2 destinations. Render a synthetic
        // single visible destination to cover the future real one-link case.
        $soleLink = AdaptiveMenuGroup::wrap('Участие', [[
            'label' => 'Игры',
            'url' => route('account.my-games'),
            'active' => true,
            'visible' => true,
        ]]);
        $this->app->instance(MenuResolver::class, new class($soleLink) implements MenuResolver
        {
            public function __construct(private readonly array $links) {}

            public function resolve(string $page): array
            {
                return $this->links;
            }
        });

        $html = view('theme::partials.account.sidebar')->render();
        self::assertStringNotContainsString('Участие', $html);
        self::assertStringNotContainsString('app-account-nav__group', $html);
        self::assertSame(2, substr_count($html, 'href="'.route('account.my-games').'"'));

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//details[contains(concat(" ", normalize-space(@class), " "), " app-account-nav--mobile ")][@open]')->length);
        self::assertSame(1, $xpath->query('//details[contains(@class,"app-account-nav--mobile")]/summary/span/span[@class="app-account-nav__current-dot"]')->length);
        // DOMDocument::loadHTML defaults to a legacy encoding for Cyrillic attributes.
        self::assertStringContainsString('aria-label="Разделы аккаунта, текущий раздел выбран"', $html);
        self::assertSame(2, $xpath->query('//a[@aria-current="page"]')->length);
    }

    public function test_mobile_navigation_marks_direct_active_item_and_stays_closed(): void
    {
        $user = User::factory()->create();
        $html = $this->actingAs($user)->get(route('account.profile'))->assertOk()->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $mobile = '//details[contains(concat(" ", normalize-space(@class), " "), " app-account-nav--mobile ")]';
        self::assertSame(1, $xpath->query($mobile)->length);
        self::assertSame(0, $xpath->query($mobile.'[@open]')->length);
        self::assertSame(1, $xpath->query($mobile.'/summary/span/span[@class="app-account-nav__current-dot"]')->length);
        self::assertSame(1, $xpath->query($mobile.'//a[@aria-current="page"]')->length);
    }

    public function test_mobile_navigation_without_active_item_has_no_indicator(): void
    {
        $this->app->instance(MenuResolver::class, new class implements MenuResolver
        {
            public function resolve(string $page): array
            {
                return [[
                    'label' => 'Профиль',
                    'url' => '/account/profile',
                    'active' => false,
                    'visible' => true,
                ]];
            }
        });

        $html = view('theme::partials.account.sidebar')->render();
        self::assertStringNotContainsString('app-account-nav__current-dot', $html);
        self::assertStringNotContainsString('aria-label="Разделы аккаунта, текущий раздел выбран"', $html);
    }

    public function test_account_without_roles_has_participation_and_nested_settings(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
            'personal_data_distribution_setup_completed_at' => null,
        ]);
        $this->actingAs($user)->get(route('account'))->assertOk()
            ->assertSee('Участие')
            ->assertSee('Здесь ты можешь управлять');

        $this->assertSame(['Мероприятия', 'Лиги'], $this->childLabels());
        $subscriptions = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Подписки');
        $this->assertSame(route('play-intents.mine'), $subscriptions['url']);
        $this->assertArrayNotHasKey('children', $subscriptions);
        $this->get(route('play-intents.mine'))->assertOk()
            ->assertSee('Подписки')
            ->assertSee('data-subscription-create', false)
            ->assertSee('Добавить подписку')
            ->assertDontSee('С привязкой к площадке')
            ->assertSee('data-subscriptions-filters', false)
            ->assertSee('data-subscriptions-pagination', false)
            ->assertSee('class="field-group app-play-interests__filter-field"', false)
            ->assertSee('class="select-control"', false)
            ->assertSee('<use href="#chevron-down"/>', false)
            ->assertSee('app-play-interests__filter-reset', false)
            ->assertSee('<use href="#bell"/>', false);
        $roles = $this->roleItem();
        $this->assertSame(route('account.roles'), $roles['url']);
        $this->assertArrayNotHasKey('children', $roles);
        $menu = collect(app(MenuResolver::class)->resolve('account'));
        $labels = $menu->pluck('label')->all();
        $checkLabels = function (array $items) use (&$checkLabels): void {
            foreach ($items as $item) {
                $this->assertDoesNotMatchRegularExpression('/\\bмои\\b/iu', $item['label']);
                $checkLabels($item['children'] ?? []);
            }
        };
        $checkLabels($menu->all());
        $this->assertSame(array_search('Участие', $labels, true) + 1, array_search('Спортивная форма', $labels, true));
        $this->assertSame(array_search('Спортивная форма', $labels, true) + 1, array_search('Подписки', $labels, true));
        $this->assertSame('shirt', $menu->firstWhere('label', 'Спортивная форма')['icon']);
        $settings = $menu->firstWhere('label', 'Настройки');
        $this->assertSame(route('account.settings.overview'), $settings['url']);
        $this->assertSame(['Общие настройки', 'Приватность', 'Интерфейс', 'Дашборд', 'Контакты'], array_column($settings['children'], 'label'));
        $this->assertSame([
            route('account.settings'), route('account.settings.privacy'), route('account.settings.interface'), route('account.settings.dashboard'), route('account.contacts'),
        ], array_column($settings['children'], 'url'));
        $this->assertSame(['Мероприятия', 'Лиги'], array_column($menu->firstWhere('label', 'Участие')['children'], 'label'));
        $profile = $menu->firstWhere('label', 'Профиль');
        $this->assertSame(['Общие данные', 'Роли в проекте'], array_column($profile['children'], 'label'));
        $this->assertSame(route('account.profile'), $profile['children'][0]['url']);
        $contracts = $menu->firstWhere('label', 'Контракты');
        $this->assertSame(route('account.contracts'), $contracts['url']);
        $this->assertArrayNotHasKey('children', $contracts);
        $this->assertSame(route('account.wallet'), $menu->firstWhere('label', 'Кошелёк')['url']);
        $this->get(route('account.settings.overview'))->assertOk()->assertSee('app-account-section-tile', false);
        $this->get(route('account.profile.overview'))->assertOk()->assertSee('app-account-section-tile', false);
        $this->get(route('account.participation'))->assertOk()->assertSee('app-account-section-tile', false);
    }


    public function test_subscription_sidebar_stays_flat_with_or_without_subscriptions(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $this->actingAs($owner)->get(route('play-intents.mine'))->assertOk();
        $subscriptions = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Подписки');
        $this->assertArrayNotHasKey('children', $subscriptions);

        PlayIntent::query()->create([
            'user_id' => $stranger->id,
            'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Чужая подписка',
            'cadence' => 'flexible', 'status' => 'active',
        ]);
        $subscriptions = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Подписки');
        $this->assertArrayNotHasKey('children', $subscriptions);

        PlayIntent::query()->create([
            'user_id' => $owner->id,
            'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Игры по условиям',
            'cadence' => 'flexible', 'status' => 'cancelled',
        ]);
        $this->get(route('play-intents.mine', ['type' => 'play']))->assertOk()
            ->assertDontSee('data-subscription-nav-type="play"', false)
            ->assertSee('Игровые подписки');
        $subscriptions = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Подписки');
        $this->assertArrayNotHasKey('children', $subscriptions);
        $this->assertTrue($subscriptions['active']);
        $this->assertSame(route('play-intents.mine'), $subscriptions['url']);
    }

    public function test_player_role_shows_all_destinations_without_any_team_or_games(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);

        $this->actingAs($user)->get(route('account'))->assertOk()
            ->assertSee('Участие')
            ->assertSee('Команды')
            ->assertSee('Мероприятия')
            ->assertDontSee('class="app-account-nav__label">Тренировки</span>', false);
        $this->assertSame(['Команды', 'Мероприятия', 'Лиги'], $this->childLabels());
        $roleGroup = $this->roleItem();
        $this->assertSame(route('account.roles'), $roleGroup['url']);
        $this->assertSame(['Игрок'], array_column($roleGroup['children'], 'label'));
        $this->assertSame(route('account.participation-role', ['role' => 'player']), $roleGroup['children'][0]['url']);

        $this->get(route('play-intents.mine'))->assertOk()
            ->assertSee('aria-current="page"', false);
        $subscriptionsLink = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Подписки');
        $this->assertNotNull($subscriptionsLink);
        $this->assertTrue($subscriptionsLink['active']);
        $this->assertSame(route('play-intents.mine'), $subscriptionsLink['url']);
        $this->assertArrayNotHasKey('children', $subscriptionsLink);
        $this->get(route('play-intents.mine'))->assertOk()
            ->assertSee('Тип подписки')
            ->assertDontSee('data-play-intent-open', false);

        $this->get(route('account.my-events'))->assertOk()
            ->assertSee('id="account-section-title"', false);
        $this->get(route('account.my-trainings'))->assertRedirect(route('account.my-events', ['type' => 'training']));
        $this->get(route('account.teams'))->assertOk();
    }

    public function test_multiple_roles_share_overlapping_sections_without_duplicates_and_open_active_group(): void
    {
        config()->set('features.sports_sections.enabled', true);
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);
        $this->giveRole($user, UserParticipationRoleEnum::COACH);
        $this->giveRole($user, UserParticipationRoleEnum::REFEREE);
        $this->actingAs($user)->get(route('account.my-events'))->assertOk()
            ->assertSee('app-account-nav__group', false);

        $this->assertSame([
            'Команды', 'Мероприятия',
            'Секции', 'Судейские назначения', 'Лиги',
        ], $this->childLabels());
        $group = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Участие');
        $this->assertTrue($group['active']);
        $this->assertSame(1, collect($group['children'])->where('active', true)->count());
    }

    public function test_active_roles_are_nested_under_roles_group_and_not_top_level_sidebar_items(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);
        $this->giveRole($user, UserParticipationRoleEnum::COACH);

        $html = $this->actingAs($user)
            ->get(route('account.participation-role', ['role' => 'player']))
            ->assertOk()->getContent();
        $items = collect(app(MenuResolver::class)->resolve('account'));
        $roles = $this->roleItem();
        $myMskba = $items->firstWhere('label', 'Участие');

        $this->assertSame(route('account.roles'), $roles['url']);
        $this->assertTrue($roles['active']);
        $this->assertSame(['Игрок', 'Тренер'], array_column($roles['children'], 'label'));
        $this->assertSame([
            route('account.participation-role', ['role' => 'player']),
            route('account.participation-role', ['role' => 'coach']),
        ], array_column($roles['children'], 'url'));
        $this->assertSame([true, false], array_column($roles['children'], 'active'));
        $this->assertNull($items->firstWhere('label', 'Игрок'));
        $this->assertNull($items->firstWhere('label', 'Тренер'));
        $this->assertSame(['Дашборд', 'Профиль', 'Участие', 'Спортивная форма'], array_slice($items->pluck('label')->all(), 0, 4));
        $this->assertFalse($myMskba['active']);
        $this->assertTrue($items->firstWhere('label', 'Профиль')['active']);
        $this->assertSame(['Команды', 'Мероприятия', 'Секции', 'Лиги'], array_column($myMskba['children'], 'label'));

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        // The arrow is a separate summary; the parent link opens /account/roles.
        $groupPath = '//details[summary[@aria-label="Подразделы: Роли в проекте"]]';
        $this->assertSame(3, $xpath->query($groupPath.'[@open]')->length); // desktop + mobile + dock
        $this->assertSame(3, $xpath->query($groupPath.'/summary')->length);
        $this->assertSame(3, $xpath->query($groupPath.'/preceding-sibling::a[@href="'.route('account.roles').'"]')->length);
        $this->assertSame(0, $xpath->query($groupPath.'/summary//a')->length);
        $this->assertSame(3, $xpath->query($groupPath.'//a[@href="'.route('account.participation-role', ['role' => 'player']).'"][@aria-current="page"]')->length);
        $this->assertSame(0, $xpath->query('//details[contains(concat(" ", normalize-space(@class), " "), " app-account-nav--mobile ")][@open]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class,"app-account-nav--mobile")]/summary/span/span[@class="app-account-nav__current-dot"]')->length);
        $this->assertSame(3, $xpath->query('//details[summary[@aria-label="Подразделы: Профиль"]][@open]')->length);
    }

    public function test_roles_index_highlights_parent_link_without_duplicate_child(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);
        $html = $this->actingAs($user)->get(route('account.roles'))->assertOk()->getContent();
        $items = collect(app(MenuResolver::class)->resolve('account'));
        $roles = $this->roleItem();
        $this->assertTrue($roles['active']);
        $this->assertTrue($roles['current']);
        $this->assertFalse($roles['children'][0]['active']);
        $this->assertNotContains(route('account.roles'), array_column($roles['children'], 'url'));
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(3, $xpath->query('//a[contains(@class,"app-account-nav__parent-link")][@href="'.route('account.roles').'"][@aria-current="page"]')->length);
        $this->assertSame(0, $xpath->query('//details[summary[@aria-label="Подразделы: Роли в проекте"]]//a[@href="'.route('account.roles').'"]')->length);
        $this->assertSame(3, $xpath->query('//details[summary[@aria-label="Подразделы: Роли в проекте"]][@open]')->length);
        $this->get(route('account.roles.overview'))->assertRedirect(route('account.roles'));
    }

    public function test_role_parameters_have_roles_page_as_breadcrumb_parent(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);
        $this->giveRole($user, UserParticipationRoleEnum::COACH);

        foreach (['player' => 'Игрок', 'coach' => 'Тренер'] as $role => $label) {
            $html = $this->actingAs($user)
                ->get(route('account.participation-role', ['role' => $role]))
                ->assertOk()
                ->assertSee('Параметры: '.$label)
                ->getContent();

            $dom = new \DOMDocument;
            @$dom->loadHTML($html);
            $xpath = new \DOMXPath($dom);
            $crumbs = $xpath->query('//nav[@aria-label="Навигационная цепочка"]/ol/li');
            $this->assertSame(5, $crumbs->length);
            foreach (['Главная', 'Аккаунт', 'Профиль', 'Роли в проекте', $label] as $index => $expected) {
                $this->assertSame($expected, trim($crumbs->item($index)->textContent));
            }
            $this->assertSame(route('welcome'), $xpath->query('./a', $crumbs->item(0))->item(0)->getAttribute('href'));
            $this->assertSame(route('account'), $xpath->query('./a', $crumbs->item(1))->item(0)->getAttribute('href'));
            $this->assertSame(route('account.profile.overview'), $xpath->query('./a', $crumbs->item(2))->item(0)->getAttribute('href'));
            $this->assertSame(route('account.roles'), $xpath->query('./a', $crumbs->item(3))->item(0)->getAttribute('href'));
            $this->assertSame(0, $xpath->query('./a', $crumbs->item(4))->length);
            $this->assertSame(1, $xpath->query('./span[@aria-current="page"]', $crumbs->item(4))->length);
            $this->assertSame(1, $xpath->query('//button[@data-app-context-back][@data-fallback="'.route('account.roles').'"]')->length);
        }
    }

    public function test_venue_representative_sees_sections_before_owning_a_venue(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::VENUE_RELATED);
        $this->actingAs($user)->get(route('account'))->assertOk();
        $this->assertSame(['Бронирования', 'Расписание', 'Мероприятия', 'Лиги'], $this->childLabels());
        $contracts = collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Контракты');
        $this->assertArrayNotHasKey('children', $contracts);

        $this->get(route('account.my-bookings'))->assertOk();
        $this->get(route('account.venue-schedule'))->assertOk();
    }

    public function test_all_remaining_roles_have_agreed_navigation(): void
    {
        foreach ([
            UserParticipationRoleEnum::ORGANIZER->value => ['Мероприятия', 'Турниры'],
            UserParticipationRoleEnum::REFEREE->value => ['Мероприятия', 'Судейские назначения'],
            UserParticipationRoleEnum::STATISTICIAN->value => ['Мероприятия', 'Статистика'],
            UserParticipationRoleEnum::MEDIA->value => ['Материалы', 'Мероприятия'],
        ] as $role => $expected) {
            $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
            $this->giveRole($user, UserParticipationRoleEnum::from($role));
            $this->actingAs($user)->get(route('account'))->assertOk();
            $this->assertSame([...$expected, 'Лиги'], $this->childLabels());
            $roleGroup = $this->roleItem();
            $this->assertSame([UserParticipationRoleEnum::from($role)->label()], array_column($roleGroup['children'], 'label'));
            $this->assertSame(route('account.participation-role', ['role' => $role]), $roleGroup['children'][0]['url']);
        }
    }

    public function test_inactive_role_does_not_add_sections(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER, UserParticipationRoleStatusEnum::INACTIVE);
        $this->actingAs($user)->get(route('account'))->assertOk();
        $this->assertSame(['Мероприятия', 'Лиги'], $this->childLabels());
        $this->assertSame(route('account.roles'), $this->roleItem()['url']);
        $this->assertNull(collect(app(MenuResolver::class)->resolve('account'))->firstWhere('label', 'Игрок'));
    }


    public function test_settings_group_highlights_nested_pages_and_roles_remain_two_levels_deep(): void
    {
        $user = User::factory()->create(['personal_data_distribution_required_at' => now()]);
        $this->giveRole($user, UserParticipationRoleEnum::PLAYER);

        foreach (['account.settings', 'account.contacts', 'account.settings.privacy'] as $routeName) {
            $this->actingAs($user)->get(route($routeName))->assertOk();
            $menu = collect(app(MenuResolver::class)->resolve('account'));
            $settings = $menu->firstWhere('label', 'Настройки');
            $this->assertTrue($settings['active']);
            $this->assertSame(1, collect($settings['children'])->where('active', true)->count());
        }

        $html = $this->get(route('account.participation-role', ['role' => 'player']))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $nestedRoles = '//details[contains(@class,"app-account-nav__group--nested")][summary[@aria-label="Подразделы: Роли в проекте"]]';
        $this->assertSame(3, $xpath->query($nestedRoles.'[@open]')->length);
        $this->assertSame(3, $xpath->query($nestedRoles.'//a[@aria-current="page"]')->length);
    }

    public function test_new_role_pages_do_not_change_legacy_theme(): void
    {
        $this->setActiveTheme('mskba_dark');
        $this->actingAs(User::factory()->create())->get(route('account.my-games'))
            ->assertRedirect(route('account.my-events', ['type' => 'game']));
    }
}
