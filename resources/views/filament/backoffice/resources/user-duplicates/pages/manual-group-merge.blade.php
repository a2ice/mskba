<x-filament-panels::page>
    @php($resource = \App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource::class)
    @php($backUrl = $resource::getUrl('index', panel: 'backoffice'))
    @if($reviewError)
        <x-filament::section heading="Объединение недоступно">
            <p role="alert" class="text-danger-600">{{ $reviewError }}</p>
            @if($this->primaryId !== null)
                <x-filament::button tag="a" color="gray" :href="$resource::getUrl('manual-merge', ['users' => $this->userIds], panel: 'backoffice')">Изменить основной аккаунт</x-filament::button>
            @endif
            <x-filament::button tag="a" color="gray" :href="$backUrl">К списку дублей</x-filament::button>
        </x-filament::section>
    @else
        <x-filament::section heading="Основной аккаунт">
            @if($review['protected'])
                <p>{{ $resource::label($review['primary'], $review['primary']->id) }} · Суперадминистратор</p>
                <p>Направление защищено, системная роль сохраняется.</p>
            @else
                <form method="GET" action="{{ $resource::getUrl('manual-merge', panel: 'backoffice') }}" class="flex flex-wrap items-end gap-3" wire:ignore>
                    @foreach($review['ids'] as $id)
                        <input type="hidden" name="users[]" value="{{ $id }}">
                    @endforeach
                    <label class="block flex-1">
                        <span>Выберите, какой аккаунт останется основным</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select name="primary" required>
                                <option value="">Выберите аккаунт</option>
                                @foreach($review['rows'] as $row)
                                    <option value="{{ $row['user']->id }}" @selected($review['primary']?->id === $row['user']->id)>{{ $resource::label($row['user'], $row['user']->id) }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <x-filament::button type="submit" color="gray">Сравнить</x-filament::button>
                </form>
            @endif
        </x-filament::section>
        <x-filament::section heading="Выбранные аккаунты">
            <div class="grid gap-4 md:grid-cols-2">
                @foreach($review['rows'] as $row)
                    @php($user = $row['user'])
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700 space-y-2">
                        <h3 class="font-semibold">{{ $resource::label($user, $user->id) }}</h3>
                        <p>{{ $user->system_role->label() }} · {{ $user->status->label() }}</p>
                        @if($review['primary']?->id === $user->id)
                            <p class="font-medium text-success-600">Основной аккаунт</p>
                        @elseif($review['primary'])
                            <p class="text-gray-500">Присоединяемый аккаунт</p>
                        @endif
                        @forelse($row['contacts'] as $contact)
                            <p class="break-words">{{ $contact->type->label() }}: {{ $contact->displayValue() }}
                                · {{ $contact->hasBeenVerified() ? 'Подтверждён' : 'Не подтверждён' }}
                                @if($contact->is_primary) · Основной @endif
                            </p>
                        @empty
                            <p>Нет контактов.</p>
                        @endforelse
                        @foreach($row['telegram'] as $binding)
                            <p>Вход через Telegram: {{ $binding->username ? '@'.$binding->username : 'ID '.$binding->telegram_user_id }}</p>
                        @endforeach
                        @foreach($row['vk'] as $binding)
                            <p>Вход через VK: ID {{ $binding->vk_user_id }}</p>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </x-filament::section>
        @if($confirmationToken)
            <x-filament::section heading="Итоговый набор контактов">
                <p>Совпадения объединяются, подтверждённость сохраняется. Подтверждённый основной контакт выбранного аккаунта сохраняет приоритет. Различные привязки Telegram и VK остаются доступными для нового входа.</p>
                <div class="space-y-1">
                    @forelse($review['combined'] as $contact)
                        <p class="break-words">{{ $contact->type->label() }}: {{ $contact->displayValue() }} · {{ $contact->hasBeenVerified() ? 'Подтверждён' : 'Не подтверждён' }}</p>
                    @empty
                        <p>Нет контактов.</p>
                    @endforelse
                </div>
            </x-filament::section>
            <x-filament::section heading="Подтверждение">
                @if(session('manual_merge_error'))
                    <p role="alert" class="text-danger-600">{{ session('manual_merge_error') }}</p>
                @endif
                <p>Прежние пароли, сессии и токены присоединяемых аккаунтов будут отозваны. Объединение всей группы выполняется одной операцией.</p>
                <form method="POST" action="{{ route('backoffice.user-duplicates.manual-merge') }}" class="space-y-4" wire:ignore>
                    @csrf
                    <input type="hidden" name="selection" value="{{ $confirmationToken }}">
                    <label class="block">
                        <span>Причина объединения</span>
                        <x-filament::input.wrapper>
                            <textarea name="reason" class="w-full border-0 bg-transparent text-sm" required maxlength="1000" rows="3"></textarea>
                        </x-filament::input.wrapper>
                    </label>
                    <label class="flex items-center gap-2">
                        <x-filament::input.checkbox name="confirm_merge" value="1" required/>
                        <span>Я проверил все аккаунты и подтверждаю объединение.</span>
                    </label>
                    @if($review['elevated'])
                        <label class="flex items-center gap-2">
                            <x-filament::input.checkbox name="confirm_privileged" value="1" required/>
                            <span>Я проверил системные роли и отдельно подтверждаю операцию.</span>
                        </label>
                    @endif
                    @if($review['protected'])
                        <label class="block">
                            <span>Твой текущий пароль</span>
                            <x-filament::input.wrapper>
                                <x-filament::input type="password" name="current_password" autocomplete="current-password" maxlength="1024" required/>
                            </x-filament::input.wrapper>
                        </label>
                    @endif
                    <div class="flex flex-wrap gap-3">
                        <x-filament::button type="submit" color="warning">Объединить {{ count($review['ids']) }} аккаунта</x-filament::button>
                        <x-filament::button tag="a" color="gray" :href="$backUrl">Отмена</x-filament::button>
                    </div>
                </form>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
