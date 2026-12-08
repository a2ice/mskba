<?php

namespace App\Presentation\Navigation\Menus;

use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\UseCases\CountNewUserNotificationsHandler;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\VenueBooking\Application\Queries\CountActionableVenueBookingRequests;
use App\Presentation\Navigation\MenuHandler;
use App\Presentation\Theming\ThemeResolver;

final class AccountMenu implements MenuHandler
{
    use MenuHelper;

    /** Stable route-based sprite configuration for the opt-in compact sidebar. */
    private const APP_ICONS = [
        'account' => 'home',
        'account.profile' => 'user',
        'account.roles' => 'people',
        'account.teams' => 'people',
        'account.my-games' => 'ball',
        'account.leagues.index' => 'cup',
        'account.uniforms' => 'shirt',
        'play-intents.mine' => 'bell',
        'favorites.mine' => 'heart',
        'account.invitations' => 'contact-mail',
        'account.connections' => 'people',
        'account.my-trainings' => 'clock',
        'account.sports-sections.index' => 'people',
        'account.venues' => 'pin',
        'account.my-bookings' => 'calendar',
        'account.venue-schedule' => 'calendar',
        'account.my-events' => 'calendar',
        'account.my-tournaments' => 'cup',
        'account.referee-assignments' => 'check',
        'account.statistics' => 'sliders',
        'account.my-materials' => 'save',
        'account.notifications' => 'message',
        'account.contacts' => 'contact-mail',
        'account.wallet' => 'currency-ruble',
        'account.settings' => 'sliders',
        'account.settings.privacy' => 'shield-lock',
        'account.settings.interface' => 'sliders',
        'account.settings.dashboard' => 'home',
        'account.contracts' => 'file-description',
        'account.contracts.venues' => 'pin',
        'auth.logout' => 'arrow-up-right',
    ];

    public function __construct(
        private readonly VenueAccessResolver $venueAccessResolver,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function items(): array
    {
        $user = request()->user();
        if ($user && app(ThemeResolver::class)->active() === 'mskba_app') {
            return $this->appItems($user);
        }

        // Preserve the existing menu structure for mskba_dark and other themes.
        $items = [[
            'label' => 'Профиль',
            'url' => $this->routeUrl('account'),
            'active' => $this->isActiveRoute('account'),
            'visible' => true,
        ]];

        if (! $user) {
            return $items;
        }

        $newNotificationsCount = app(CountNewUserNotificationsHandler::class)->handle($user);
        $items[] = $this->link('Кошелёк', 'account.wallet');
        $items[] = [
            'label' => 'Роли в проекте',
            'url' => $this->routeUrl('account.roles'),
            'active' => $this->isActiveRoute('account.roles, account.roles.*, account.participation-role'),
            'visible' => true,
        ];
        $items[] = $this->link('Команды', 'account.teams');
        $items[] = $this->link('Мероприятия', 'account.my-events');
        if (config('features.sports_sections.enabled')) {
            $items[] = [
                'label' => 'Секции',
                'url' => $this->routeUrl('account.sports-sections.index'),
                'active' => $this->isActiveRoute('account.sports-sections.*'),
                'visible' => true,
            ];
        }
        if (config('features.invitations.event_participation') || config('features.invitations.event_attendance') || config('features.invitations.group_membership_workspace') || config('features.invitations.personal_friends') || (config('features.sports_sections.enabled') && config('features.invitations.section_trainee'))) {
            $items[] = [
                ...$this->link('Мои приглашения', 'account.invitations'),
                'active' => $this->isActiveRoute('account.invitations, account.invitations.*'),
            ];
        }
        if (config('features.invitations.connections_workspace')) {
            $items[] = [
                ...$this->link('Мои связи', 'account.connections'),
                'active' => $this->isActiveRoute('account.connections, account.connections.*'),
            ];
        }
        $items[] = $this->link('Уведомления', 'account.notifications', $newNotificationsCount);
        $items[] = [
            'label' => 'Контакты',
            'url' => $this->routeUrl('account.contacts'),
            'active' => $this->isActiveRoute('account.contacts, account.contacts.*, account.telegram, account.telegram.*, account.vk, account.vk.*'),
            'visible' => true,
        ];
        $items[] = $this->contractsGroup();
        $items[] = $this->link('Настройки', 'account.settings');
        $items[] = $this->link('Выйти', 'auth.logout', 0, true);

        return $items;
    }

    /** @return array<int, array<string, mixed>> */
    private function appItems(User $user): array
    {
        $items = [$this->link('Дашборд', 'account')];

        // Navigation is an invitation to participate, not a report of existing relations.
        // Roles only control menu visibility; domain permissions are enforced by handlers.
        $roleSections = [
            UserParticipationRoleEnum::PLAYER->value => ['teams', 'events'],
            UserParticipationRoleEnum::COACH->value => ['sections', 'events', 'teams'],
            UserParticipationRoleEnum::VENUE_RELATED->value => ['bookings', 'schedule'],
            UserParticipationRoleEnum::ORGANIZER->value => ['events', 'tournaments'],
            UserParticipationRoleEnum::REFEREE->value => ['events', 'assignments'],
            UserParticipationRoleEnum::STATISTICIAN->value => ['events', 'statistics'],
            UserParticipationRoleEnum::MEDIA->value => ['materials', 'events'],
        ];
        $definitions = [
            'teams' => ['Команды', 'account.teams', 'account.teams'],
            'sections' => ['Секции', 'account.sports-sections.index', 'account.sports-sections.*'],
            'bookings' => ['Бронирования', 'account.my-bookings', 'account.my-bookings'],
            'schedule' => ['Расписание', 'account.venue-schedule', 'account.venue-schedule'],
            'events' => ['Мероприятия', 'account.my-events', 'account.my-events'],
            'tournaments' => ['Турниры', 'account.my-tournaments', 'account.my-tournaments'],
            'assignments' => ['Судейские назначения', 'account.referee-assignments', 'account.referee-assignments'],
            'statistics' => ['Статистика', 'account.statistics', 'account.statistics'],
            'materials' => ['Материалы', 'account.my-materials', 'account.my-materials'],
        ];
        $roles = $user->canonical()->participationRoles()->get(['role'])
            ->map(fn ($role): string => $role->role->value)->all();

        // The role group opens the list directly. Its arrow still expands individual roles.
        $roleChildren = [];
        foreach ($roleSections as $roleValue => $_sections) {
            if (! in_array($roleValue, $roles, true)) {
                continue;
            }

            $role = UserParticipationRoleEnum::from($roleValue);
            $roleChildren[] = [
                'label' => $role->label(),
                'description' => $role->description(),
                'icon' => 'user',
                'url' => route('account.participation-role', ['role' => $roleValue]),
                'active' => request()->routeIs('account.participation-role')
                    && request()->route('role') === $roleValue,
                'visible' => true,
            ];
        }
        $roleItem = $roleChildren === []
            ? $this->link('Роли в проекте', 'account.roles')
            : [
                'label' => 'Роли в проекте',
                'icon' => 'people',
                'url' => $this->routeUrl('account.roles'),
                'current' => $this->isActiveRoute('account.roles'),
                'active' => $this->isActiveRoute('account.roles') || collect($roleChildren)->contains(fn (array $child): bool => $child['active']),
                'visible' => true,
                'children' => $roleChildren,
            ];

        $profile = $this->link('Общие данные', 'account.profile');
        $items[] = [
            'label' => 'Профиль',
            'icon' => self::APP_ICONS['account.profile'],
            'url' => $this->routeUrl('account.profile.overview'),
            'overview' => 'profile',
            'current' => $this->isActiveRoute('account.profile.overview'),
            'active' => $this->isActiveRoute('account.profile.overview') || $profile['active'] || $roleItem['active'],
            'visible' => true,
            'children' => [$profile, $roleItem],
        ];

        $sectionKeys = [];
        foreach ($roleSections as $role => $sections) {
            if (! in_array($role, $roles, true)) {
                continue;
            }
            foreach ($sections as $key) {
                if ($key === 'sections' && ! config('features.sports_sections.enabled')) {
                    continue;
                }
                $sectionKeys[$key] = true;
            }
        }

        $sectionKeys['events'] = true;
        $children = [];
        foreach (array_keys($sectionKeys) as $key) {
            [$label, $route, $activePatterns] = $definitions[$key];
            $children[] = [
                'label' => $label,
                'icon' => self::APP_ICONS[$route] ?? 'ball',
                'url' => $this->routeUrl($route),
                'active' => $this->isActiveRoute($activePatterns),
                'visible' => true,
            ];
        }
        $participationChildren = [...$children, [
            ...$this->link('Лиги', 'account.leagues.index'),
            'active' => $this->isActiveRoute('account.leagues.*'),
        ]];
        $items[] = [
            'label' => 'Участие',
            'icon' => 'ball',
            'url' => $this->routeUrl('account.participation'),
            'overview' => 'participation',
            'current' => $this->isActiveRoute('account.participation'),
            'active' => $this->isActiveRoute('account.participation') || collect($participationChildren)->contains(
                fn (array $child): bool => $child['active']
            ),
            'visible' => true,
            'children' => $participationChildren,
        ];

        $items[] = $this->link('Спортивная форма', 'account.uniforms');
        $items[] = $this->link('Подписки', 'play-intents.mine');
        $items[] = $this->link('Избранное', 'favorites.mine');
        if (config('features.invitations.event_participation') || config('features.invitations.event_attendance') || config('features.invitations.group_membership_workspace') || config('features.invitations.personal_friends') || (config('features.sports_sections.enabled') && config('features.invitations.section_trainee'))) {
            $items[] = [
                ...$this->link('Мои приглашения', 'account.invitations'),
                'active' => $this->isActiveRoute('account.invitations, account.invitations.*'),
            ];
        }
        if (config('features.invitations.connections_workspace')) {
            $items[] = [
                ...$this->link('Мои связи', 'account.connections'),
                'active' => $this->isActiveRoute('account.connections, account.connections.*'),
            ];
        }


        $items[] = [
            ...$this->link('Сообщения', 'account.notifications', app(CountNewUserNotificationsHandler::class)->handle($user)),
            'active' => $this->isActiveRoute('account.notifications, account.notifications.*'),
            'notificationCounter' => true,
        ];
        $items[] = $this->appContractsLink();
        $items[] = $this->link('Кошелёк', 'account.wallet');
        $settingsChildren = [
            $this->link('Общие настройки', 'account.settings'),
            $this->link('Приватность', 'account.settings.privacy'),
            $this->link('Интерфейс', 'account.settings.interface'),
            $this->link('Дашборд', 'account.settings.dashboard'),
            [
                'label' => 'Контакты',
                'icon' => self::APP_ICONS['account.contacts'],
                'url' => $this->routeUrl('account.contacts'),
                'active' => $this->isActiveRoute('account.contacts, account.contacts.*, account.telegram, account.telegram.*, account.vk, account.vk.*'),
                'visible' => true,
            ],
        ];
        $items[] = [
            'label' => 'Настройки',
            'icon' => self::APP_ICONS['account.settings'],
            'url' => $this->routeUrl('account.settings.overview'),
            'overview' => 'settings',
            'current' => $this->isActiveRoute('account.settings.overview'),
            'active' => $this->isActiveRoute('account.settings.overview') || collect($settingsChildren)->contains(
                fn (array $child): bool => $child['active']
            ),
            'visible' => true,
            'children' => $settingsChildren,
        ];
        $items[] = $this->link('Выйти', 'auth.logout', 0, true);

        return $items;
    }

    /** Only actual membership contract types belonging to this canonical identity. */
    private function appContractsLink(): array
    {
        return [
            ...$this->link('Контракты', 'account.contracts'),
            'active' => $this->isActiveRoute('account.contracts, account.contracts.*, account.venue-contracts.*, account.venues.*, account.venue-bookings.inbox'),
        ];
    }

    /** The legacy contract group stays discoverable before the first venue contract. */
    private function contractsGroup(): array
    {
        $children = [
            [
                'label' => 'Все контракты',
                'icon' => self::APP_ICONS['account.contracts'],
                'url' => $this->routeUrl('account.contracts'),
                'active' => $this->isActiveRoute('account.contracts, account.contracts.show'),
                'visible' => true,
            ],
            [
                'label' => 'Площадки',
                'icon' => self::APP_ICONS['account.contracts.venues'],
                'url' => $this->routeUrl('account.contracts.venues'),
                'active' => $this->isActiveRoute('account.contracts.venues, account.venues.*, account.venue-bookings.inbox'),
                'visible' => true,
            ],
        ];

        return [
            'label' => 'Контракты',
            'icon' => self::APP_ICONS['account.contracts'],
            'url' => null,
            'active' => collect($children)->contains(fn (array $item): bool => $item['active']),
            'visible' => true,
            'children' => $children,
        ];
    }

    /** @return array<string, mixed> */
    private function link(string $label, string $route, int $badge = 0, bool $divider = false): array
    {
        return [
            'label' => $label,
            'icon' => self::APP_ICONS[$route] ?? 'ball',
            'url' => $this->routeUrl($route),
            'active' => $this->isActiveRoute($route),
            'visible' => true,
            ...($badge > 0 ? ['badge' => $badge] : []),
            ...($divider ? ['divider' => true] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function venueLink(User $user): array
    {
        return [
            'label' => 'Площадки',
            'url' => $this->routeUrl('account.venues'),
            'active' => $this->isActiveRoute('account.venues, account.venues.*, account.venue-bookings.inbox'),
            'visible' => true,
            'badge' => app(CountActionableVenueBookingRequests::class)->totalFor($user),
            'badgeAttribute' => 'data-venue-booking-request-count',
        ];
    }

    private function hasVenueRelations(User $user): bool
    {
        return $this->venueAccessResolver->bootstrapOwnedVenueIdsFor($user) !== []
            || $this->venueAccessResolver->contractedVenueIdsFor($user) !== [];
    }
}
