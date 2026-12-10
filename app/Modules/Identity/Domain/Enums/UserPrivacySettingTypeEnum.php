<?php

namespace App\Modules\Identity\Domain\Enums;

enum UserPrivacySettingTypeEnum: string
{
    case DISCOVERABILITY = 'discoverability';
    case CONTACTS = 'contacts';
    case MESSAGES = 'messages';
    case GROUP_INVITATIONS = 'group_invitations';
    case WALLET_TRANSFER_REQUESTS = 'wallet_transfer_requests';
    case PROFILE = 'profile';
    case AVATAR = 'avatar';
    case PROFILE_GENDER = 'profile_gender';
    case PROFILE_AGE = 'profile_age';
    case ROLE_PLAYER = 'role_player';
    case ROLE_COACH = 'role_coach';
    case ROLE_REFEREE = 'role_referee';
    case ROLE_STATISTICIAN = 'role_statistician';
    case ROLE_MEDIA = 'role_media';
    case ROLE_VENUE_RELATED = 'role_venue_related';
    case ROLE_ORGANIZER = 'role_organizer';
    case PLAYER_CHARACTERISTICS = 'player_characteristics';
    case PLAYER_TEAMS = 'player_teams';
    case PLAYER_SECTIONS = 'player_sections';
    case PLAYER_GAMES = 'player_games';
    case PLAYER_TOURNAMENTS = 'player_tournaments';
    case COACH_SECTIONS = 'coach_sections';
    case MEDIA_MATERIALS = 'media_materials';
    case VENUE_VENUES = 'venue_venues';
    case REFEREE_EVENTS = 'referee_events';
    case STATISTICIAN_EVENTS = 'statistician_events';

    public function label(): string
    {
        return match ($this) {
            self::DISCOVERABILITY => 'Видимость в поиске',
            self::CONTACTS => 'Показывать мои контакты',
            self::MESSAGES => 'Кто может писать мне сообщения',
            self::GROUP_INVITATIONS => 'Кто может добавлять меня в группы',
            self::WALLET_TRANSFER_REQUESTS => 'Разрешить запрос на перевод баллов',
            self::PROFILE => 'Публичная страница профиля',
            self::AVATAR => 'Видимость аватара',
            self::PROFILE_GENDER => 'Пол в профиле',
            self::PROFILE_AGE => 'Возраст в профиле',
            self::ROLE_PLAYER => 'Страница игрока',
            self::ROLE_COACH => 'Страница тренера',
            self::ROLE_REFEREE => 'Страница судьи',
            self::ROLE_STATISTICIAN => 'Страница статиста',
            self::ROLE_MEDIA => 'Страница медиа',
            self::ROLE_VENUE_RELATED => 'Страница представителя площадки',
            self::ROLE_ORGANIZER => 'Страница организатора мероприятий',
            self::PLAYER_CHARACTERISTICS => 'Игровые характеристики',
            self::PLAYER_TEAMS => 'Команды игрока',
            self::PLAYER_SECTIONS => 'Участие игрока в секциях',
            self::PLAYER_GAMES => 'Сыгранные игры',
            self::PLAYER_TOURNAMENTS => 'Турниры игрока',
            self::COACH_SECTIONS => 'Секции тренера',
            self::MEDIA_MATERIALS => 'Материалы медиа',
            self::VENUE_VENUES => 'Площадки под управлением',
            self::REFEREE_EVENTS => 'Мероприятия судьи',
            self::STATISTICIAN_EVENTS => 'Мероприятия статиста',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::DISCOVERABILITY => 'Кто сможет находить вас по логину или никнейму во внутренних списках выбора пользователей. Закрытый профиль и его персональные данные не открываются. Публичный каталог и статус аккаунта проверяются отдельно.',
            self::CONTACTS => 'Кому доступны опубликованные вами контактные данные.',
            self::PROFILE_GENDER => 'Показывать пол на открытой странице профиля.',
            self::PROFILE_AGE => 'Показывать возраст (не дату рождения) на открытой странице профиля.',
            self::MESSAGES => 'Кому разрешено писать вам первым. Если вы сами написали участнику, он может ответить в этой переписке даже при настройке «Никому». Блокировка пользователя всегда запрещает общение.',
            self::GROUP_INVITATIONS => 'Кто сможет приглашать вас в команды, чаты и другие группы.',
            self::WALLET_TRANSFER_REQUESTS => 'Кто может присылать запрос на добровольный перевод бонусов. Сам запрос ничего не списывает.',
            self::AVATAR => 'Кому показывать ваш аватар в профиле, списках участников и других доступных разделах портала. Не открывает закрытый профиль и учитывает согласие на распространение данных.',
            self::PROFILE, self::ROLE_COACH, self::COACH_SECTIONS => 'Видимость в профиле. Имя, аватар, роль тренера и открытые секции действующего тренера всегда публичны; остальные данные сохраняют свои ограничения.',
            default => 'Кому доступна эта страница или блок профиля. Видимость блока не открывает закрытую страницу.',
        };
    }

    /**
     * Settings that may expose personal data to an unlimited circle of portal visitors.
     *
     * @return list<self>
     */
    public static function distributionTypes(): array
    {
        return [
            self::CONTACTS,
            self::PROFILE,
            self::AVATAR,
            self::PROFILE_GENDER,
            self::PROFILE_AGE,
            self::ROLE_PLAYER,
            self::ROLE_COACH,
            self::ROLE_REFEREE,
            self::ROLE_STATISTICIAN,
            self::ROLE_MEDIA,
            self::ROLE_VENUE_RELATED,
            self::ROLE_ORGANIZER,
            self::PLAYER_CHARACTERISTICS,
            self::PLAYER_TEAMS,
            self::PLAYER_SECTIONS,
            self::PLAYER_GAMES,
            self::PLAYER_TOURNAMENTS,
            self::COACH_SECTIONS,
            self::MEDIA_MATERIALS,
            self::VENUE_VENUES,
            self::REFEREE_EVENTS,
            self::STATISTICIAN_EVENTS,
        ];
    }

    public function requiresDistributionConsent(): bool
    {
        return in_array($this, self::distributionTypes(), true);
    }

    public function defaultVisibility(): UserPrivacyVisibilityEnum
    {
        return match ($this) {
            self::DISCOVERABILITY, self::GROUP_INVITATIONS, self::WALLET_TRANSFER_REQUESTS, self::PROFILE, self::AVATAR => UserPrivacyVisibilityEnum::EVERYONE,
            default => UserPrivacyVisibilityEnum::NOBODY,
        };
    }
}
