@extends('theme::layouts.app')

@section('content')
<section class="container participation-management" data-participation-management>
    <a class="button ghost participation-management__back" href="{{ ($friendMode ?? false) && $event->status->value === 'draft' ? route('account.invitations') : route('events.show', $event->routeIdentifier()) }}"><svg aria-hidden="true"><use href="#chevron-left"/></svg>{{ ($friendMode ?? false) && $event->status->value === 'draft' ? 'Вернуться к приглашениям' : 'Вернуться к мероприятию' }}</a>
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
<style>
.participation-management{display:grid;gap:24px;padding-block:24px 48px;min-width:0}
.participation-management__back{justify-self:start;margin:0;padding-inline:0;color:var(--muted)}
.participation-management__heading{display:grid;gap:8px}
.participation-management__heading h1{font-size:clamp(26px,3vw,36px);line-height:1.15;margin:0;letter-spacing:-.025em}
.participation-management__heading>p:first-of-type{font-weight:600}
.participation-management__grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;align-items:start}
.participation-management__card{padding:24px;display:grid;gap:16px;min-width:0}
.participation-management__card h2{font-size:clamp(18px,2vw,22px);line-height:1.3;margin:0}
.participation-management__form{display:flex;align-items:flex-end;gap:12px;flex-wrap:wrap}
.participation-management__form .field-group{flex:1 1 160px}
.participation-management__form .participation-management__days{flex:0 1 112px}
.participation-management .button{margin:0;width:auto;min-height:44px}
.participation-management__form .button{min-height:48px}
.participation-management__candidate{display:flex;align-items:flex-end;gap:12px;flex-wrap:wrap;padding-top:16px;border-top:1px solid var(--line)}
.participation-management__candidate strong{flex:1 1 100%;overflow-wrap:anywhere}
.participation-management__days{max-width:112px}
.participation-management__issued{display:grid;gap:12px;padding:16px;border:1px solid var(--line);border-radius:var(--radius-control,12px);background:var(--surface-raised)}
.participation-management__record{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;border-top:1px solid var(--line);padding-top:12px}
.participation-management__record>div{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.participation-management__list-heading{flex-wrap:wrap;margin:0}
@media(max-width:767px){.participation-management{gap:16px;padding-block:16px 32px}.participation-management__grid{grid-template-columns:1fr;gap:16px}.participation-management__card{padding:16px}.participation-management__form .button{flex:1 1 auto}.participation-management__form .participation-management__days{flex:1 1 90px}.participation-management__list-heading{gap:12px}}
</style>
@endsection
