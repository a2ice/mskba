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
<section class="container participation-management" data-participation-management data-invitation-history-channel="{{ $historyChannel }}"
    data-invitation-workspace-url="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">
    <a class="button ghost participation-management__back" href="{{ ($friendMode ?? false) && $event->status->value === 'draft' ? route('account.invitations') : route('events.show', $event->routeIdentifier()) }}">{{ ($friendMode ?? false) && $event->status->value === 'draft' ? 'Вернуться к приглашениям' : 'Вернуться к мероприятию' }}</a>
    <header class="participation-management__heading">
        <h1>{{ ($friendMode ?? false) ? 'Пригласить друга' : 'Персональные приглашения' }}</h1>
        <p>{{ $event->title }}</p>
        <p class="muted">Приглашение не резервирует место. Наличие мест проверяется при принятии.</p>
    </header>
    @if($errors->any())<div class="panel participation-management__card" role="alert" data-surface-tone="error">{{ $errors->first() }}</div>@endif
    <p class="muted" data-invitation-workspace-status role="status"></p>
    <p class="muted" data-invitation-readonly @if($canCreate) hidden @endif>Создание приглашений сейчас недоступно. История сохранена.</p>
    @if($canCreate)
    <div class="participation-management__grid" data-invitation-workspace-composer>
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
        <section class="panel participation-management__card" id="create-invite-link">
            <h2>Пригласить по ссылке</h2>
            <form class="event-invite-link-fields" method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                @csrf
                <input type="hidden" name="external" value="1">
                @include('components.event-invitation-link-fields')
                <button class="button primary" type="submit">Создать ссылку</button>
            </form>
            @php($freshShared = $sharedLinks->firstWhere('id', session('shared_invitation_issued')))
            @if($link || ($freshShared && $freshShared->isActive()))
                @include('components.event-invitation-link-result', ['resultUrl'=>$link ?: route('event-shared-invitations.show',$freshShared->token_ciphertext), 'resultType'=>$link ? 'individual' : 'shared'])
            @endif
        </section>
    </div>
    @endif
    <div data-invitation-workspace-lists>@include('invitations.partials.event-invitation-workspace-lists')</div>
</section>

@endsection
