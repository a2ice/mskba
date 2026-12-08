@extends('theme::layouts.app', ['title' => 'Фактические участники', 'breadcrumbs' => [
    ['label' => 'Мероприятия', 'url' => route('events.index')],
    ['label' => $event->title, 'url' => route('events.show', $event->routeIdentifier())],
    ['label' => 'Фактические участники', 'url' => null],
]])

@section('content')
<section class="container participation-management" data-attendance-management>
    <a class="button ghost participation-management__back" href="{{ route('events.show', $event->routeIdentifier()) }}">Вернуться к мероприятию</a>
    <header class="participation-management__heading">
        <h1>Фактические участники</h1>
        <p>{{ $event->title }}</p>
        <p class="muted">План: {{ $event->max_participants ?? 'Без ограничения' }} · Подтверждено игроков: {{ $confirmedCount }}</p>
        <p class="muted">Для добавления фактического участника создавать игры не нужно.</p>
    </header>
    @if(session('status'))<div class="panel participation-management__card" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="panel participation-management__card" role="alert">{{ $errors->first() }}</div>@endif
    @if($canIssue)
        <div class="participation-management__grid">
            <section class="panel participation-management__card">
                <h2>Добавить участника</h2>
                <p class="muted">Найдите существующего пользователя MSKBA.</p>
                <form class="participation-management__form" method="GET" action="{{ route('events.attendance-invitations.index', $event->routeIdentifier()) }}">
                    <label class="field-group"><span>Найти существующего пользователя</span><input type="search" name="query" placeholder="Имя или логин" value="{{ $query }}" minlength="2" maxlength="100" required></label>
                    <button class="button secondary" type="submit">Найти</button>
                </form>
                @if(mb_strlen($query) >= 2)
                    @forelse($candidates as $candidate)
                        <form class="participation-management__candidate" method="POST" action="{{ route('events.attendance-invitations.store', $event->routeIdentifier()) }}">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                            <input type="hidden" name="days" value="7">
                            <strong>{{ $candidate->nickname ?: $candidate->username ?: 'Пользователь #'.$candidate->id }}</strong>
                            <button class="button primary" type="submit">Пригласить</button>
                        </form>
                    @empty
                        <p class="muted">Подходящие пользователи не найдены.</p>
                    @endforelse
                @endif
            </section>
            <section class="panel participation-management__card">
                <h2>Пригласить по ссылке</h2>
                <p class="muted">Передайте индивидуальную ссылку только одному участнику.</p>
                <form class="participation-management__form" method="POST" action="{{ route('events.attendance-invitations.store', $event->routeIdentifier()) }}">
                    @csrf
                    <label class="field-group participation-management__days"><span>Срок, дней</span><input type="number" name="days" value="7" min="1" max="30" required></label>
                    <button class="button primary" type="submit">Создать индивидуальное приглашение</button>
                </form>
                @if($link)
                    <section class="participation-management__issued" aria-label="Новое индивидуальное приглашение">
                        <strong>Индивидуальная ссылка готова</strong>
                        <p class="muted">Ссылка погашается после успешного подтверждения.</p>
                        @if($qr)<img src="{{ $qr }}" alt="QR-код индивидуального приглашения" width="240" height="240">
                        @else<p>QR-код недоступен. Используйте ссылку ниже.</p>@endif
                        <label class="field-group"><span>Ссылка</span><input type="text" readonly value="{{ $link }}" autocomplete="off" onclick="this.select()"></label>
                        <p class="muted">Скопируйте ссылку сейчас. Повторная выдача аннулирует предыдущую.</p>
                    </section>
                @endif
            </section>
        </div>
    @endif
    @if($correctionGames->isNotEmpty())
        <section class="panel participation-management__card">
            <h2>Дополнительно: состав и статистика игр</h2>
            <p class="muted">Если участник действительно играл в конкретной завершённой игре, оформите отдельную корректировку.</p>
            <div class="participation-management__record-actions">
                @foreach($correctionGames as $game)
                    <a class="button secondary" href="{{ route('events.games.historical-corrections.index', [$event->routeIdentifier(), $game->id]) }}">{{ $game->title ?: 'Игра №'.$game->id }} — корректировка</a>
                @endforeach
            </div>
        </section>
    @endif
    <section class="panel participation-management__card">
        <h2>Выданные приглашения</h2>
        @forelse($invitations as $invitation)
            <article class="participation-management__record">
                <section>
                    <strong>Приглашение №{{ $invitation->id }}</strong> <span class="badge">{{ $invitation->invitationStatusLabel() }}</span>
                    <p class="muted">{{ $invitation->recipient_user_id ? 'Адресное' : 'Индивидуальная ссылка' }} · До {{ $invitation->expires_at->timezone('Europe/Moscow')->format('d.m.Y H:i') }} (МСК)</p>
                </section>
                <div class="participation-management__record-actions">
                    @if($canIssue && $invitation->canManageLink() && !$invitation->isExpired() && $issuer->isSameIdentity((int) $invitation->created_by_user_id))
                        <form method="POST" action="{{ route('events.attendance-invitations.rotate', [$event->routeIdentifier(), $invitation->id]) }}">
                            @csrf
                            <button class="button secondary" type="submit" title="Старая ссылка станет недействительной">Выдать новую ссылку</button>
                        </form>
                    @endif
                    @if($invitation->canRevokeLink())
                        <form method="POST" action="{{ route('events.attendance-invitations.revoke', [$event->routeIdentifier(), $invitation->id]) }}">
                            @csrf
                            <button class="button secondary" type="submit">Отозвать</button>
                        </form>
                    @endif
                </div>
            </article>
        @empty
            <p class="muted">Приглашений пока нет.</p>
        @endforelse
        {{ $invitations->links() }}
    </section>
</section>
@endsection
