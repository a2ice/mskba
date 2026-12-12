@extends('theme::layouts.account', ['title' => 'Приватность'])

@section('account-heading')
    @include('theme::pages.account.partials.section-heading', [
        'heading' => 'Приватность',
        'intro' => 'Управляйте видимостью профиля и тем, кто может с вами взаимодействовать.',
    ])
@endsection

@section('account-content')
    <x-flash-banner />
    @if($errors->any())
        <div class="error" role="alert">{{ $errors->first() }}</div>
    @endif
    @if($user)
        <section class="panel app-appearance-settings app-settings-panel" aria-labelledby="account-privacy-title">
            <h2 id="account-privacy-title">Настройки приватности</h2>
            <p class="muted">Режим «Всем» для персональных данных означает публичное распространение. При расширении перечня публичных данных или обновлении согласия потребуется подтверждение. Ограничить доступ можно без нового согласия.</p>
            <form
                method="POST"
                action="{{ route('account.settings.privacy.update') }}"
                class="app-settings-panel__password-form account-privacy__form"
                data-distribution-consent-form
                data-distribution-consent-current="{{ implode(',', $distributionConsentAllowedTypes ?? []) }}"
                data-distribution-consent-refresh="{{ ! empty($distributionConsentRequiresRefresh) ? '1' : '0' }}"
            >
                @csrf
                @method('PUT')

                @php
                    $privacyGroups = collect($privacySettingTypes)
                        ->reject(fn ($type) => $type->value === 'wallet_transfer_requests')
                        ->groupBy(fn ($type) => match (true) {
                            in_array($type->value, ['profile', 'discoverability'], true) => 'Видимость профиля и поиск',
                            in_array($type->value, ['avatar', 'contacts', 'profile_gender', 'profile_age'], true) => 'Персональные данные',
                            in_array($type->value, ['messages', 'group_invitations'], true) => 'Общение и приглашения',
                            str_starts_with($type->value, 'role_') => 'Страницы ролей',
                            str_starts_with($type->value, 'player_') => 'Данные игрока',
                            default => 'Данные других ролей',
                        });
                @endphp
                @foreach($privacyGroups as $groupTitle => $groupTypes)
                    <section class="account-privacy__group">
                        <h3>{{ $groupTitle }}</h3>
                        @foreach($groupTypes as $type)
                    @php
                        $setting = $privacySettings->get($type->value);
                        $visibility = old(
                            "privacy.{$type->value}.visibility",
                            $setting?->visibility->value ?? $type->defaultVisibility()->value,
                        );
                        $allowedUsers = $privacyAllowedUsers->get($type->value, collect());
                    @endphp

                    <fieldset
                        class="account-privacy__rule app-settings-panel__field"
                        data-privacy-rule
                        data-user-search-url="{{ route('account.settings.privacy.users') }}"
                        @if($type->requiresDistributionConsent()) data-distribution-consent-type="{{ $type->value }}" @endif
                        @if($setting?->admin_public_access && !in_array($type->value, $distributionConsentAllowedTypes ?? [], true)) data-distribution-consent-admin="1" @endif
                    >
                        <legend>{{ $type->label() }}</legend>
                        <p class="account-privacy__description">{{ $type->description() }}</p>
                        @if($setting?->admin_public_access)
                            <p class="muted">Публичный доступ установлен администратором на отдельном основании. Это не ваше согласие. Вы можете изменить видимость.</p>
                        @endif

                        <label class="form-label account-privacy__access-label" for="privacy-{{ $type->value }}">Доступ</label>
                        <span class="select-control app-appearance-settings__select">
                        <select id="privacy-{{ $type->value }}" class="account-privacy__visibility" name="privacy[{{ $type->value }}][visibility]" data-privacy-visibility>
                            @foreach($privacyVisibilities as $visibilityOption)
                                @continue($visibilityOption === \App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum::MY_CONNECTIONS && ! in_array($type, [\App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::MESSAGES, \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::GROUP_INVITATIONS], true))
                                <option value="{{ $visibilityOption->value }}" @selected($visibility === $visibilityOption->value)>{{ $visibilityOption->label() }}</option>
                            @endforeach
                        </select>
                            <svg aria-hidden="true" focusable="false"><use href="#chevron-down"/></svg>
                        </span>

                        @error("privacy.{$type->value}.visibility")<div class="error">{{ $message }}</div>@enderror

                        <div class="account-privacy__users" data-privacy-users @if($visibility !== \App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum::SELECTED_USERS->value) hidden @endif>
                            <label class="form-label" for="privacy-users-{{ $type->value }}">Разрешённые пользователи</label>
                            <div class="field-group predictive-search__input-wrap">
                                <input id="privacy-users-{{ $type->value }}" type="text" class="predictive-search__input" placeholder="Имя или логин" autocomplete="off" data-privacy-user-search>
                                <button type="button" class="predictive-search__control" data-privacy-user-control hidden aria-label="Очистить поиск"></button>
                                <div class="predictive-search__list account-privacy__results d-none" role="listbox" data-privacy-user-results></div>
                            </div>
                            <p class="predictive-search__message account-privacy__search-message text-muted" data-privacy-user-message>Введите не менее двух символов.</p>
                            <div class="account-privacy__selected" data-privacy-selected>
                                @foreach($allowedUsers as $allowedUser)
                                    @php
                                        $allowedName = app(\App\Modules\Identity\Application\Services\SearchDiscoverableUsers::class)->displayName($allowedUser, $user);
                                    @endphp
                                    <span class="account-privacy__chip" data-privacy-user-id="{{ $allowedUser->id }}">
                                        <span>{{ $allowedName }}</span>
                                        @if($allowedUser->username)<small>{{ '@'.$allowedUser->username }}</small>@endif
                                        <input type="hidden" name="privacy[{{ $type->value }}][allowed_user_ids][]" value="{{ $allowedUser->id }}">
                                        <button type="button" aria-label="Убрать {{ $allowedName }}" data-privacy-user-remove>×</button>
                                    </span>
                                @endforeach
                            </div>
                            @error("privacy.{$type->value}.allowed_user_ids")<div class="error">{{ $message }}</div>@enderror
                            @error("privacy.{$type->value}.allowed_user_ids.*")<div class="error">{{ $message }}</div>@enderror
                        </div>
                    </fieldset>
                        @endforeach
                    </section>
                @endforeach

                @if($distributionConsentEnforced ?? false)
                    <section
                        class="panel account-privacy__consent"
                        id="privacy-distribution-consent"
                        aria-labelledby="privacy-distribution-consent-title"
                        data-distribution-consent-panel
                        @if(!$errors->has('distribution_consent')) hidden @endif
                    >
                        <h3 id="privacy-distribution-consent-title">Публичное распространение персональных данных</h3>

                        <div data-distribution-consent-accept>
                            <p class="muted">
                                Перечень публичных данных расширился либо требуется личное подтверждение или обновление согласия. Подтверди разрешение на распространение выбранных данных.
                            </p>

                            <label class="check-label privacy-onboarding__consent-label">
                                <input
                                    type="checkbox"
                                    name="distribution_consent"
                                    value="1"
                                    @checked(old('distribution_consent'))
                                    data-distribution-consent-checkbox
                                >
                                <span class="privacy-consent__text">
                                    Я разрешаю MSKBA распространять выбранные выше персональные данные в публичных разделах портала
                                    на условиях
                                    <a href="{{ route('personal-data.distribution-consent') }}" target="_blank" rel="noopener" data-distribution-legal-open>отдельного согласия на распространение персональных данных</a>.
                                </span>
                            </label>
                        </div>

                        <p class="muted mb-0" data-distribution-consent-revoke hidden>
                            После сохранения действующее согласие на публичное распространение будет отозвано.
                        </p>

                        @error('distribution_consent')
                            <div class="error mt-2">{{ $message }}</div>
                        @enderror
                    </section>
                @endif

                <footer class="panel account-privacy__save-bar" data-privacy-save-bar data-app-keyboard-hide>
                    @if($distributionConsentEnforced ?? false)
                        <a class="account-privacy__consent-hint" href="#privacy-distribution-consent" data-distribution-consent-hint hidden>Необходимо подтвердить согласие</a>
                    @endif
                    <button type="submit" class="button primary">Сохранить настройки</button>
                </footer>
            </form>
        </section>
    @endif
@endsection
