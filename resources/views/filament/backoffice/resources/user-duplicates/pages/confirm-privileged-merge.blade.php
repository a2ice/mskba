<x-filament-panels::page>
    @php($candidate = $this->candidate())
    @php($primaryId = \App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::privilegedPrimaryId($candidate))
    @php($primary = $candidate->user_id === $primaryId ? $candidate->user : $candidate->duplicateUser)
    @php($source = $candidate->user_id === $primaryId ? $candidate->duplicateUser : $candidate->user)
    <x-filament::section heading="Кандидат №{{ $candidate->id }}">
        <div class="grid gap-4 md:grid-cols-2">
            <div>
                <p class="font-medium">Основной аккаунт (неизменяемый)</p>
                <p>{{ \App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::label($primary, $primaryId) }}</p>
                <p>Роль суперадминистратора сохраняется.</p>
            </div>
            <div>
                <p class="font-medium">Присоединяемый аккаунт</p>
                <p>{{ \App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::label($source, $source->id) }}</p>
                <p>Прежний пароль, сессии и токены будут отозваны. Подтверждённые контакты и привязки сохранятся.</p>
            </div>
        </div>
    </x-filament::section>
    <x-filament::section heading="Контакты и привязки после объединения">
        <p>Различающиеся контакты сохранятся, совпадающие будут объединены с сохранением подтверждения. Подтверждённые способы входа обоих аккаунтов будут доступны в основном аккаунте.</p>
        <div class="grid gap-4 md:grid-cols-2">
            @foreach([$primary, $source] as $owner)
                <div class="space-y-2">
                    <h4 class="font-medium">{{ $owner->id === $primaryId ? 'Уже в основном аккаунте' : 'Из присоединяемого аккаунта' }}</h4>
                    @forelse($owner->identityContactsQuery()->orderByDesc('is_primary')->orderBy('type')->orderBy('id')->get() as $contact)
                        <p class="break-words">{{ $contact->type->label() }}: {{ $contact->displayValue() }}
                            · {{ $contact->hasBeenVerified() ? 'Подтверждён' : 'Не подтверждён' }}
                            @if($contact->is_primary) · Основной @endif
                        </p>
                    @empty
                        <p>Нет контактов.</p>
                    @endforelse
                    @foreach(\App\Modules\Telegram\Domain\Models\TelegramAccount::query()->whereIn('user_id', $owner->identityIds())->get() as $binding)
                        <p>Вход через Telegram: {{ $binding->username ? '@'.$binding->username : 'ID '.$binding->telegram_user_id }}</p>
                    @endforeach
                    @foreach(\App\Modules\Vk\Domain\Models\VkAccount::query()->whereIn('user_id', $owner->identityIds())->get() as $binding)
                        <p>Вход через VK: ID {{ $binding->vk_user_id }}</p>
                    @endforeach
                </div>
            @endforeach
        </div>
    </x-filament::section>
    <x-filament::section heading="Подтверждение">
        @if(session('privileged_merge_error'))
            <p role="alert" class="text-danger-600">{{ session('privileged_merge_error') }}</p>
        @endif
        <form method="POST" action="{{ route('backoffice.user-duplicates.privileged-merge', $candidate) }}" class="space-y-4" wire:ignore>
            @csrf
            <label class="block">
                <span>Твой текущий пароль</span>
                <x-filament::input.wrapper>
                    <x-filament::input type="password" name="current_password" autocomplete="current-password" required maxlength="1024"/>
                </x-filament::input.wrapper>
            </label>
            <label class="flex items-center gap-2">
                <x-filament::input.checkbox name="confirm_merge" value="1" required/>
                <span>Я проверил оба аккаунта и подтверждаю присоединение.</span>
            </label>
            <div class="flex flex-wrap gap-3">
                <x-filament::button type="submit" color="warning">Присоединить к моему аккаунту</x-filament::button>
                <x-filament::button tag="a" color="gray" :href="\App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::getUrl('index')">К списку дублей</x-filament::button>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
