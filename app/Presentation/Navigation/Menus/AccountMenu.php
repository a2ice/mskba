<?php

namespace App\Presentation\Navigation\Menus;

use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Venue\Domain\Models\VenueOwnershipClaim;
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

        // Preserve the existing menu contract for mskba_dark and other themes.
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
        $items[] = $this->link('Мои команды', 'account.teams');
        $items[] = $this->link('Мои мероприятия', 'account.my-events');
        if (config('features.sports_sections.enabled')) {
            $items[] = [
                'label' => 'Мои секции',
                'url' => $this->routeUrl('account.sports-sections.index'),
                'active' => $this->isActiveRoute('account.sports-sections.*'),
                'visible' => true,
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
        $items = [$this->link('Обзор', 'account')];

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
            'teams' => ['Мои команды', 'account.teams', 'account.teams'],
            'sections' => ['Мои секции', 'account.sports-sections.index', 'account.sports-sections.*'],
            'bookings' => ['Бронирования', 'account.my-bookings', 'account.my-bookings'],
            'schedule' => ['Расписание', 'account.venue-schedule', 'account.venue-schedule'],
            'events' => ['Мои мероприятия', 'account.my-events', 'account.my-events'],
            'tournaments' => ['Мои турниры', 'account.my-tournaments', 'account.my-tournaments'],
            'assignments' => ['Судейские назначения', 'account.referee-assignments', 'account.referee-assignments'],
            'statistics' => ['Статистика', 'account.statistics', 'account.statistics'],
            'materials' => ['Мои материалы', 'account.my-materials', 'account.my-materials'],
        ];
        $roles = $user->canonical()->participationRoles()->get(['role'])
            ->map(fn ($role): string => $role->role->value)->all();

        // Role configuration remains reachable directly; groups have a separate overview.
        $roleChildren = [[
            'label' => 'Все роли',
            'icon' => self::APP_ICONS['account.roles'],
            'url' => $this->routeUrl('account.roles'),
            'active' => $this->isActiveRoute('account.roles'),
            'visible' => true,
        ]];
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
        $roleItem = count($roleChildren) === 1
            ? $this->link('Роли в проекте', 'account.roles')
            : [
                'label' => 'Роли в проекте',
                'icon' => 'people',
                'url' => $this->routeUrl('account.roles.overview'),
                'overview' => 'roles',
                'current' => $this->isActiveRoute('account.roles.overview'),
                'active' => $this->isActiveRoute('account.roles.overview') || collect($roleChildren)->contains(fn (array $child): bool => $child['active']),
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
            ...$this->link('Мои лиги', 'account.leagues.index'),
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

        $items[] = $this->link('Мои формы', 'account.uniforms');
        $items[] = $this->link('Мои подписки', 'play-intents.mine');
        $items[] = $this->link('Избранное', 'favorites.mine');

        $items[] = [
            ...$this->link('Сообщения', 'account.notifications', app(CountNewUserNotificationsHandler::class)->handle($user)),
            'active' => $this->isActiveRoute('account.notifications, account.notifications.*'),
            'notificationCounter' => true,
        ];
        $items[] = $this->appContractsGroup($user);
        $items[] = $this->link('Кошелёк', 'account.wallet');
        $settingsChildren = [
            $this->link('Общие настройки', 'account.settings'),
            $this->link('Приватность', 'account.settings.privacy'),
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
    private function appContractsGroup(User $user): array
    {
        $ids = $user->canonical()->identityIds();
        $types = ContractMembership::query()
            ->whereIn('user_id', $ids)
            ->whereHas('contract', fn ($query) => $query->where('family', ContractFamilyEnum::MEMBERSHIP->value))
            ->distinct()->pluck('scope_type')
            ->map(fn ($type) => $type instanceof ContractMembershipScopeTypeEnum ? $type->value : (string) $type)
            ->all();
        $hasVenueType = in_array('venue', $types, true) || in_array('venue_court', $types, true);
        $hasVenueWorkspace = $hasVenueType || $this->hasVenueRelations($user)
            || VenueOwnershipClaim::query()->whereIn('applicant_user_id', $ids)->exists()
            || AccountInvitation::query()->whereIn('accepted_user_id', $ids)->where('scope_type', 'venue')->exists();

        $children = [];
        foreach (ContractMembershipScopeTypeEnum::cases() as $type) {
            if ($type === ContractMembershipScopeTypeEnum::VENUE && $hasVenueWorkspace) {
                $children[] = [
                    'label' => 'Площадки',
                    'icon' => 'pin',
                    'url' => route('account.contracts.venues'),
                    'active' => $this->isActiveRoute('account.contracts.venues, account.venues.*, account.venue-bookings.inbox'),
                    'visible' => true,
                ];
                continue;
            }

            if (! in_array($type->value, $types, true)) {
                continue;
            }

            [$label, $icon] = match ($type) {
                ContractMembershipScopeTypeEnum::VENUE_COURT => ['Залы / зоны', 'pin'],
                ContractMembershipScopeTypeEnum::EVENT => ['Мероприятия', 'calendar'],
                ContractMembershipScopeTypeEnum::TEAM => ['Команды', 'people'],
                ContractMembershipScopeTypeEnum::COMPANY => ['Компании', 'file-description'],
                ContractMembershipScopeTypeEnum::TOURNAMENT => ['Турниры', 'cup'],
                ContractMembershipScopeTypeEnum::LEAGUE => ['Лиги', 'cup'],
                ContractMembershipScopeTypeEnum::SEASON => ['Сезоны', 'calendar'],
                ContractMembershipScopeTypeEnum::SPORTS_SECTION => ['Секции', 'people'],
                default => [$type->label(), 'file-description'],
            };
            $children[] = [
                'label' => $label,
                'icon' => $icon,
                'url' => route('account.contracts', ['type' => $type->value]),
                'active' => request()->routeIs('account.contracts') && request()->query('type') === $type->value,
                'visible' => true,
            ];
        }

        $current = request()->routeIs('account.contracts') && ! request()->filled('type');

        return [
            ...$this->link('Мои контракты', 'account.contracts'),
            'current' => $current,
            'active' => $this->isActiveRoute('account.contracts, account.contracts.*, account.venues.*, account.venue-bookings.inbox'),
            ...($children !== [] ? ['children' => $children] : []),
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
            'label' => 'Мои контракты',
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
            'label' => 'Мои площадки',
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
