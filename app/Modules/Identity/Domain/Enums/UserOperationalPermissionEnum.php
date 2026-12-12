<?php

namespace App\Modules\Identity\Domain\Enums;

enum UserOperationalPermissionEnum: string
{
    case CONTENT_MANAGE = 'content.manage';
    case CREATE_COORDINATION = 'coordination.create';
    case CREATE_TEAM = 'team.create';
    case CREATE_EVENT = 'event.create';
    case CREATE_TOURNAMENT = 'tournament.create';
    case CREATE_LEAGUE = 'league.create';
    case CREATE_SEASON = 'season.create';
    case CREATE_VENUE = 'venue.create';
    case EDIT_VENUES = 'venue.edit';
    case EDIT_VENUE_BANNERS = 'venue.edit.banner';
    case OVERRIDE_COURT_GAME_SKILLS = 'court_game.skills.override';
    case MANAGE_SYSTEM_ROLES = 'user.system_role.manage';
    case REVIEW_PROFILE_CHANGES = 'identity.profile_change.review';
    case EDIT_OWN_PROFILE = 'identity.profile.self_edit';
    case EDIT_USER_PERSONAL_DATA = 'identity.user.personal_edit';
    case WALLET_USER_BALANCE_CREDIT = 'wallet.user_balance.credit';
    case HANDLE_SUPPORT_TICKETS = 'support.ticket.handle';
    case OPERATOR_PRESENCE_VIEW = 'operator.presence.view';
    case OPERATOR_SESSION_HISTORY_VIEW = 'operator.session_history.view';
    case OPERATOR_CONVERSATION_HANDLE = 'operator.conversation.handle';
    case OPERATOR_MARKETING_SEND = 'operator.marketing.send';

    case BACKOFFICE_ACCESS = 'backoffice.access';
    case BACKOFFICE_USER_CREATE = 'backoffice.user.create';
    case BACKOFFICE_INVITATION_VIEW = 'backoffice.invitation.view';
    case BACKOFFICE_INVITATION_ISSUE = 'backoffice.invitation.issue';
    case BACKOFFICE_INVITATION_MANAGE = 'backoffice.invitation.manage';
    case BACKOFFICE_WIDGET_VIEW = 'backoffice.widget.view';
    case BACKOFFICE_WIDGET_CREATE = 'backoffice.widget.create';
    case BACKOFFICE_WIDGET_EDIT = 'backoffice.widget.edit';
    case BACKOFFICE_WIDGET_DELETE = 'backoffice.widget.delete';
    case BACKOFFICE_STYLE_VIEW = 'backoffice.button_style.view';
    case BACKOFFICE_STYLE_MANAGE = 'backoffice.button_style.manage';
    case BACKOFFICE_THEME_VIEW = 'backoffice.theme.view';
    case BACKOFFICE_THEME_MANAGE = 'backoffice.theme.manage';
    case BACKOFFICE_VENUE_MANAGE = 'backoffice.venue.manage';
    case BACKOFFICE_VENUE_BOOKINGS_VIEW = 'backoffice.venue.bookings.view';
    case BACKOFFICE_VENUE_BOOKINGS_MANAGE = 'backoffice.venue.bookings.manage';
    case BACKOFFICE_VENUE_INTEGRATIONS_VIEW = 'backoffice.venue.integrations.view';
    case BACKOFFICE_VENUE_INTEGRATIONS_MANAGE = 'backoffice.venue.integrations.manage';
    case BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE = 'backoffice.venue.integrations.execute';
    case BACKOFFICE_VENUE_INTEGRATIONS_AUDIT = 'backoffice.venue.integrations.audit';
    case BACKOFFICE_VENUE_MODERATE = 'backoffice.venue.moderate';
    case BACKOFFICE_EVENT_MANAGE = 'backoffice.event.manage';
    case BACKOFFICE_CONTRACT_VIEW = 'backoffice.contract.view';
    case BACKOFFICE_CONTRACT_MANAGE = 'backoffice.contract.manage';
    case BACKOFFICE_TEAM_MANAGE = 'backoffice.team.manage';
    case BACKOFFICE_LEAGUE_VIEW = 'backoffice.league.view';
    case BACKOFFICE_LEAGUE_CREATE = 'backoffice.league.create';
    case BACKOFFICE_LEAGUE_EDIT = 'backoffice.league.edit';
    case BACKOFFICE_LEAGUE_DELETE = 'backoffice.league.delete';
    case BACKOFFICE_LEAGUE_TEAMS_MANAGE = 'backoffice.league.teams.manage';
    case BACKOFFICE_SEASON_VIEW = 'backoffice.season.view';
    case BACKOFFICE_SEASON_CREATE = 'backoffice.season.create';
    case BACKOFFICE_SEASON_EDIT = 'backoffice.season.edit';
    case BACKOFFICE_SEASON_DELETE = 'backoffice.season.delete';
    case BACKOFFICE_SEASON_TEAMS_MANAGE = 'backoffice.season.teams.manage';
    case BACKOFFICE_TOURNAMENT_VIEW = 'backoffice.tournament.view';
    case BACKOFFICE_TOURNAMENT_CREATE = 'backoffice.tournament.create';
    case BACKOFFICE_TOURNAMENT_EDIT = 'backoffice.tournament.edit';
    case BACKOFFICE_TOURNAMENT_DELETE = 'backoffice.tournament.delete';
    case BACKOFFICE_TOURNAMENT_PARTICIPANTS_MANAGE = 'backoffice.tournament.participants.manage';
    case BACKOFFICE_SITE_MEDIA_VIEW = 'backoffice.site_media.view';
    case BACKOFFICE_SITE_MEDIA_UPLOAD = 'backoffice.site_media.upload';
    case BACKOFFICE_SITE_MEDIA_EDIT = 'backoffice.site_media.edit';
    case BACKOFFICE_SITE_MEDIA_DELETE = 'backoffice.site_media.delete';
    case BACKOFFICE_SITE_MEDIA_RESTORE = 'backoffice.site_media.restore';
    case BACKOFFICE_SITE_MEDIA_FOLDER_MANAGE = 'backoffice.site_media.folder_manage';
    case BACKOFFICE_GRAPHQL_EXPLORER_VIEW = 'backoffice.graphql_explorer.view';
    case BACKOFFICE_REST_API_EXPLORER_VIEW = 'backoffice.rest_api_explorer.view';
    case BACKOFFICE_BUILDER_VIEW = 'backoffice.page_builder.view';
    case BACKOFFICE_BUILDER_EDIT = 'backoffice.page_builder.edit';
    case BACKOFFICE_BUILDER_PUBLISH = 'backoffice.page_builder.publish';
    case BACKOFFICE_BUILDER_CSS_VIEW = 'backoffice.page_builder.css.view';
    case BACKOFFICE_BUILDER_CSS_EDIT = 'backoffice.page_builder.css.edit';
    case BACKOFFICE_BUILDER_CSS_PUBLISH = 'backoffice.page_builder.css.publish';
    case BACKOFFICE_BUILDER_JS_VIEW = 'backoffice.page_builder.js.view';
    case BACKOFFICE_BUILDER_JS_EDIT = 'backoffice.page_builder.js.edit';
    case BACKOFFICE_BUILDER_JS_PUBLISH = 'backoffice.page_builder.js.publish';

    /** @return list<self> */
    public static function backofficeCases(): array
    {
        return [
            self::BACKOFFICE_ACCESS,
            self::BACKOFFICE_USER_CREATE,
            self::BACKOFFICE_INVITATION_VIEW,
            self::BACKOFFICE_INVITATION_ISSUE,
            self::BACKOFFICE_INVITATION_MANAGE,
            self::BACKOFFICE_WIDGET_VIEW,
            self::BACKOFFICE_WIDGET_CREATE,
            self::BACKOFFICE_WIDGET_EDIT,
            self::BACKOFFICE_WIDGET_DELETE,
            self::BACKOFFICE_STYLE_VIEW,
            self::BACKOFFICE_STYLE_MANAGE,
            self::BACKOFFICE_THEME_VIEW,
            self::BACKOFFICE_THEME_MANAGE,
            self::BACKOFFICE_VENUE_MANAGE,
            self::BACKOFFICE_VENUE_BOOKINGS_VIEW,
            self::BACKOFFICE_VENUE_BOOKINGS_MANAGE,
            self::BACKOFFICE_VENUE_INTEGRATIONS_VIEW,
            self::BACKOFFICE_VENUE_INTEGRATIONS_MANAGE,
            self::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE,
            self::BACKOFFICE_VENUE_INTEGRATIONS_AUDIT,
            self::BACKOFFICE_VENUE_MODERATE,
            self::BACKOFFICE_EVENT_MANAGE,
            self::BACKOFFICE_CONTRACT_VIEW,
            self::BACKOFFICE_CONTRACT_MANAGE,
            self::BACKOFFICE_TEAM_MANAGE,
            self::BACKOFFICE_LEAGUE_VIEW,
            self::BACKOFFICE_LEAGUE_CREATE,
            self::BACKOFFICE_LEAGUE_EDIT,
            self::BACKOFFICE_LEAGUE_DELETE,
            self::BACKOFFICE_LEAGUE_TEAMS_MANAGE,
            self::BACKOFFICE_SEASON_VIEW,
            self::BACKOFFICE_SEASON_CREATE,
            self::BACKOFFICE_SEASON_EDIT,
            self::BACKOFFICE_SEASON_DELETE,
            self::BACKOFFICE_SEASON_TEAMS_MANAGE,
            self::BACKOFFICE_TOURNAMENT_VIEW,
            self::BACKOFFICE_TOURNAMENT_CREATE,
            self::BACKOFFICE_TOURNAMENT_EDIT,
            self::BACKOFFICE_TOURNAMENT_DELETE,
            self::BACKOFFICE_TOURNAMENT_PARTICIPANTS_MANAGE,
            self::BACKOFFICE_SITE_MEDIA_VIEW,
            self::BACKOFFICE_SITE_MEDIA_UPLOAD,
            self::BACKOFFICE_SITE_MEDIA_EDIT,
            self::BACKOFFICE_SITE_MEDIA_DELETE,
            self::BACKOFFICE_SITE_MEDIA_RESTORE,
            self::BACKOFFICE_SITE_MEDIA_FOLDER_MANAGE,
            self::BACKOFFICE_GRAPHQL_EXPLORER_VIEW,
            self::BACKOFFICE_REST_API_EXPLORER_VIEW,
            self::BACKOFFICE_BUILDER_VIEW,
            self::BACKOFFICE_BUILDER_EDIT,
            self::BACKOFFICE_BUILDER_PUBLISH,
            self::BACKOFFICE_BUILDER_CSS_VIEW,
            self::BACKOFFICE_BUILDER_CSS_EDIT,
            self::BACKOFFICE_BUILDER_CSS_PUBLISH,
            self::BACKOFFICE_BUILDER_JS_VIEW,
            self::BACKOFFICE_BUILDER_JS_EDIT,
            self::BACKOFFICE_BUILDER_JS_PUBLISH,
        ];
    }

    public function isBackoffice(): bool
    {
        return in_array($this, self::backofficeCases(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::CONTENT_MANAGE => 'Управление редакционным контентом',
            self::CREATE_COORDINATION => 'Создание опросов и согласований',
            self::CREATE_TEAM => 'Создание команд',
            self::CREATE_EVENT => 'Создание мероприятий',
            self::CREATE_TOURNAMENT => 'Создание турниров',
            self::CREATE_LEAGUE => 'Создание лиг',
            self::CREATE_SEASON => 'Создание сезонов',
            self::CREATE_VENUE => 'Добавление площадок',
            self::EDIT_VENUES => 'Редактировать параметры всех площадок',
            self::EDIT_VENUE_BANNERS => 'Управлять баннерами всех площадок',
            self::OVERRIDE_COURT_GAME_SKILLS => 'Изменять характеристики игроков только в текущей виртуальной игре',
            self::MANAGE_SYSTEM_ROLES => 'Управление системными ролями',
            self::REVIEW_PROFILE_CHANGES => 'Модерировать заявки на изменение подтверждённых данных пользователей',
            self::EDIT_OWN_PROFILE => 'Изменять данные собственного профиля',
            self::EDIT_USER_PERSONAL_DATA => 'Редактировать личные данные пользователей',
            self::WALLET_USER_BALANCE_CREDIT => 'Пополнять пользовательский баланс',
            self::HANDLE_SUPPORT_TICKETS => 'Обрабатывать обращения в техподдержку',
            self::OPERATOR_PRESENCE_VIEW => 'Видеть текущую страницу пользователей',
            self::OPERATOR_SESSION_HISTORY_VIEW => 'Видеть историю переходов в текущей сессии',
            self::OPERATOR_CONVERSATION_HANDLE => 'Инициировать и вести операторские диалоги',
            self::OPERATOR_MARKETING_SEND => 'Отправлять разрешённые рекламные обращения',
            self::BACKOFFICE_ACCESS => 'Вход в Filament /backoffice',
            self::BACKOFFICE_USER_CREATE => 'Создание пользователей в Filament',
            self::BACKOFFICE_INVITATION_VIEW => 'Просмотр приглашений в пределах полномочий',
            self::BACKOFFICE_INVITATION_ISSUE => 'Отправка приглашений в пределах полномочий',
            self::BACKOFFICE_INVITATION_MANAGE => 'Управление приглашениями в пределах полномочий',
            self::BACKOFFICE_WIDGET_VIEW => 'Просмотр виджетов дашборда',
            self::BACKOFFICE_WIDGET_CREATE => 'Создание виджетов дашборда',
            self::BACKOFFICE_WIDGET_EDIT => 'Изменение виджетов дашборда',
            self::BACKOFFICE_WIDGET_DELETE => 'Удаление виджетов дашборда',
            self::BACKOFFICE_STYLE_VIEW => 'Просмотр справочника CSS-классов',
            self::BACKOFFICE_STYLE_MANAGE => 'Создание, изменение и удаление CSS-классов',
            self::BACKOFFICE_THEME_VIEW => 'Просмотр тем оформления',
            self::BACKOFFICE_THEME_MANAGE => 'Создание, публикация и настройка тем оформления',
            self::BACKOFFICE_VENUE_MANAGE => 'Создание, изменение и удаление площадок и справочников в Filament',
            self::BACKOFFICE_VENUE_BOOKINGS_VIEW => 'Просмотр всех заявок, предзаявок, переписки и истории аренды в Filament',
            self::BACKOFFICE_VENUE_BOOKINGS_MANAGE => 'Участие поддержки в заявках: сообщения, решения и предложения аренды',
            self::BACKOFFICE_VENUE_INTEGRATIONS_VIEW => 'Просмотр настроек интеграций площадок',
            self::BACKOFFICE_VENUE_INTEGRATIONS_MANAGE => 'Настройка и активация источников интеграций площадок',
            self::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE => 'Ручной запуск разрешённых интеграций площадок',
            self::BACKOFFICE_VENUE_INTEGRATIONS_AUDIT => 'Просмотр журнала интеграций площадок',
            self::BACKOFFICE_VENUE_MODERATE => 'Рассмотрение заявок модерации площадок и разрешение дублей в Filament',
            self::BACKOFFICE_EVENT_MANAGE => 'Управление мероприятиями, участниками и их бронированиями в Filament',
            self::BACKOFFICE_CONTRACT_VIEW => 'Просмотр контрактов в бэк-офисе',
            self::BACKOFFICE_CONTRACT_MANAGE => 'Изменение условий и отзыв контрактов в бэк-офисе',
            self::BACKOFFICE_TEAM_MANAGE => 'Управление командами, участниками, составами и оформлением в Filament',
            self::BACKOFFICE_LEAGUE_VIEW => 'Просмотр лиг в Filament',
            self::BACKOFFICE_LEAGUE_CREATE => 'Создание лиг в Filament',
            self::BACKOFFICE_LEAGUE_EDIT => 'Редактирование лиг в Filament',
            self::BACKOFFICE_LEAGUE_DELETE => 'Удаление или архивирование лиг в Filament',
            self::BACKOFFICE_LEAGUE_TEAMS_MANAGE => 'Управление командами лиг в Filament',
            self::BACKOFFICE_SEASON_VIEW => 'Просмотр сезонов в Filament',
            self::BACKOFFICE_SEASON_CREATE => 'Создание сезонов в Filament',
            self::BACKOFFICE_SEASON_EDIT => 'Редактирование сезонов в Filament',
            self::BACKOFFICE_SEASON_DELETE => 'Удаление или архивирование сезонов в Filament',
            self::BACKOFFICE_SEASON_TEAMS_MANAGE => 'Управление командами сезонов в Filament',
            self::BACKOFFICE_TOURNAMENT_VIEW => 'Просмотр турниров в Filament',
            self::BACKOFFICE_TOURNAMENT_CREATE => 'Создание турниров в Filament',
            self::BACKOFFICE_TOURNAMENT_EDIT => 'Редактирование турниров в Filament',
            self::BACKOFFICE_TOURNAMENT_DELETE => 'Удаление или архивирование турниров в Filament',
            self::BACKOFFICE_TOURNAMENT_PARTICIPANTS_MANAGE => 'Управление участниками турниров в Filament',
            self::BACKOFFICE_SITE_MEDIA_VIEW => 'Просмотр медиабиблиотеки сайта',
            self::BACKOFFICE_SITE_MEDIA_UPLOAD => 'Загрузка изображений сайта',
            self::BACKOFFICE_SITE_MEDIA_EDIT => 'Редактирование и замена изображений сайта',
            self::BACKOFFICE_SITE_MEDIA_DELETE => 'Удаление изображений сайта',
            self::BACKOFFICE_SITE_MEDIA_RESTORE => 'Восстановление предыдущей версии изображения',
            self::BACKOFFICE_SITE_MEDIA_FOLDER_MANAGE => 'Управление папками медиабиблиотеки',
            self::BACKOFFICE_GRAPHQL_EXPLORER_VIEW => 'Доступ к GraphQL Explorer в Filament',
            self::BACKOFFICE_REST_API_EXPLORER_VIEW => 'Доступ к REST API / Swagger UI в Filament',
            self::BACKOFFICE_BUILDER_VIEW => 'Просмотр страниц, шаблонов и компонентов',
            self::BACKOFFICE_BUILDER_EDIT => 'Редактирование черновиков конструктора страниц',
            self::BACKOFFICE_BUILDER_PUBLISH => 'Публикация и восстановление страниц и компонентов',
            self::BACKOFFICE_BUILDER_CSS_VIEW => 'Просмотр CSS конструктора страниц',
            self::BACKOFFICE_BUILDER_CSS_EDIT => 'Редактирование CSS конструктора страниц',
            self::BACKOFFICE_BUILDER_CSS_PUBLISH => 'Публикация CSS конструктора страниц',
            self::BACKOFFICE_BUILDER_JS_VIEW => 'Просмотр JS конструктора страниц (будущий редактор)',
            self::BACKOFFICE_BUILDER_JS_EDIT => 'Редактирование JS конструктора страниц (будущий редактор)',
            self::BACKOFFICE_BUILDER_JS_PUBLISH => 'Публикация JS конструктора страниц (будущий редактор)',
        };
    }

    public function defaultAllowed(): bool
    {
        if (in_array($this, [self::CONTENT_MANAGE, self::EDIT_VENUES, self::EDIT_VENUE_BANNERS, self::OVERRIDE_COURT_GAME_SKILLS], true)) {
            return false;
        }

        if ($this->isBackoffice()) {
            return false;
        }

        return match ($this) {
            self::CREATE_EVENT, self::CREATE_TOURNAMENT,
            self::CREATE_LEAGUE, self::CREATE_SEASON, self::MANAGE_SYSTEM_ROLES, self::REVIEW_PROFILE_CHANGES,
            self::EDIT_OWN_PROFILE, self::EDIT_USER_PERSONAL_DATA, self::WALLET_USER_BALANCE_CREDIT, self::HANDLE_SUPPORT_TICKETS,
            self::OPERATOR_PRESENCE_VIEW, self::OPERATOR_SESSION_HISTORY_VIEW,
            self::OPERATOR_CONVERSATION_HANDLE, self::OPERATOR_MARKETING_SEND => false,
            default => true,
        };
    }

    public function defaultAllowedFor(UserSystemRoleEnum $systemRole): bool
    {
        if (in_array($this, [self::EDIT_VENUES, self::EDIT_VENUE_BANNERS, self::OVERRIDE_COURT_GAME_SKILLS], true)) {
            return $systemRole === UserSystemRoleEnum::SUPERADMIN;
        }

        // Legacy accounts remain readable until old references are retired.
        if ($this === self::CONTENT_MANAGE) {
            return $systemRole->atLeast(UserSystemRoleEnum::ADMIN)
                || in_array($systemRole, [UserSystemRoleEnum::MODERATOR, UserSystemRoleEnum::EDITOR], true);
        }

        if ($this->isBackoffice()) {
            if ($systemRole === UserSystemRoleEnum::SUPERADMIN) {
                return true;
            }

            // Existing confirmed admins retain their previous entry, widget
            // viewing/creation/editing permissions. Deletions/styles are opt-in.
            return $systemRole === UserSystemRoleEnum::ADMIN
                && in_array($this, [
                    self::BACKOFFICE_ACCESS, self::BACKOFFICE_WIDGET_VIEW,
                    self::BACKOFFICE_WIDGET_CREATE, self::BACKOFFICE_WIDGET_EDIT,
                ], true);
        }

        if ($this === self::WALLET_USER_BALANCE_CREDIT) {
            return $systemRole === UserSystemRoleEnum::SUPERADMIN;
        }

        if (in_array($this, [self::EDIT_OWN_PROFILE, self::REVIEW_PROFILE_CHANGES], true)) {
            return $systemRole->atLeast(UserSystemRoleEnum::ADMIN);
        }
        if ($this === self::EDIT_USER_PERSONAL_DATA) {
            return $systemRole === UserSystemRoleEnum::SUPERADMIN;
        }

        if (in_array($this, [self::MANAGE_SYSTEM_ROLES, self::HANDLE_SUPPORT_TICKETS,
            self::OPERATOR_PRESENCE_VIEW, self::OPERATOR_SESSION_HISTORY_VIEW,
            self::OPERATOR_CONVERSATION_HANDLE, self::OPERATOR_MARKETING_SEND], true)) {
            return $systemRole === UserSystemRoleEnum::SUPERADMIN;
        }

        return $systemRole->atLeast(UserSystemRoleEnum::ADMIN) || $this->defaultAllowed();
    }
}
