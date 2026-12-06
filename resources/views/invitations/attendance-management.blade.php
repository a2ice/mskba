@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation">
    <div class="container app-invitation__container">
        <p><a href="{{ route('events.show', $event->routeIdentifier()) }}">Вернуться к мероприятию</a></p>
        <h1>Фактические участники</h1>
        <div class="panel app-invitation__panel">
            <h2>{{ $event->title }}</h2>
            <p>План: {{ $event->max_participants ?? 'Без ограничения' }} · Подтверждено игроков: {{ $confirmedCount }}</p>
            @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
            @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
            @if($link)
                <section aria-label="Новое индивидуальное приглашение">
                    <h2>Индивидуальная ссылка готова</h2>
                    <p>Передайте её только одному участнику. Ссылка погашается после успешного подтверждения.</p>
                    @if($qr)<img src="{{ $qr }}" alt="QR-код индивидуального приглашения" width="240" height="240">
                    @else<p>QR-код недоступен. Используйте ссылку ниже.</p>@endif
                    <label class="field-group">Ссылка<input type="text" readonly value="{{ $link }}" autocomplete="off"></label>
                    <p>Скопируйте ссылку сейчас. Повторная выдача аннулирует предыдущую.</p>
                </section>
            @endif
            @if($canIssue)
                <h2>Добавить участника</h2>
                <form method="POST" action="{{ route('events.attendance-invitations.store', $event->routeIdentifier()) }}">
                    @csrf
                    <label class="field-group">Срок действия, дней<input type="number" name="days" value="7" min="1" max="30" required></label>
                    <button class="button primary" type="submit">Создать индивидуальное приглашение</button>
                </form>
                <form method="GET" action="{{ route('events.attendance-invitations.index', $event->routeIdentifier()) }}">
                    <label class="field-group">Найти существующего пользователя<input type="search" name="query" value="{{ $query }}" minlength="2" maxlength="100" required></label>
                    <button class="button secondary" type="submit">Найти</button>
                </form>
                @if(mb_strlen($query) >= 2)
                    @forelse($candidates as $candidate)
                        <form method="POST" action="{{ route('events.attendance-invitations.store', $event->routeIdentifier()) }}">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                            <input type="hidden" name="days" value="7">
                            <span>{{ $candidate->nickname ?: $candidate->username ?: 'Пользователь #'.$candidate->id }}</span>
                            <button class="button secondary" type="submit">Пригласить</button>
                        </form>
                    @empty
                        <p>Подходящие пользователи не найдены.</p>
                    @endforelse
                @endif
            @endif
            <p>Для добавления фактического участника создавать игры не нужно.</p>
            @if($correctionGames->isNotEmpty())
                <h2>Дополнительно: состав и статистика игр</h2>
                <p>Если участник действительно играл в конкретной завершённой игре, оформите отдельную корректировку.</p>
                @foreach($correctionGames as $game)
                    <p><a class="button secondary" href="{{ route('events.games.historical-corrections.index', [$event->routeIdentifier(), $game->id]) }}">{{ $game->title ?: 'Игра №'.$game->id }} — корректировка</a></p>
                @endforeach
            @endif
            <h2>Выданные приглашения</h2>
            @forelse($invitations as $invitation)
                <div class="panel">
                    <p><strong>Приглашение №{{ $invitation->id }}</strong> · {{ $invitation->invitationStatusLabel() }}</p>
                    <p>{{ $invitation->recipient_user_id ? 'Адресное' : 'Индивидуальная ссылка' }} · До {{ $invitation->expires_at->timezone('Europe/Moscow')->format('d.m.Y H:i') }} (МСК)</p>
                    @if($canIssue && $invitation->canManageLink() && !$invitation->isExpired() && $issuer->isSameIdentity((int) $invitation->created_by_user_id))
                        <form method="POST" action="{{ route('events.attendance-invitations.rotate', [$event->routeIdentifier(), $invitation->id]) }}">
                            @csrf
                            <button class="button secondary" type="submit">Выдать новую ссылку (старая станет недействительной)</button>
                        </form>
                    @endif
                    @if($invitation->canRevokeLink())
                        <form method="POST" action="{{ route('events.attendance-invitations.revoke', [$event->routeIdentifier(), $invitation->id]) }}">
                            @csrf
                            <button class="button secondary" type="submit">Отозвать</button>
                        </form>
                    @endif
                </div>
            @empty
                <p>Приглашений пока нет.</p>
            @endforelse
            {{ $invitations->links() }}
        </div>
    </div>
</section>
@endsection
