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
                <p>Прежний пароль, сессии, токены и способы входа будут отключены.</p>
            </div>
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
