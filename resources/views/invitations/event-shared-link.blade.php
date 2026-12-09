@extends('theme::layouts.app', ['title' => 'Приглашение на мероприятие'])
@section('content')
<section class="container participation-management">
    <div class="panel participation-management__card" data-shared-invitation-state="{{ $state }}">
        <h1>Приглашение на мероприятие</h1>
        @if($event)
            <h2>{{ $event->title }}</h2>
            @if($event->hasEnded())
                <p>Мероприятие уже состоялось. Можно подтвердить фактическое участие до закрытия мероприятия.</p>
            @elseif($event->starts_at?->isPast())
                <p>Мероприятие проходит.</p>
            @elseif($event->starts_at)
                <p>{{ $event->starts_at->setTimezone(config('app.timezone'))->format('d.m H:i') }}</p>
            @else
                <p>Мероприятие готовится.</p>
            @endif
            @if($event->venue)<p>{{ $event->venue->name }} @if($event->court) · {{ $event->court->name }} @endif</p>@endif
            @if($state === 'guest')
                <p>Откройте персональное приглашение. Войти или зарегистрироваться можно на следующем шаге.</p>
            @elseif($state === 'event' || $state === 'draft_participant')
                <p>Вы уже участвуете в мероприятии или управляете им.</p>
            @elseif($state === 'reconfirm')
                <p>Условия мероприятия изменились. Подтвердите участие повторно в вашем приглашении.</p>
            @elseif($state === 'existing' || $state === 'resume')
                <p>У вас уже есть приглашение. Продолжите с того места, где остановились.</p>
            @elseif($state === 'receipt')
                <p>У вас уже есть запись о приглашении. Откройте её, чтобы посмотреть результат.</p>
            @elseif($state === 'child_unavailable')
                <p>Ваше персональное приглашение больше не действует. Обратитесь к организатору за новой ссылкой.</p>
            @else
                <p>Откройте персональное приглашение, чтобы подтвердить участие или отказаться.</p>
            @endif
            @if($full && in_array($state,['guest','new','existing','resume','reconfirm'],true))
                <p class="muted">Свободных мест сейчас нет. Наличие места проверяется при подтверждении участия.</p>
            @endif
            @unless(in_array($state,['child_unavailable','draft_participant'],true))
                <form method="POST" action="{{ route('event-shared-invitations.begin') }}">
                    @csrf
                    <input type="hidden" name="source_id" value="{{ $sourceId }}">
                    <button class="button primary" type="submit">{{ match($state) {
                        'event' => 'Перейти к мероприятию',
                        'reconfirm' => 'Повторно подтвердить участие',
                        'existing', 'resume' => 'Продолжить приглашение',
                        'receipt' => 'Посмотреть приглашение',
                        default => 'Открыть приглашение',
                    } }}</button>
                </form>
            @endunless
        @else
            <p>Приглашение больше не действует.</p>
        @endif
    </div>
</section>
@endsection
