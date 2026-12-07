<section class="container app-account-section__inner" style="padding-block:24px;max-width:540px" data-contextual-onboarding>
    <article class="panel app-event-panel" style="padding:20px">
        <p>{{ $contextTitle }}</p>
        <p><strong>{{ $actionLabel }}</strong></p>
        @if($contextMessage !== null)
            <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $contextMessage }}</p>
            <p class="muted">{{ $contextNotice }}</p>
        @endif
        @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
        @if(session('error'))<p role="alert">{{ session('error') }}</p>@endif
        @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        @if($step === 'done')
            <h1>{{ $successTitle }}</h1>
            @if($intent->created_account_at && !$intent->welcome_sent_at)
                <p>Письмо с инструкциями пока не доставлено. Установить пароль можно в настройках аккаунта.</p>
            @endif
            <a class="button primary" href="{{ $returnUrl }}">{{ $returnLabel }}</a>
        @elseif($step === 'ready')
            <h1>Всё готово!</h1>
            <p>Продолжаем исходное действие.</p>
            <form method="POST" action="{{ route('contextual.complete', $intent->public_id) }}"
                @if(!request()->boolean('retry') && !session('error') && !$errors->any()) data-contextual-auto-submit @endif>
                @csrf
                <button class="button primary" type="submit">Продолжить</button>
            </form>
        @elseif(in_array($step, ['choice','login','signup'], true))
            <div data-contextual-step="choice" @if($step !== 'choice') hidden @endif>
                <h1>Уже знакомы?</h1>
                <p>Войди в свой аккаунт или представься, если ты впервые на MSKBA.</p>
                <div style="display:grid;gap:12px">
                    <a class="button secondary" href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'login']) }}" data-contextual-go="login">У меня есть аккаунт</a>
                    <a class="button primary" href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'signup']) }}" data-contextual-go="signup">Я здесь впервые</a>
                </div>
            </div>
            <div data-contextual-step="login" @if($step !== 'login') hidden @endif>
                <a href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'choice']) }}" data-contextual-go="choice">← Назад</a>
                <h1>Вход в аккаунт</h1>
                <form method="POST" action="{{ route('auth.login') }}">
                    @csrf
                    <input type="hidden" name="redirect_to" value="{{ route('contextual.show', $intent->public_id) }}">
                    <label class="field-group form-label d-block">Логин или подтверждённый контакт
                        <input class="form-control" name="login" value="{{ old('login') }}" autocomplete="username" required>
                    </label>
                    <label class="field-group form-label d-block">Пароль
                        <input class="form-control" type="password" name="password" autocomplete="current-password" required>
                    </label>
                    <button class="button primary" type="submit">Войти</button>
                </form>
                <p><a href="{{ route('login') }}" data-auth-trigger data-auth-mode="login" data-auth-redirect="{{ route('contextual.show', $intent->public_id) }}">Другие способы входа или восстановление доступа</a></p>
            </div>
            <div data-contextual-step="signup" @if($step !== 'signup') hidden @endif>
                <a href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'choice']) }}" data-contextual-go="choice">← Назад</a>
                <h1>Давай познакомимся!</h1>
                <form method="POST" action="{{ route('contextual.contact.start', $intent->public_id) }}">
                    @csrf
                    <label class="field-group form-label d-block">Как тебя зовут?
                        <input class="form-control" name="first_name" value="{{ old('first_name', $intent->signup['first_name'] ?? '') }}" autocomplete="given-name" maxlength="255" required>
                    </label>
                    <label class="field-group form-label d-block">Электронная почта
                        <input class="form-control" type="email" name="email" value="{{ old('email', $intent->signup['email'] ?? '') }}" autocomplete="email" maxlength="255" required>
                    </label>
                    <label class="check-label"><input type="checkbox" name="privacy_consent" value="1" required @checked(old('privacy_consent', !!$intent->signup))>
                        <span>Согласен на обработку персональных данных (<a href="{{ route('privacy.policy') }}" target="_blank" rel="noopener noreferrer">документы</a>).</span>
                    </label>
                    <label class="check-label"><input type="checkbox" name="private_profile" value="1" required @checked(old('private_profile', !!$intent->signup))>
                        <span>Создать закрытый профиль. Настройки можно изменить позже.</span>
                    </label>
                    <button class="button primary" type="submit">Продолжить</button>
                </form>
            </div>
            <p class="muted">Исходное действие сохранено. До подтверждения контакта оно не будет выполнено.</p>
        @elseif($step === 'review')
            <h1>Продолжить исходное действие</h1>
            <p>Ты вошёл в аккаунт. Осталось подтвердить контакт.</p>
            <a class="button primary" href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'verify']) }}">Продолжить</a>
        @elseif($step === 'verify')
            <a href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => 'review']) }}">← Назад</a>
            <h1>Подтверди контакт</h1>
            <p>Чтобы выполнить действие, нужен подтверждённый контакт. Если он уже подтверждён, повторять проверку не нужно.</p>
            <form method="POST" action="{{ route('contextual.contact.start', $intent->public_id) }}">
                @csrf
                <label class="field-group form-label d-block">Электронная почта
                    <input class="form-control" type="email" name="email" value="{{ old('email', $email ?? $signedIn?->primaryEmail()?->value) }}" maxlength="255" required autocomplete="email">
                </label>
                <button type="submit" class="button primary">Получить код</button>
            </form>
        @elseif($step === 'code')
            <a href="{{ route('contextual.show', ['intent' => $intent->public_id, 'step' => $signedIn ? 'verify' : 'signup']) }}">← Назад</a>
            <h1>Подтверди почту</h1>
            <p>Код отправлен на {{ $email }}.</p>
            <form method="POST" action="{{ route('contextual.contact.verify', $intent->public_id) }}">
                @csrf
                <label class="field-group form-label d-block">Код из письма
                    <input class="form-control" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                </label>
                <button class="button primary" type="submit">Подтвердить</button>
            </form>
            <form method="POST" action="{{ route('contextual.contact.start', $intent->public_id) }}">
                @csrf
                <input type="hidden" name="email" value="{{ $email }}">
                @if(!$signedIn)
                    <input type="hidden" name="first_name" value="{{ $intent->signup['first_name'] }}">
                    <input type="hidden" name="privacy_consent" value="1">
                    <input type="hidden" name="private_profile" value="1">
                @endif
                <button class="button secondary" type="submit">Отправить код повторно</button>
            </form>
        @endif
        @unless($step === 'done')
            <form method="POST" action="{{ route('contextual.cancel', $intent->public_id) }}">
                @csrf
                <button class="button secondary" type="submit">Закрыть — не выполнять действие</button>
            </form>
        @endunless
    </article>
</section>
