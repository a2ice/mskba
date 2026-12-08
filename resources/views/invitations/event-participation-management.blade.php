@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container">
        <p><a href="{{ ($friendMode ?? false) && $event->status->value === 'draft' ? route('account.invitations') : route('events.show', $event->routeIdentifier()) }}">{{ ($friendMode ?? false) && $event->status->value === 'draft' ? 'Вернуться к приглашениям' : 'Вернуться к мероприятию' }}</a></p>
        <h1>{{ ($friendMode ?? false) ? 'Пригласить друга' : 'Персональные приглашения' }}</h1>
        <div class="panel app-invitation__panel">
            <h2>{{ $event->title }}</h2>
            <p>Приглашение не резервирует место. Участник самостоятельно принимает решение, а наличие мест проверяется при принятии.</p>
            @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
            <form method="GET" action="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">
                <label class="field-group">Найти пользователя<input type="search" name="query" value="{{ $query }}" minlength="2" maxlength="100" required></label>
                <button class="button secondary" type="submit">Найти</button>
            </form>
            @if(mb_strlen($query) >= 2)
                @forelse($candidates as $candidate)
                    <form method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                        <span>{{ $candidate->nickname ?: $candidate->username ?: 'Пользователь №'.$candidate->id }}</span>
                        <label>Срок, дней<input type="number" name="days" value="7" min="1" max="30" required></label>
                        <button class="button primary" type="submit">Отправить приглашение</button>
                    </form>
                @empty
                    <p>Подходящие пользователи не найдены.</p>
                @endforelse
            @endif
            <h2>Пригласить по ссылке</h2>
            <p>Для человека без аккаунта или без известного логина. Ссылка индивидуальная, после подтверждённого ответа она закрепляется за одним аккаунтом.</p>
            <form method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                @csrf
                <input type="hidden" name="external" value="1">
                <label>Срок, дней<input type="number" name="days" value="7" min="1" max="30" required></label>
                <button class="button primary">Создать индивидуальную ссылку</button>
            </form>
            @if($link)
                <label>Скопируйте ссылку сейчас. Повторно она не показывается.<input readonly value="{{ $link }}" onclick="this.select()"></label>
                @if($telegramLink)<label>Ссылка для Telegram Mini App<input readonly value="{{ $telegramLink }}" onclick="this.select()"></label>@endif
            @endif
            <h2>Мои отправленные приглашения</h2>
            @forelse($records as $record)
                <p>№{{ $record->id }} · {{ $record->invitationStatusLabel() }} · <a href="{{ route('account.invitations.show', $record->public_id) }}">Подробнее</a></p>
            @empty
                <p>Приглашений пока нет.</p>
            @endforelse
            {{ $records->links() }}
            <p><a href="{{ route('account.invitations', ['direction' => 'outgoing']) }}">Все исходящие приглашения</a></p>
        </div>
    </div>
</section>
@endsection
