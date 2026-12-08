@php
    $managementTitle = ($friendMode ?? false) ? 'Пригласить друга' : 'Персональные приглашения';
    $privateDraft = ($friendMode ?? false) && $event->status->value === 'draft';
    $managementBreadcrumbs = $privateDraft
        ? [['label' => 'Аккаунт', 'url' => route('account')], ['label' => 'Мои приглашения', 'url' => route('account.invitations')]]
        : [['label' => 'Мероприятия', 'url' => route('events.index')], ['label' => $event->title, 'url' => route('events.show', $event->routeIdentifier())]];
    $managementBreadcrumbs[] = ['label' => $managementTitle, 'url' => null];
@endphp
@extends('theme::layouts.app', ['title' => $managementTitle, 'breadcrumbs' => $managementBreadcrumbs])

@section('content')
<section class="container participation-management" data-participation-management>
    <a class="button ghost participation-management__back" href="{{ ($friendMode ?? false) && $event->status->value === 'draft' ? route('account.invitations') : route('events.show', $event->routeIdentifier()) }}">{{ ($friendMode ?? false) && $event->status->value === 'draft' ? 'Вернуться к приглашениям' : 'Вернуться к мероприятию' }}</a>
    <header class="participation-management__heading">
        <h1>{{ ($friendMode ?? false) ? 'Пригласить друга' : 'Персональные приглашения' }}</h1>
        <p>{{ $event->title }}</p>
        <p class="muted">Приглашение не резервирует место. Наличие мест проверяется при принятии.</p>
    </header>
    @if($errors->any())<div class="panel participation-management__card" role="alert" data-surface-tone="error">{{ $errors->first() }}</div>@endif
    <div class="participation-management__grid">
        <section class="panel participation-management__card">
            <h2>Пригласить пользователя</h2>
            <p class="muted">Найдите участника MSKBA по имени или логину.</p>
            <form class="participation-management__form" method="GET" action="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">
                <label class="field-group"><span>Найти пользователя</span><input type="search" name="query" placeholder="Имя или логин" value="{{ $query }}" minlength="2" maxlength="100" required></label>
                <button class="button secondary" type="submit">Найти</button>
            </form>
            @if(mb_strlen($query) >= 2)
                @forelse($candidates as $candidate)
                    <form class="participation-management__candidate" method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ $candidate->id }}">
                        <strong>{{ $candidate->nickname ?: $candidate->username ?: 'Пользователь №'.$candidate->id }}</strong>
                        <label class="field-group participation-management__days"><span>Срок, дней</span><input type="number" name="days" value="7" min="1" max="30" required></label>
                        <button class="button primary" type="submit">Отправить приглашение</button>
                    </form>
                @empty
                    <p class="muted" role="status">Подходящие пользователи не найдены.</p>
                @endforelse
            @endif
        </section>
        <section class="panel participation-management__card">
            <h2>Пригласить по ссылке</h2>
            <p class="muted">Для человека без аккаунта или без известного логина. Ссылка индивидуальная, после подтверждённого ответа она закрепляется за одним аккаунтом.</p>
            <form class="participation-management__form" method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                @csrf
                <input type="hidden" name="external" value="1">
                <label class="field-group participation-management__days"><span>Срок, дней</span><input type="number" name="days" value="7" min="1" max="30" required></label>
                <button class="button primary" type="submit">Создать индивидуальную ссылку</button>
            </form>
            @if($link)
                <div class="participation-management__issued" role="status">
                    <strong>Индивидуальная ссылка создана</strong>
                    <p class="muted">Скопируйте ссылку сейчас. Повторно она не показывается.</p>
                    <label class="field-group"><span>Ссылка на приглашение</span><input readonly value="{{ $link }}" onclick="this.select()"></label>
                    @if($telegramLink)<label class="field-group"><span>Ссылка для Telegram Mini App</span><input readonly value="{{ $telegramLink }}" onclick="this.select()"></label>@endif
                </div>
            @endif
        </section>
    </div>
    <section class="panel participation-management__card">
        <div class="section-heading participation-management__list-heading">
            <h2>Мои отправленные приглашения</h2>
            <a class="button secondary" href="{{ route('account.invitations', ['direction' => 'outgoing']) }}">Все исходящие приглашения</a>
        </div>
        @forelse($records as $record)
            <article class="participation-management__record">
                <div><strong>Приглашение №{{ $record->id }}</strong> <span class="badge">{{ $record->invitationStatusLabel() }}</span></div>
                <a class="button secondary" href="{{ route('account.invitations.show', $record->public_id) }}">Подробнее</a>
            </article>
        @empty
            <p class="muted">Приглашений пока нет.</p>
        @endforelse
        {{ $records->links() }}
    </section>
</section>

@endsection
