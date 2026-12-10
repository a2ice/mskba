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
            <form class="participation-management__user-form app-event-invitation-picker" method="POST" action="{{ route('events.participation-invitations.store', $event->routeIdentifier()) }}">
                @csrf
                <div class="field-group" data-entity-predictive-search data-minimum-length="2" data-required="1"
                    data-search-url="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}"
                    data-search-param="query" data-results-key="candidates">
                    <label for="participation-invite-user-search">Найти пользователя</label>
                    <div class="predictive-search__input-wrap">
                        <input id="participation-invite-user-search" class="form-control predictive-search__input" type="text" inputmode="search" placeholder="Имя, никнейм или логин" autocomplete="off" maxlength="100" data-entity-predictive-input role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="participation-invite-user-results">
                        <button class="predictive-search__control" type="button" data-entity-predictive-clear hidden aria-label="Очистить"></button>
                        <div class="predictive-search__list d-none mskba-scroll" role="listbox" id="participation-invite-user-results" data-entity-predictive-results></div>
                    </div>
                    <input type="hidden" name="user_id" data-entity-predictive-value>
                    <p class="predictive-search__message muted participation-management__search-message" data-entity-predictive-message role="status"></p>
                </div>
                <div class="participation-management__invite-actions">
                    <label class="field-group participation-management__days"><span>Срок, дней</span><input type="number" name="days" value="{{ old('days', 7) }}" min="1" max="30" required></label>
                    <button class="button primary" type="submit" data-entity-predictive-submit disabled>Отправить приглашение</button>
                </div>
            </form>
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
