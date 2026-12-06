{{-- Shared onboarding presentation; preview adapters never call application routes. --}}
@php
    $previewMode = $previewMode ?? false;
    $portalContacts = $portalContacts ?? [];
    $oldValue = $oldValue ?? fn ($key) => old($key);
    $link = $link ?? fn ($name, $parameters = []) => route($name, $parameters);
    $result = isset($outcome) ? $outcome->value : $invitation->status;
@endphp
<section class="section app-invitation" aria-labelledby="invitation-heading">
    <div class="container app-invitation__container">
        <h1 id="invitation-heading" class="app-invitation__title">{{ $invitation->canManageLink() && !$invitation->isExpired() ? ($started ? 'Принятие приглашения' : 'Вы получили приглашение') : $invitation->title }}</h1>
        <div class="panel app-invitation__panel">
            <div class="app-invitation__details">
            <p><strong>{{ $invitation->title }}</strong></p>
            <p><strong>Объект:</strong> {{ $invitation->targetName() }}</p>
            <p><strong>Роль:</strong> {{ match($invitation->role) { 'owner' => 'Владелец площадки', 'manager' => 'Менеджер площадки', 'booking_operator' => 'Оператор бронирований', default => 'Сотрудник площадки' } }}</p>
            @if($invitation->description)
                <p>{{ $invitation->description }}</p>
            @endif
            <p><strong>Статус:</strong> {{ $invitation->statusLabel() }} · {{ $invitation->progressLabel() }}</p>
            <p>Срок ссылки: {{ $invitation->expires_at->timezone('Europe/Moscow')->format('d.m.Y H:i') }} (МСК)</p>
            </div>

            @foreach(['status', 'warning', 'error'] as $message)
                @if(!$previewMode && session($message))
                    <p class="notice" role="{{ $message === 'error' ? 'alert' : 'status' }}">{{ session($message) }}</p>
                @endif
            @endforeach
            @if($errors->any())
                <div class="notice" role="alert">{{ $errors->first() }}</div>
            @endif

            @if($result === 'revoked')
                <p>Приглашение отозвано администратором. Обратитесь за новым приглашением.</p>
            @elseif($result === 'declined')
                <h2>Приглашение отклонено</h2>
                @if(!$previewMode && ($canDecline ?? false))
                    <form method="POST" action="{{ $link('account-invitations.undo-decline') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button" type="submit">Отменить отказ</button>
                    </form>
                @elseif(!$previewMode && !$invitation->isExpired() && !$currentUser)
                    <p>Чтобы изменить ответ, войдите в аккаунт с подтверждённым email приглашения.</p>
                    <p><a class="button" href="{{ $link('login', ['redirect_to' => $link('account-invitations.continue')]) }}">Войти</a></p>
                @endif
            @elseif($result === 'completed')
                @if($previewMode || ($currentUser && $invitation->accepted_user_id !== null && $currentUser->isSameIdentity((int) $invitation->accepted_user_id)))
                    <h2>Подключение завершено</h2>
                    <p>Процедура завершена. Актуальные договоры и полномочия доступны в личном кабинете.</p>
                    <p><a class="button primary" href="{{ ($previewMode ? $link('account') : $link('account.contracts')) }}">Мои контракты</a></p>
                    <h3>Первые шаги на MSKBA</h3>
                    <p>Посмотрите свои договоры и настройте личный кабинет. Эти действия необязательны.</p>
                    <p><a href="{{ $link('account') }}">Открыть личный кабинет</a></p>
                @else
                    <p>Приглашение уже обработано. Для просмотра своих полномочий войдите в аккаунт, который принял приглашение.</p>
                    <p><a class="button primary" href="{{ $link('login', ['redirect_to' => $link('account-invitations.continue')]) }}">Войти</a></p>
                @endif
            @elseif($result === 'expired' || ($invitation->isExpired() && $invitation->accepted_user_id === null))
                <p>Срок действия ссылки истёк. Попросите администратора обновить приглашение: новая ссылка заменит старую.</p>
            @elseif($invitation->accepted_user_id !== null)
                @if(!$currentUser || !$currentUser->isSameIdentity((int) $invitation->accepted_user_id))
                    <p>Это приглашение уже закреплено за другим аккаунтом. Войдите в тот аккаунт, который принял приглашение.</p>
                    <p><a class="button primary" href="{{ $link('login') }}">Войти</a></p>
                @elseif($invitation->role === 'owner')
                    <h2>Следующий этап — подтверждение управления площадкой</h2>
                    <p>Адрес электронной почты подтверждён. Теперь подайте заявку с основанием владения или управления. После проверки и одобрения будут выданы полномочия владельца.</p>
                    <p><a class="button primary" href="{{ $link('account.venue-contracts.show', ['venue' => $invitation->scope_id]) }}">Перейти к подтверждению управления</a></p>
                @elseif($invitation->progress === 'awaiting_authorization')
                    <h2>Ожидается согласование полномочий</h2>
                    <p>Приглашение принято. Для назначения роли требуется дополнительная проверка со стороны портала. Повторно принимать приглашение не нужно.</p>
                    <p><a class="button primary" href="{{ $link('account') }}">Открыть личный кабинет</a></p>
                @elseif(!$previewMode && ($canResume ?? false))
                    <h2>Завершаем подключение к площадке</h2>
                    <form method="POST" action="{{ $link('account-invitations.resume') }}" @if($autoResume ?? false) data-invitation-auto-resume @endif>
                        @csrf
                        <input type="hidden" name="invitation_id" value="{{ $invitation->public_id }}">
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button primary" type="submit">Продолжить</button>
                    </form>
                @else
                    <h2>Завершите подтверждение аккаунта</h2>
                    <p>После выполнения необходимых условий аккаунта вы вернётесь к приглашению для завершения назначения роли.</p>
                    @if($previewMode)
                        <p><a class="button primary" href="{{ $link('account.confirmation') }}">Подтвердить профиль</a></p>
                    @else
                        <form method="POST" action="{{ $link('account-invitations.confirmation') }}">
                            @csrf
                            <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                            <button class="button primary" type="submit">Продолжить подтверждение</button>
                        </form>
                    @endif
                @endif
            @elseif(!$previewMode && ($intent ?? null) === 'decline')
                <h2>Подтвердите отказ</h2>
                @if($canDecline ?? false)
                    <form method="POST" action="{{ $link('account-invitations.decline') }}" data-invitation-auto-resume>
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button" type="submit">Отклонить приглашение</button>
                    </form>
                @elseif(!$currentUser)
                    <p>Ваш выбор сохранён. Войдите в аккаунт с подтверждённым email приглашения.</p>
                    <p><a class="button primary" href="{{ $link('login', ['redirect_to' => $link('account-invitations.continue')]) }}">Войти</a></p>
                    <p><a href="{{ $link('register', ['redirect_to' => $link('account-invitations.continue')]) }}">У меня ещё нет аккаунта</a></p>
                @else
                    <p>Ответ пока не отправлен. Подтвердите email приглашения в своём аккаунте. Заполнять весь профиль для отказа не нужно.</p>
                    <form method="POST" action="{{ $link('account-invitations.confirmation') }}">
                        @csrf
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                        <button class="button" type="submit">Подтвердить email</button>
                    </form>
                @endif
                <form method="POST" action="{{ $link('account-invitations.interest') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <button class="button" type="submit">Передумал, хочу принять</button>
                </form>
            @elseif(!$started)
                @if($invitation->issuer?->nickname || $invitation->issuer?->username)
                    <p>Вас приглашает <strong>{{ $invitation->issuer->nickname ?: $invitation->issuer->username }}</strong>.</p>
                @endif
                <p>Принятие приглашения позволит начать подключение к площадке. На следующем шаге вы сможете создать аккаунт или продолжить с существующим.</p>
                <form method="POST" action="{{ $link('account-invitations.interest') }}">
                    @unless($previewMode) @csrf @endunless
                    @unless($previewMode)
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    @endunless
                    <button class="button primary" type="submit">Принять приглашение</button>
                </form>
            @elseif(!$previewMode && ($autoAccept ?? false))
                <h2>Продолжаем подключение</h2>
                <p>Вы уже выбрали принятие приглашения, и нужный email подтверждён в вашем аккаунте.</p>
                <form method="POST" action="{{ $link('account-invitations.accept') }}" data-invitation-auto-resume>
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <input type="hidden" name="accept_invitation" value="1">
                    <input type="hidden" name="automatic" value="1">
                    <button class="button primary" type="submit">Продолжить</button>
                </form>
            @elseif($currentUser)
                <p>Вы вошли как <strong>{{ $currentUser->username }}</strong>. При принятии адрес <strong>{{ $invitation->contact_value }}</strong>, на который было отправлено письмо, будет привязан к вашему аккаунту и подтверждён.</p>
                <form method="POST" action="{{ $link('account-invitations.accept') }}">
                    @unless($previewMode) @csrf @endunless
                    @unless($previewMode)
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    @endunless
                    <p><label><input type="checkbox" name="accept_invitation" value="1" required> Я принимаю приглашение, подтверждаю, что этот email принадлежит мне, и согласен на его привязку к моему аккаунту.</label></p>
                    <button class="button primary" type="submit">Принять и подтвердить email</button>
                </form>
            @else
                <h2>Давайте познакомимся</h2>
                <p>Адрес электронной почты будет подтверждён после принятия приглашения.</p>
                <p>Уже есть аккаунт MSKBA? <a href="{{ $link('login', ['redirect_to' => $link('account-invitations.continue')]) }}">Войдите</a> и продолжите подключение.</p>
                <form method="POST" action="{{ $link('account-invitations.register') }}" class="app-invitation-form">
                    @unless($previewMode) @csrf @endunless
                    @unless($previewMode)
                        <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    @endunless
                    <div>
                        <label for="inv-email">Email для входа</label>
                        <input id="inv-email" type="email" value="{{ $invitation->contact_value }}" readonly>
                        <p>Вы можете использовать свой email в качестве логина для входа на портал.</p>
                    </div>
                    <div>
                        <label for="inv-proposed-username">Предложенный логин / никнейм</label>
                        <input id="inv-proposed-username" value="{{ $suggestedUsername }}" readonly>
                        <input type="hidden" name="proposed_username" value="{{ $suggestedUsername }}">
                        <label><input id="inv-custom-username-toggle" type="checkbox" name="custom_username" value="1" @checked($oldValue('custom_username'))> Хочу установить свой логин / никнейм</label>
                        <div class="app-invitation-custom-username">
                            <label for="inv-username">Свой логин</label>
                            <input id="inv-username" name="username" value="{{ $oldValue('custom_username') ? $oldValue('username') : '' }}" minlength="3" maxlength="32" autocomplete="username" @error('username') aria-invalid="true" aria-describedby="inv-username-error" @enderror>
                        </div>
                        @error('username') <small id="inv-username-error" class="app-invitation-form__error">{{ $message }}</small> @enderror
                    </div>
                    <div>
                        <p><strong>Пароль</strong></p>
                        <p>Мы создадим пароль автоматически и отправим его на email после принятия приглашения. Вы сможете сменить его в личном кабинете.</p>
                        <label><input id="inv-custom-password-toggle" type="checkbox" name="custom_password" value="1" @checked($oldValue('custom_password'))> Хочу установить свой пароль</label>
                        <div class="app-invitation-custom-password">
                            <label for="inv-password">Пароль (от 6 символов, заглавная и строчная буквы, цифра и спецсимвол)</label>
                            <input id="inv-password" name="password" type="password" minlength="6" autocomplete="new-password" @error('password') aria-invalid="true" aria-describedby="inv-password-error" @enderror>
                            @error('password') <small id="inv-password-error" class="app-invitation-form__error">{{ $message }}</small> @enderror
                            <label for="inv-password-repeat">Повтор пароля</label>
                            <input id="inv-password-repeat" name="password_confirmation" type="password" autocomplete="new-password">
                            <label><input type="checkbox" data-invitation-show-password> Показать пароль</label>
                        </div>
                    </div>
                    <div><label for="inv-first-name">Имя (необязательно)</label><input id="inv-first-name" @error('first_name') aria-invalid="true" aria-describedby="inv-first-name-error" @enderror name="first_name" value="{{ $oldValue('first_name') }}" maxlength="255">@error('first_name') <small id="inv-first-name-error" class="app-invitation-form__error">{{ $message }}</small> @enderror</div>
                    <div><label for="inv-last-name">Фамилия (необязательно)</label><input id="inv-last-name" @error('last_name') aria-invalid="true" aria-describedby="inv-last-name-error" @enderror name="last_name" value="{{ $oldValue('last_name') }}" maxlength="255">@error('last_name') <small id="inv-last-name-error" class="app-invitation-form__error">{{ $message }}</small> @enderror</div>
                    <p><label><input type="checkbox" name="privacy_consent" value="1" required @checked($oldValue('privacy_consent'))> Согласен с <a class="app-invitation__privacy-link" href="{{ $link('privacy.policy') }}" target="_blank" rel="noopener noreferrer">обработкой персональных данных</a>.</label></p>
                    <p><label><input type="checkbox" name="accept_invitation" value="1" required @checked($oldValue('accept_invitation'))> Принимаю приглашение и подтверждаю принадлежность мне указанного email.</label></p>
                    <button type="submit" class="button primary">Создать аккаунт и принять приглашение</button>
                </form>
            @endif
            @if(!$previewMode && $invitation->canManageLink() && !$invitation->isExpired() && ($intent ?? null) !== 'decline')
                <form method="POST" action="{{ $link('account-invitations.decline') }}">
                    @csrf
                    <input type="hidden" name="invitation_form_key" value="{{ $formKey }}">
                    <button class="button" type="submit">Отказаться</button>
                </form>
            @endif
            @if($portalContacts !== [])
                <div class="app-invitation__contacts">
                    <strong>Контакты MSKBA</strong>
                    @foreach($portalContacts as $contact)
                        <p><a href="{{ $previewMode ? '#' : $contact['href'] }}">{{ $contact['value'] }}</a></p>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</section>
<style>
    /* Token-free invitation onboarding: scoped to this page and both appearances. */
    .app-invitation.section { padding-top:clamp(28px,3.5vw,52px); padding-bottom:clamp(48px,5vw,80px); }
    .app-invitation__privacy-link { color:var(--accent,#ea5a00) !important; text-decoration:underline !important; text-underline-offset:3px; font-weight:600; }
    .app-invitation__privacy-link:hover { color:var(--accent-hover,#b84900) !important; }
    .app-invitation__container { max-width:820px; margin-inline:auto; }
    .app-invitation__title { margin:0 0 22px; font-size:clamp(30px,3.2vw,46px); line-height:1.12; letter-spacing:-.03em; overflow-wrap:anywhere; }
    .app-invitation__panel { padding:clamp(20px,3vw,36px); margin-top:0; }
    .app-invitation__details { display:grid; gap:5px; padding-bottom:20px; margin-bottom:20px; border-bottom:1px solid var(--line,#ddd); }
    .app-invitation__details p { margin:0; line-height:1.5; overflow-wrap:anywhere; }
    .app-invitation__panel > h2 { margin:18px 0 10px; font-size:clamp(21px,2.4vw,27px); line-height:1.2; }
    .app-invitation__panel > p { margin:8px 0; line-height:1.55; }
    .app-invitation__panel .notice { margin-block:12px; }
    .app-invitation-form { display:grid; gap:17px; margin-top:24px; }
    .app-invitation-form > div { display:grid; gap:7px; min-width:0; }
    .app-invitation-form input:not([type=checkbox]) { width:100%; min-width:0; box-sizing:border-box; padding:12px 14px; border:1px solid var(--control-line,var(--line,#cfcfcf)); border-radius:10px; background:var(--field,var(--surface,#fff)); color:var(--text,#222); }
    .app-invitation-form input[aria-invalid="true"] { border-color:var(--danger,#d33); }
    .app-invitation-form label { font-weight:500; line-height:1.5; }
    .app-invitation-form > p { margin:0; line-height:1.5; }
    .app-invitation-custom-username, .app-invitation-custom-password { display:grid; gap:7px; }
    .app-invitation-form p { margin:0; overflow-wrap:anywhere; }
    .app-invitation__contacts { margin-top:24px; padding-top:16px; border-top:1px solid var(--line,#ddd); overflow-wrap:anywhere; }
    .app-invitation__contacts p { margin:4px 0; }
    .app-invitation input:focus-visible, .app-invitation button:focus-visible { outline:2px solid var(--accent,#ea5a00); outline-offset:2px; }
    @supports selector(:has(*)) {
        .app-invitation-form div:has(> label > #inv-custom-username-toggle:not(:checked)) > .app-invitation-custom-username,
        .app-invitation-form div:has(> label > #inv-custom-password-toggle:not(:checked)) > .app-invitation-custom-password { display:none; }
    }
    .app-invitation-form input:not([type=checkbox]) { font-size:16px; }
    .app-invitation-form__error { display:block; color:var(--danger,#d33); font-size:13px; }
    .app-invitation-form .button { justify-self:start; max-width:100%; white-space:normal; }
    @media (max-width:600px) {
        .app-invitation.section { padding-top:28px; }
        .app-invitation__title { margin-bottom:18px; }
        .app-invitation-form .button { width:100%; }
    }
</style>
<script>
    (() => {
        const panel = document.querySelector('.app-invitation');
        if (!panel) return;
        const resume = panel.querySelector('form[data-invitation-auto-resume]');
        if (resume) resume.requestSubmit();
        const bind = (id, selector) => {
            const toggle = panel.querySelector(id);
            const fields = panel.querySelector(selector);
            if (!toggle || !fields) return;
            const sync = () => {
                for (const field of fields.querySelectorAll('input:not([type=checkbox])')) {
                    field.disabled = !toggle.checked;
                    field.required = toggle.checked;
                }
            };
            toggle.addEventListener('change', sync);
            sync();
        };
        bind('#inv-custom-username-toggle', '.app-invitation-custom-username');
        bind('#inv-custom-password-toggle', '.app-invitation-custom-password');
        panel.querySelector('[data-invitation-show-password]')?.addEventListener('change', event => {
            for (const field of panel.querySelectorAll('#inv-password, #inv-password-repeat')) {
                field.type = event.target.checked ? 'text' : 'password';
            }
        });
    })();
</script>
