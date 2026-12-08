@extends('theme::layouts.app')

@section('content')
<section class="section app-invitation" aria-labelledby="invitation-heading">
    <div class="container app-invitation__container">
        <h1 id="invitation-heading" class="app-invitation__title">Подтверждение фактического участия</h1>
        <div class="panel app-invitation__panel">
            @if($eventTitle)
                <p><strong>{{ $eventTitle }}</strong></p>
            @endif
            @if($receipt)
                <h2>Участие подтверждено</h2>
                <p>Ваше участие записано в историю мероприятия. Ссылка уже использована.</p>
                <a class="button primary" href="{{ route('account') }}">Личный кабинет</a>
            @elseif(!$pending)
                <p>{{ $invitation->status === 'completed' ? 'Приглашение уже использовано.' : 'Приглашение больше не действует. Обратитесь к организатору.' }}</p>
            @elseif($currentUser && !$addressed)
                <p>Это приглашение предназначено для другого аккаунта.</p>
            @elseif($intent !== 'accept')
                <p>Организатор приглашает подтвердить участие в уже состоявшейся или проходящей игре или тренировке. Это не новая запись и не запрос на оплату.</p>
                <form method="POST" action="{{ route('attendance-invitations.begin') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <button class="button primary" type="submit">Я участвовал</button>
                </form>
            @elseif(!$currentUser)
                <p>Ваш выбор сохранён. Войдите в существующий аккаунт или зарегистрируйтесь, чтобы подтвердить участие.</p>
                <p><a class="button primary" href="{{ route('login', ['redirect_to' => route('attendance-invitations.continue')]) }}">Войти</a></p>
                @if($invitation->recipient_user_id === null)
                    <h2>Давайте познакомимся</h2>
                    <form method="POST" action="{{ route('attendance-invitations.register') }}" class="app-invitation-form">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <div><label for="attendance-first-name">Как вас зовут?</label><input id="attendance-first-name" name="first_name" value="{{ old('first_name') }}" maxlength="255" autocomplete="given-name" required></div>
                        <div><label for="attendance-username">Логин</label><input id="attendance-username" name="username" value="{{ old('username', $suggestedUsername) }}" minlength="3" maxlength="32" autocomplete="username" required></div>
                        <div><label for="attendance-password">Пароль (от 6 символов, заглавная и строчная буквы, цифра и спецсимвол)</label><input id="attendance-password" name="password" type="password" autocomplete="new-password" required minlength="6"></div>
                        <div><label for="attendance-password-repeat">Повтор пароля</label><input id="attendance-password-repeat" name="password_confirmation" type="password" autocomplete="new-password" required></div>
                        <p><label><input type="checkbox" name="privacy_consent" value="1" required @checked(old('privacy_consent'))> Согласен с <a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</label></p>
                        <p><label><input type="checkbox" name="accept_invitation" value="1" required> Подтверждаю фактическое участие после завершения настройки и подтверждения аккаунта.</label></p>
                        @if($trustRecording)
                            <p><label><input type="checkbox" name="trust_acknowledged" value="1" required> При подтверждении участия мы с организатором добавляемся в доверенные списки друг друга, если связь не заблокирована и не была удалена.</label></p>
                        @endif
                        <button class="button primary" type="submit">Создать аккаунт и продолжить</button>
                    </form>
                @else
                    <p>Приглашение адресное. Войдите в аккаунт, для которого оно создано.</p>
                @endif
            @elseif(!$ready)
                <p>Завершите необходимые настройки аккаунта. Приглашение сохранено, ссылка ещё не использована.</p>
                <form method="POST" action="{{ route('attendance-invitations.confirmation') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <button class="button primary" type="submit">Продолжить</button>
                </form>
            @elseif($autoResume)
                <p>Аккаунт подтверждён. Завершаем добавление в историю мероприятия.</p>
                <form method="POST" action="{{ route('attendance-invitations.accept') }}" data-attendance-auto-resume>
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <input type="hidden" name="accept_invitation" value="1">
                    <input type="hidden" name="automatic" value="1">
                    @if($trustRecording)<input type="hidden" name="trust_acknowledged" value="1">@endif
                    <button class="button primary" type="submit">Завершить подтверждение</button>
                </form>
            @else
                <p>Подтвердите, что именно вы участвовали в мероприятии. Это действие не подтверждает чужие контакты и не создаёт платежей.</p>
                @if($trustRecording)
                    <p>После подтверждения вы и организатор мероприятия добавляетесь в доверенные списки друг друга, если между вами нет блокировки или ранее удалённой связи. Ранее удалённые связи не восстанавливаются автоматически.</p>
                @endif
                <form method="POST" action="{{ route('attendance-invitations.accept') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <label><input type="checkbox" name="accept_invitation" value="1" required> Я подтверждаю своё фактическое участие.</label>
                    @if($trustRecording)
                        <p><label><input type="checkbox" name="trust_acknowledged" value="1" required> Я ознакомился с правилом взаимной доверенной связи при принятии приглашения.</label></p>
                    @endif
                    <p><button class="button primary" type="submit">Подтвердить участие</button></p>
                </form>
            @endif
            @if($errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif
        </div>
    </div>
</section>
@if($autoResume)
<script>
    document.querySelector('form[data-attendance-auto-resume]')?.requestSubmit();
</script>
@endif
@endsection
