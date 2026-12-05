<div class="space-y-4">
    <x-filament::section heading="Общая информация">
        <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            @foreach([
                'ID' => $target->id,
                'Логин' => $target->username,
                'Никнейм' => $target->nickname,
                'Состояние' => $target->isAnonymized() ? ($target->anonymizationFilesPending() ? 'Обезличен, очистка файлов' : 'Удалён навсегда') : 'Удалён',
                'Статус' => $target->isAnonymized() ? 'Восстановление невозможно' : $target->status?->label(),
                'Системная роль' => $target->system_role?->label(),
                'Тип аккаунта' => $target->is_test_account ? 'Тестовый' : 'Обычный',
                'Зарегистрирован' => $target->created_at?->format('d.m.Y H:i'),
                'Удалён' => $target->deleted_at?->format('d.m.Y H:i'),
                'Обезличен' => $target->anonymized_at?->format('d.m.Y H:i'),
                'Способ удаления' => $target->self_deleted_at ? 'Самостоятельное' : 'Административное',
            ] as $label => $value)
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="break-words font-medium">{{ $value ?? '—' }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="Профиль">
        <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            @foreach([
                'Фамилия' => $target->profile?->last_name,
                'Имя' => $target->profile?->first_name,
                'Отчество' => $target->profile?->middle_name,
            ] as $label => $value)
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="break-words font-medium">{{ $value ?? '—' }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>
</div>
