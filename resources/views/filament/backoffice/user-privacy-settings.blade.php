@php
    use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserResource;
    use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
    use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
    use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum;
    use App\Modules\Identity\Domain\Models\UserConsent;

    $target = $editedUser?->fresh();
    $target = $target?->canonical();
    $canInspect = $target !== null && BackofficeUserResource::canEdit($target);
@endphp

@if($canInspect)
    @php
        $settings = $target->privacySettings()->with('allowedUsers')->get()
            ->keyBy(fn ($setting) => $setting->type->value);
        $consents = app(PersonalDataDistributionConsentService::class);
        $consentHistory = $target->consents()
            ->where('type', UserConsent::TYPE_PERSONAL_DATA_DISTRIBUTION)
            ->latest('id')
            ->get(['id', 'user_id', 'source', 'document_version', 'accepted_at', 'revoked_at', 'created_at']);
        $consent = $consentHistory->whereNull('revoked_at')
            ->sortByDesc(fn ($entry) => [$entry->accepted_at?->getTimestamp(), $entry->id])->first();
        $currentVersion = (string) config('legal.personal_data_distribution_consent_version');
        $sourceLabel = static fn (string $source): string => match ($source) {
            'admin_confirmed' => 'Через администратора',
            'public_data_setup' => 'Подтверждено пользователем при настройке аккаунта',
            'public_data_settings' => 'Подтверждено пользователем в настройках',
            'mobile_api_privacy_settings' => 'Подтверждено пользователем в мобильном приложении',
            default => $source,
        };
    @endphp
    <x-filament::section heading="Настройки приватности" description="Сохранённые настройки и значения по умолчанию. Согласие на распространение данных проверяется отдельно.">
        <div class="space-y-2 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span>Настройка распространения данных</span>
                <x-filament::badge :color="$consents->requiresSetup($target) ? 'warning' : 'gray'">
                    {{ $consents->requiresSetup($target) ? 'Не завершена' : ($consents->isEnforcedFor($target) ? 'Завершена' : 'Исторический аккаунт') }}
                </x-filament::badge>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span>Согласие на публичное распространение</span>
                <x-filament::badge :color="$consent ? 'success' : 'gray'">
                    {{ $consent ? 'Есть действующая запись' : 'Нет действующей записи' }}
                </x-filament::badge>
            </div>
            @if($consent)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Источник согласия</span>
                    <span>{{ $sourceLabel($consent->source) }}</span>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Дата принятия</span>
                    <span>{{ $consent->accepted_at?->format('d.m.Y H:i:s') ?? '—' }}</span>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Версия документа</span>
                    <span class="flex flex-wrap items-center gap-2">
                        {{ $consent->document_version }}
                        <x-filament::badge :color="$consent->document_version === $currentVersion ? 'success' : 'warning'">
                            {{ $consent->document_version === $currentVersion ? 'Актуальная' : 'Требуется обновление' }}
                        </x-filament::badge>
                    </span>
                </div>
                @if($consent->source === 'admin_confirmed')
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        При первом самостоятельном сохранении настроек потребуется личное подтверждение, если остаются публичные персональные данные.
                    </p>
                @endif
            @endif
        </div>
        <div class="mskba-bo-table mskba-bo-table--cards">
            <table class="mskba-bo-table__table">
                <thead><tr class="border-b text-left">
                    <th class="p-3">Настройка</th>
                    <th class="p-3">Значение</th>
                    <th class="p-3">Дополнительные условия</th>
                    <th class="p-3">Действия</th>
                </tr></thead>
                <tbody>
                    @foreach(UserPrivacySettingTypeEnum::cases() as $type)
                        @php
                            $setting = $settings->get($type->value);
                            $visibility = $setting?->visibility ?? $type->defaultVisibility();
                        @endphp
                        <tr class="border-b" wire:key="privacy-inspect-{{ $type->value }}">
                            <td data-label="Настройка">{{ $type->label() }}</td>
                            <td data-label="Значение">
                                <x-filament::badge>{{ $visibility->label() }}</x-filament::badge>
                                @unless($setting)
                                    <div class="text-sm text-gray-500">По умолчанию</div>
                                @endunless
                            </td>
                            <td data-label="Дополнительные условия">
                                @if($visibility === UserPrivacyVisibilityEnum::SELECTED_USERS)
                                    @forelse($setting?->allowedUsers ?? collect() as $allowed)
                                        <div>{{ $allowed->username ?? ('#'.$allowed->id) }}</div>
                                    @empty
                                        <span class="text-gray-500">Нет выбранных пользователей</span>
                                    @endforelse
                                @endif
                                @if($visibility === UserPrivacyVisibilityEnum::EVERYONE && $type->requiresDistributionConsent() && $consents->isEnforcedFor($target))
                                    <div class="text-sm">{{ $consents->requiresSetup($target) ? 'Публичный доступ ограничен незавершённой настройкой' : ($setting?->admin_public_access ? 'Самостоятельное основание администратора (см. аудит)' : ($consents->allows($target, $type) ? 'Согласие на этот тип зафиксировано' : 'Публичный доступ ограничен: нет основания')) }}</div>
                                @endif
                            </td>
                            <td data-label="Действия">
                                <x-filament::button size="sm" type="button" color="gray" wire:click="mountAction('editPrivacySetting', { type: '{{ $type->value }}' })">Изменить</x-filament::button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-sm text-gray-500">Просмотр не изменяет настройки, согласия или статус онбординга.</p>
    </x-filament::section>

    <x-filament::section heading="История согласий" collapsible collapsed>
        <div class="mskba-bo-table mskba-bo-table--cards">
            <table class="mskba-bo-table__table">
                <thead><tr class="border-b text-left">
                    <th scope="col" class="p-3">Дата принятия</th>
                    <th scope="col" class="p-3">Источник</th>
                    <th scope="col" class="p-3">Версия документа</th>
                    <th scope="col" class="p-3">Дата отзыва</th>
                    <th scope="col" class="p-3">Статус</th>
                </tr></thead>
                <tbody>
                    @forelse($consentHistory as $entry)
                        <tr class="border-b" wire:key="privacy-consent-{{ $entry->id }}">
                            <td data-label="Дата принятия">{{ $entry->accepted_at?->format('d.m.Y H:i:s') ?? '—' }}</td>
                            <td data-label="Источник">{{ $sourceLabel($entry->source) }}</td>
                            <td data-label="Версия документа">{{ $entry->document_version }}</td>
                            <td data-label="Дата отзыва">{{ $entry->revoked_at?->format('d.m.Y H:i:s') ?? '—' }}</td>
                            <td data-label="Статус">
                                <x-filament::badge :color="$entry->id === $consent?->id ? 'success' : 'gray'">
                                    {{ $entry->id === $consent?->id ? 'Действующее' : ($entry->revoked_at ? 'Отозвано' : 'Не отозвано') }}
                                </x-filament::badge>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="mskba-bo-table__empty">Согласий на публичное распространение пока нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
@endif
