<div class="space-y-3">
    <p>Основной аккаунт: #{{ $user->id }}</p>
    @foreach($identities as $identity)
        <p>#{{ $identity->id }} · {{ $identity->username ?? '—' }} · {{ $identity->id === $user->id ? 'Основной' : 'Связанный' }} · Telegram: {{ $identity->telegramAccount ? 'привязан' : 'нет' }} · VK: {{ $identity->vkAccount ? 'привязан' : 'нет' }}</p>
    @endforeach
    <p>Кандидатов на проверке: {{ $pending }}</p>
    <x-filament::link :href="$duplicatesUrl">Все кандидаты и история объединений пользователя</x-filament::link>
</div>
