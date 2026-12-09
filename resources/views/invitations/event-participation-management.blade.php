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
    <section class="panel participation-management__card" id="invitation-links">
        <div class="section-heading participation-management__list-heading">
            <h2>Ссылки на приглашение</h2>
            <a class="button secondary" href="#create-invite-link">Создать</a>
        </div>
        @foreach($sharedLinks as $source)
            @php($active = $source->isActive())
            <article class="event-invite-link-record" data-invite-link-record>
                <div class="event-invite-link-record__info">
                    <strong>Общая ссылка №{{ $source->id }}</strong> <span class="badge">{{ $active ? 'Активна' : ($source->revoked_at ? 'Отозвана' : 'Истекла') }}</span>
                    <p class="muted">Создана {{ $source->created_at->format('d.m H:i') }} · {{ $source->expires_at ? 'до '.$source->expires_at->format('d.m H:i') : 'до закрытия мероприятия' }}</p>
                    <p>{{ $source->invitations_count }} приглашений · {{ $source->joined_count }} вступили</p>
                </div>
                @if($active)
                    @include('components.event-invitation-link-record-actions',['recordUrl'=>route('event-shared-invitations.show',$source->token_ciphertext),'recordKind'=>'shared','recordId'=>$source->id])
                @endif
            </article>
        @endforeach
        @foreach($individualLinks as $source)
            @php($active = $source->canManageLink() && !$source->isExpired())
            <article class="event-invite-link-record" data-invite-link-record>
                <div class="event-invite-link-record__info">
                    <strong>Индивидуальная ссылка №{{ $source->id }}</strong> <span class="badge">{{ $source->invitationStatusLabel() }}</span>
                    <p class="muted">Создана {{ $source->created_at->format('d.m H:i') }} · {{ $source->expiryLabel() }}</p>
                </div>
                @if($active)
                    @include('components.event-invitation-link-record-actions',['recordUrl'=>$source->token_ciphertext ? route('event-invitations.show',$source->token_ciphertext) : null,'recordKind'=>'individual','recordId'=>$source->id])
                @endif
            </article>
        @endforeach
        @if($sharedLinks->isEmpty() && $individualLinks->isEmpty())<p class="muted">Ссылок пока нет.</p>@endif
        {{ $sharedLinks->links() }} {{ $individualLinks->links() }}
    </section>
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
