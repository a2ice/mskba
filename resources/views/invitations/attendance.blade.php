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
                <p><a href="{{ route('register', ['redirect_to' => route('attendance-invitations.continue')]) }}">Создать аккаунт</a></p>
            @elseif(!$ready)
                <p>Завершите необходимые настройки аккаунта. Приглашение сохранено, ссылка ещё не использована.</p>
                <form method="POST" action="{{ route('attendance-invitations.confirmation') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <button class="button primary" type="submit">Продолжить</button>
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
@endsection
