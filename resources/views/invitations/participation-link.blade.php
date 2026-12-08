@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation" aria-labelledby="invitation-heading">
    <div class="container app-invitation__container">
        <h1 id="invitation-heading" class="app-invitation__title">Приглашение на мероприятие</h1>
        <div class="panel app-invitation__panel">
            @if(!$pending)
                <p>Приглашение больше не действует. Обратитесь к организатору.</p>
            @else
                <h2>{{ $eventTitle ?: 'Персональное приглашение' }}</h2>
                <p>{{ $event->type->label() }} · {{ $eventStartsAt?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? ($event->draft_date ? $event->draft_date->format('d.m.Y').' · Время уточняется' : 'Дата уточняется') }}@if($event->ends_at) – {{ $event->ends_at->setTimezone(config('app.timezone'))->format('H:i') }}@endif</p>
                <p>{{ $event->venue?->name ?? 'Место уточняется' }}@if($event->court) · {{ $event->court->name }}@endif @if($event->venue?->raw_address) · {{ $event->venue->raw_address }}@endif</p>
                @if($event->organizerActor?->user)<p>Организатор: {{ $event->organizerActor->user->profile?->first_name ?: $event->organizerActor->user->username }}</p>@endif
                @if($event->description)<p style="white-space: pre-line">{{ $event->description }}</p>@endif
                @if($event->max_participants)<p>Лимит участников: {{ $event->max_participants }}</p>@endif
                @foreach($event->games as $game)<p>{{ $game->title ?: 'Игра' }} · {{ $game->formatLabel() }}</p>@endforeach
                @if($costTerms)<p>Стоимость участия: {{ number_format($costTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽</p>@if($costTerms['comment'])<p>{{ $costTerms['comment'] }}</p>@endif @elseif($event->is_paid)<p>Стоимость уточняется</p>@else<p>Участие бесплатное</p>@endif
                @if($event->status->value === 'draft' || !$event->starts_at || !$event->venue_id)<p>Это предварительное приглашение. После уточнения условий потребуется повторное подтверждение участия.</p>@endif
                @if(!$addressed)
                    <p>Для ответа войдите в аккаунт, которому адресовано приглашение. Можно открыть исходную ссылку в браузере и войти в нужный аккаунт.</p>
                @elseif($intent === null)
                    <form method="POST" action="{{ route('event-invitations.begin') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button primary" name="decision" value="accept">Принять</button>
                        <button class="button secondary" name="decision" value="interested">Подумаю</button>
                        <button class="button secondary" name="decision" value="decline">Отказаться</button>
                    </form>
                @else
                    <p>Ваш выбор: {{ ['accept' => 'Принять', 'interested' => 'Подумаю', 'decline' => 'Отказаться'][$intent] }}.</p>
                    <form method="POST" action="{{ route('event-invitations.begin') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button secondary" name="decision" value="accept">Принять</button>
                        <button class="button secondary" name="decision" value="interested">Подумаю</button>
                        <button class="button secondary" name="decision" value="decline">Отказаться</button>
                    </form>
                    @if(!$currentUser)
                        <p>Войдите или представьтесь, чтобы подтвердить свой выбор.</p>
                        <a class="button primary" href="{{ route('login', ['redirect_to' => route('event-invitations.continue')]) }}">Войти</a>
                        @if($telegramChoiceAvailable ?? false)
                            <form method="POST" action="{{ route('event-invitations.telegram') }}">
                                @csrf
                                <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                                <label class="check-label"><input type="checkbox" name="privacy_consent" value="1" required><span>Согласен с <a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</span></label>
                                <button class="button primary">Продолжить через Telegram</button>
                            </form>
                        @elseif($invitation->recipient_user_id === null)
                        <h2>Давайте познакомимся</h2>
                        <form method="POST" action="{{ route('event-invitations.register') }}" class="app-invitation-form">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            <label>Как вас зовут?<input name="first_name" value="{{ old('first_name') }}" maxlength="255" autocomplete="given-name" required></label>
                            <label>Логин<input name="username" value="{{ old('username', $suggestedUsername) }}" minlength="3" maxlength="32" autocomplete="username" required></label>
                            <label>Пароль<input name="password" type="password" autocomplete="new-password" required minlength="6"></label>
                            <label>Повтор пароля<input name="password_confirmation" type="password" autocomplete="new-password" required></label>
                            <label><input type="checkbox" name="privacy_consent" value="1" required @checked(old('privacy_consent'))> Согласен с <a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</label>
                            <button class="button primary">Создать аккаунт и продолжить</button>
                        </form>
                        @else<p>Войдите в аккаунт, для которого создано приглашение.</p>@endif
                    @elseif(!$ready)
                        <p>Завершите настройку аккаунта и подтвердите контакт. Приглашение пока не использовано.</p>
                        <form method="POST" action="{{ route('event-invitations.confirmation') }}">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            <button class="button primary">Продолжить</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('event-invitations.respond') }}">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            @if($intent === 'accept' && $costTerms)
                                <input type="hidden" name="cost_terms_version" value="{{ $costTerms['version'] }}">
                                <label><input type="checkbox" name="cost_acknowledged" value="1" required> Согласен со стоимостью {{ number_format($costTerms['amount_minor'] / 100, 2, ',', ' ') }} ₽. Это не оплата.</label>
                                @if($costTerms['comment'])<p>{{ $costTerms['comment'] }}</p>@endif
                            @endif
                            @if($intent === 'accept' && $trustRecording)
                                <label><input type="checkbox" name="trust_acknowledged" value="1" required> Согласен на взаимную доверенную связь после подтверждения участия, если она разрешена.</label>
                            @endif
                            <label><input type="checkbox" name="confirm_decision" value="1" required> Подтверждаю свой выбор.</label>
                            <button class="button primary">Подтвердить</button>
                        </form>
                    @endif
                @endif
            @endif
            @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        </div>
    </div>
</section>
@endsection
