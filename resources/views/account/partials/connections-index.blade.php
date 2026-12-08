<div class="account-contracts-workspace">
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    <nav class="account-contracts-workspace__tabs" aria-label="Мои связи">
        <a href="{{ route('account.my-events') }}">Мои мероприятия</a>
        <a href="{{ route('account.teams') }}">Мои команды</a>
        <a href="{{ route('account.venues') }}">Мои площадки</a>
        @if(config('features.sports_sections.enabled'))
            <a href="{{ route('account.sports-sections.index') }}">Мои секции</a>
        @endif
        <a href="{{ route('account.connections') }}" class="is-current" aria-current="page">Мои друзья</a>
    </nav>
    <h2>Мои друзья</h2>
    <p>Ваш список доверенных пользователей. Удаление исключает пользователя из вашего списка и не изменяет членство в командах, секциях или мероприятиях.</p>
    @if($friendsEnabled)
        <p><a class="account-contracts-workspace__primary" href="{{ route('account.invitations', ['type' => 'personal_connection']) }}">Пригласить в друзья</a></p>
    @endif
    <p class="account-contracts-workspace__count" role="status">Доверенных пользователей: {{ $peers->total() }}</p>
    <div class="account-contracts-workspace__cards">
        @forelse($peers as $peer)
            <article class="account-contracts-workspace__card">
                <div class="account-contracts-workspace__card-head">
                    <h3>{{ $peer['label'] }}</h3>
                    @if($peer['mutual'])<span class="account-contracts-workspace__status is-active">Взаимная связь</span>@endif
                </div>
                @if($peer['removable'])
                    <form method="POST" action="{{ route('account.connections.remove', $peer['id']) }}">
                        @csrf
                        @method('DELETE')
                        <button class="account-contracts-workspace__secondary" type="submit">Удалить из моего списка</button>
                    </form>
                @endif
            </article>
        @empty
            <p>Доверенных пользователей пока нет.</p>
        @endforelse
    </div>
    {{ $peers->links() }}
</div>
