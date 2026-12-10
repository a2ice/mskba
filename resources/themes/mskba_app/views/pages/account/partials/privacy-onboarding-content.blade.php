@php
    $title = 'Настройка приватности';
    $selected = collect($selectedTypeValues ?? []);
    $privacyOptions = $privacyOptions ?? [];
    $profileOn = $selected->contains('profile');
    $searchOn = ($privacyOptions['discoverability'] ?? 'nobody') === 'everyone';
    $profileFields = [
        ['avatar', 'Аватар', 'Показывать фотографию в доступных разделах портала'],
        ['contacts', 'Контакты', 'Открыть опубликованные контактные данные'],
        ['profile_gender', 'Пол', 'Показывать пол в публичной анкете'],
        ['profile_age', 'Возраст', 'Показывать возраст без даты рождения'],
    ];
    $playerFields = [
        ['player_characteristics', 'Спортивные характеристики', 'Рост, вес, опыт и игровые позиции'],
        ['player_teams', 'Мои команды', 'Участие в командах'],
        ['player_sections', 'Мои секции', 'Посещаемые секции и тренировки'],
        ['player_games', 'Сыгранные игры', 'История участия в играх'],
        ['player_tournaments', 'Турниры', 'Турнирные результаты'],
    ];
@endphp

<div class="privacy-onboarding privacy-onboarding--guided" aria-labelledby="privacy-title">
        <header class="privacy-onboarding__intro">
            <p class="eyebrow accent">ПОСЛЕДНИЙ ШАГ РЕГИСТРАЦИИ</p>
            <h1 id="privacy-title">{{ $title }}</h1>
            <p class="privacy-onboarding__lead">
                Решите, какую информацию о вас смогут видеть другие участники.
                По умолчанию предложены открытые настройки. Можно изменить любой пункт сейчас или позже. Данные не публикуются до отдельного подтверждения.
            </p>
        </header>

        <div class="notice privacy-onboarding__reminder" role="status" data-onboarding-notice>
            <svg aria-hidden="true"><use href="#bell"/></svg>
            <div>
                <strong>Остался последний шаг регистрации</strong>
                <p>Выбери настройки ниже и нажми «Завершить регистрацию». Пока этот шаг не пройден, функции аккаунта ограничены.</p>
            </div>
        </div>

        @if ($errors->any())
            <div class="notice error-notice privacy-onboarding__errors" role="alert">
                <div>
                    <strong>Не удалось сохранить настройки</strong>
                    <p>Проверь выбранные параметры и повтори попытку.</p>
                </div>
            </div>
        @endif

        <form method="POST" action="{{ route('account.privacy.distribution.update') }}"
              class="privacy-onboarding__form" data-privacy-distribution>
            @csrf
            @method('PUT')
            <input type="hidden" name="privacy_hierarchy" value="1">

            <div class="privacy-onboarding__columns">
                <section class="panel privacy-onboarding__card privacy-onboarding__group"
                         aria-labelledby="privacy-profile-heading">
                    <div class="privacy-onboarding__group-heading">
                        <div>
                            <p class="eyebrow accent">01 / ТВОЙ ПРОФИЛЬ</p>
                            <h2 id="privacy-profile-heading">Видимость профиля</h2>
                            <p class="privacy-onboarding__card-description">
                                Разрешить другим участникам открывать твою страницу.
                            </p>
                        </div>
                        <label class="check-label switch-label privacy-onboarding__root-toggle">
                            <input type="checkbox" name="public[profile]" value="1"
                                   aria-label="Открыть профиль" aria-controls="privacy-profile-children"
                                   data-privacy-profile @checked($profileOn)>
                        </label>
                    </div>

                    <div class="privacy-onboarding__children" id="privacy-profile-children"
                         data-privacy-profile-children>
                        <p class="privacy-onboarding__children-heading">Отдельные разрешения</p>
                        @foreach ($profileFields as [$key, $label, $description])
                            <label class="check-label switch-label privacy-onboarding__option" for="privacy-{{ $key }}">
                                <span class="privacy-onboarding__option-copy">
                                    <strong>{{ $label }}</strong>
                                    <small>{{ $description }}</small>
                                </span>
                                <input type="checkbox" id="privacy-{{ $key }}"
                                       name="public[{{ $key }}]" value="1"
                                       data-privacy-option data-privacy-profile-child
                                       @checked($selected->contains($key))>
                            </label>
                        @endforeach

                        @if ($hasPlayerRole ?? false)
                            @php $playerOn = $selected->contains('role_player'); @endphp
                            <div class="privacy-onboarding__role-details" data-privacy-player-details>
                                <label class="check-label switch-label privacy-onboarding__option privacy-onboarding__player-toggle"
                                       for="privacy-role_player">
                                    <span class="privacy-onboarding__option-copy">
                                        <strong>Видимость игрока</strong>
                                        <small>Показывать твою страницу игрока</small>
                                    </span>
                                    <input type="checkbox" id="privacy-role_player" name="public[role_player]"
                                           value="1" data-privacy-option data-privacy-profile-child
                                           data-privacy-player-root aria-controls="privacy-player-children"
                                           aria-expanded="true"
                                           @checked($playerOn)>
                                </label>
                                <div class="privacy-onboarding__role-fields" id="privacy-player-children"
                                     data-privacy-player-children>
                                    @foreach ($playerFields as [$key, $label, $description])
                                        <label class="check-label switch-label privacy-onboarding__option"
                                               for="privacy-{{ $key }}">
                                            <span class="privacy-onboarding__option-copy">
                                                <strong>{{ $label }}</strong><small>{{ $description }}</small>
                                            </span>
                                            <input type="checkbox" id="privacy-{{ $key }}" name="public[{{ $key }}]"
                                                   value="1" data-privacy-option data-privacy-profile-child
                                                   data-privacy-player-child
                                                   @checked($selected->contains($key))>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        @foreach (($onboardingRoleFields ?? []) as $role => $fields)
                            @continue($role === 'player')
                            @foreach ($fields as $key)
                                @php $type = \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::from($key); @endphp
                                <label class="check-label switch-label privacy-onboarding__option" for="privacy-{{ $key }}">
                                    <span class="privacy-onboarding__option-copy"><strong>{{ $type->label() }}</strong></span>
                                    <input type="checkbox" id="privacy-{{ $key }}" name="public[{{ $key }}]" value="1"
                                           data-privacy-option @checked($selected->contains($key))>
                                </label>
                            @endforeach
                        @endforeach
                    </div>
                    <p class="privacy-onboarding__closed-hint" data-privacy-profile-closed @if ($profileOn) hidden @endif>
                        Страница профиля закрыта. Остальные разрешения действуют отдельно в доступных разделах.
                    </p>
                </section>

                <section class="panel privacy-onboarding__card privacy-onboarding__group"
                         aria-labelledby="privacy-discovery-heading"
                         data-privacy-search-group>
                    <div class="privacy-onboarding__group-heading">
                        <div>
                            <p class="eyebrow accent">02 / ПОИСК И ВЗАИМОДЕЙСТВИЯ</p>
                            <h2 id="privacy-discovery-heading">Видимость в поиске</h2>
                            <p class="privacy-onboarding__card-description">
                                Позволить находить вас в списках участников и при выборе адресатов приглашений.
                            </p>
                        </div>
                        <label class="check-label switch-label privacy-onboarding__root-toggle">
                            <input type="checkbox" name="privacy_options[discoverability]" value="everyone"
                                   aria-label="Показывать меня в поиске" aria-controls="privacy-discovery-children"
                                   data-privacy-search @checked($searchOn)>
                        </label>
                    </div>
                    <div class="privacy-onboarding__children" id="privacy-discovery-children"
                         data-privacy-search-children>
                        <p class="privacy-onboarding__children-heading">Кто может взаимодействовать со мной</p>
                        <div class="privacy-onboarding__selector-field">
                            <label for="privacy-messages">Кто может писать мне сообщения</label>
                            <span class="select-control"><select id="privacy-messages" name="privacy_options[messages]" data-privacy-search-child>
                                <option value="nobody" @selected(($privacyOptions['messages'] ?? 'nobody') === 'nobody')>Никто</option>
                                <option value="everyone" @selected(($privacyOptions['messages'] ?? 'nobody') === 'everyone')>Все участники портала</option>
                                <option value="my_connections" @selected(($privacyOptions['messages'] ?? 'nobody') === 'my_connections')>Мои связи</option>
                            </select><svg aria-hidden="true"><use href="#chevron-down"/></svg></span>
                            <p>Если вы сами напишете участнику, он сможет ответить вам даже при выборе «Никто». Чёрный список всегда имеет приоритет.</p>
                        </div>
                        <div class="privacy-onboarding__selector-field">
                            <label for="privacy-invitations">Кто может приглашать меня в группы</label>
                            <span class="select-control"><select id="privacy-invitations" name="privacy_options[group_invitations]" data-privacy-search-child>
                                <option value="nobody" @selected(($privacyOptions['group_invitations'] ?? 'nobody') === 'nobody')>Никто</option>
                                <option value="everyone" @selected(($privacyOptions['group_invitations'] ?? 'nobody') === 'everyone')>Все участники портала</option>
                                <option value="my_connections" @selected(($privacyOptions['group_invitations'] ?? 'nobody') === 'my_connections')>Мои связи</option>
                            </select><svg aria-hidden="true"><use href="#chevron-down"/></svg></span>
                            <p>
                                @if ($hasPlayerRole ?? false)
                                    Сюда входят и приглашения в команды. Отдельные правила для приглашений игрока доработаем позже.
                                @else
                                    Управляет доступностью для приглашений в группы и мероприятия.
                                @endif
                            </p>
                        </div>
                        <p class="privacy-onboarding__future">«Мои связи» — участники твоих команд и секций с действующим подтверждённым участием. Непринятые приглашения не учитываются.</p>
                    </div>
                    <p class="privacy-onboarding__closed-hint" data-privacy-search-closed @if ($searchOn) hidden @endif>
                        <span data-privacy-search-closed-text>
                            Вы не появляетесь в поиске. Разрешения на сообщения и приглашения сохраняются отдельно.
                        </span>
                    </p>
                </section>
            </div>

            @unless ($hideNotificationPreview ?? false)
                @include('theme::pages.account.partials.notification-channels-preview')
            @endunless

            <section class="panel privacy-onboarding__card privacy-onboarding__consent"
                     aria-labelledby="distribution-consent-title">
                <div class="privacy-onboarding__consent-header">
                    <div>
                        <p class="eyebrow accent">ОТДЕЛЬНОЕ СОГЛАСИЕ</p>
                        <h2 id="distribution-consent-title">Публикация персональных данных</h2>
                        <p class="privacy-onboarding__card-description">
                            Если ты разрешаешь публиковать выбранные персональные данные,
                            необходимо отдельное добровольное согласие.
                        </p>
                    </div>
                    <span class="badge" data-privacy-count>{{ $selected->count() }} выбрано</span>
                </div>
                <div class="privacy-onboarding__consent-body" data-privacy-consent-body>
                    <label class="check-label privacy-onboarding__consent-label">
                        <input type="checkbox" name="distribution_consent" value="1"
                               @checked(old('distribution_consent'))
                               @if ($errors->has('distribution_consent')) aria-invalid="true" aria-describedby="distribution-consent-error" @endif
                               data-privacy-consent>
                        <span>Я разрешаю MSKBA распространять <strong>только выбранные выше данные</strong>
                            на условиях <a href="{{ route('personal-data.distribution-consent') }}"
                            data-distribution-legal-open
                            data-distribution-legal-fragment="{{ route('legal.fragment.distribution') }}">отдельного согласия</a>.</span>
                    </label>
                    @error('distribution_consent')
                        <p id="distribution-consent-error" class="error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <p class="privacy-onboarding__closed-hint" data-privacy-no-consent hidden>
                    Ты ничего не публикуешь — отдельное согласие не требуется.
                </p>
                @if ($hasActiveConsent ?? false)
                    <p class="privacy-onboarding__historical">Предыдущее согласие будет отозвано и заменено новым.</p>
                @endif
            </section>

            <div class="privacy-onboarding__footer">
                <div class="privacy-onboarding__footer-copy">
                    <strong>Ты управляешь приватностью.</strong>
                    <span>Изменить эти настройки можно будет в аккаунте.</span>
                </div>
                <div class="privacy-onboarding__actions">
                    <button class="button secondary" type="submit" name="action" value="private" formnovalidate>Закрыть всё и завершить</button>
                    <button class="button primary" type="submit" name="action" value="save">Завершить регистрацию</button>
                </div>
            </div>
        </form>
    </div>
