<div class="space-y-4">
    <p>Статус: {{ $record->status->label() }} · Score: {{ $record->score ?? '—' }}</p>
    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        @foreach($accounts as $account)
            @if($account === null)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">Аккаунт недоступен или удалён.</div>
                @continue
            @endif
            @php($user = $account['user'])
            <div class="space-y-2 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                <h3 class="font-semibold">#{{ $user->id }} · {{ $user->profile?->first_name }} {{ $user->profile?->last_name }}</h3>
                @if($account['url'])
                    <x-filament::link :href="$account['url']" target="_blank">Карточка пользователя #{{ $account['canonical']->id }}</x-filament::link>
                @endif
                <p>Логин: {{ $user->username ?? '—' }}</p>
                <p>Никнейм: {{ $user->nickname ?? '—' }}</p>
                <p>Роль: {{ $account['canonical']->system_role->label() }} · {{ $account['canonical']->status->label() }}</p>
                <p>Отчество: {{ $user->profile?->middle_name ?? '—' }}</p>
                <p>Дата рождения: {{ $user->profile?->birth_date?->format('d.m.Y') ?? '—' }}</p>
                <p>Пол: {{ $user->profile?->gender?->label() ?? '—' }}</p>
                <p>Регистрация: {{ $user->registration_channel?->label() ?? '—' }} · {{ $user->created_at?->format('d.m.Y H:i') ?? '—' }}</p>
                <p>Полнота: {{ $account['completeness']['percent'] }}% · мероприятий: {{ $account['completeness']['events'] }} · команд: {{ $account['completeness']['teams'] }}</p>
                <p>Роли участия: {{ implode(', ', $account['roles']) ?: '—' }}</p>
                <h4 class="font-medium">Подтверждённые контакты</h4>
                @forelse($account['contacts'] as $contact)
                    <p class="break-words">{{ $contact->type->label() }}: {{ $contact->displayValue() }}</p>
                @empty
                    <p>Нет подтверждённых контактов.</p>
                @endforelse
                <h4 class="font-medium">Способы входа и связанные записи</h4>
                @foreach($account['identities'] as $identity)
                    <p>#{{ $identity->id }} · {{ $identity->username ?? '—' }} · пароль: {{ filled($identity->password) ? 'установлен' : 'нет' }} · Telegram: {{ $identity->telegramAccount ? 'привязан' : 'нет' }} · VK: {{ $identity->vkAccount ? 'привязан' : 'нет' }}</p>
                @endforeach
            </div>
        @endforeach
    </div>
    <div class="space-y-2">
        <h3 class="font-semibold">Основания и история</h3>
        @forelse($record->evidence as $evidence)
            <p>{{ $evidence->type->label() }} · {{ $evidence->is_active ? 'Актуально' : 'Неактивно' }} · {{ $evidence->last_seen_at?->format('d.m.Y H:i') ?? '—' }}</p>
        @empty
            <p>Оснований нет.</p>
        @endforelse
        @if($record->resolved_at)
            <p>Решение: {{ $record->resolved_at->format('d.m.Y H:i') }} · {{ $record->resolvedByUser?->username ?? '—' }}</p>
            @if($record->metadata['resolution_reason'] ?? null)
                <p class="break-words">Причина: {{ $record->metadata['resolution_reason'] }}</p>
            @endif
            @if($record->metadata['canonical_user_id'] ?? null)
                <p>Основной аккаунт: #{{ $record->metadata['canonical_user_id'] }}</p>
            @endif
        @elseif(!$mergeAvailable)
            <p>Объединение сейчас недоступно: проверь актуальные основания, состояние и системные роли обоих аккаунтов.</p>
        @endif
    </div>
</div>
