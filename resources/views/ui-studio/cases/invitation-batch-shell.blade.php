{{-- Isolated synthetic fixtures; no portal routes, credentials, actual submissions or external navigation. --}}
@php
    $isList = in_array($kind, ['invitation-catalog','connection-catalog'], true);
    $isConnections = $kind === 'connection-catalog';
    $accountLayout = $isList || $kind === 'invitation-create' || $kind === 'invitation-private-chat';
    $titles = ['invitation-catalog'=>'Приглашения','connection-catalog'=>'Мои связи','invitation-create'=>'Создать приглашение','invitation-private-chat'=>'Сообщения','invitation-admin-context'=>'Вы получили приглашение','invitation-telegram-context'=>'Мероприятие'];
@endphp
@if($isList)
<style>{!! file_get_contents(resource_path('themes/mskba_app/css/account-collection.css')) !!}</style>
@endif
<style>{!! file_get_contents(resource_path('views/ui-studio/cases/invitation-batch.css')) !!}</style>
<main class="container invitation-batch {{ $accountLayout ? 'invitation-batch--account' : 'invitation-batch--entry' }}" data-invitation-batch data-kind="{{ $kind }}" data-state="{{ $fixtureState }}">
    <header class="app-account-overview__intro"><h1 tabindex="-1" data-batch-heading>{{ $titles[$kind] }}</h1></header>
    <div class="{{ $accountLayout ? 'app-account-layout' : 'invitation-batch__single' }}">
        @if($accountLayout)
        <aside class="app-account-layout__aside invitation-batch__nav">
            <nav class="panel app-account-nav" aria-label="Разделы аккаунта">
                <div class="app-account-nav__links">
                    @foreach(['Дашборд'=>'home','Профиль'=>'user','Участие'=>'ball','Спортивная форма'=>'shirt','Подписки'=>'bell','Избранное'=>'heart','Приглашения'=>'contact-mail','Мои связи'=>'people','Сообщения'=>'message','Контракты'=>'file-description','Кошелёк'=>'currency-ruble','Настройки'=>'sliders'] as $label=>$icon)
                    <button class="app-account-nav__link invitation-batch__nav-item" type="button" @if(($kind==='invitation-catalog' && $label==='Приглашения') || (in_array($kind,['connection-catalog','invitation-create']) && $label==='Мои связи') || ($kind==='invitation-private-chat' && $label==='Сообщения')) aria-current="page" @endif data-preview-label="{{ $label }}">
                        <svg class="app-account-nav__icon" aria-hidden="true"><use href="#{{ $icon }}"/></svg><span class="app-account-nav__label">{{ $label }}</span>
                    </button>
                    @endforeach
                </div>
            </nav>
        </aside>
        @endif
        <div class="{{ $accountLayout ? 'app-account-layout__content' : '' }} invitation-batch__content">
            @if($isList)
                @include('ui-studio.cases.invitation-batch-collection')
            @elseif($kind==='invitation-create')
                <section class="panel invitation-batch__panel" data-create-form>
                    <div class="field-group"><label for="invite-purpose">Тип приглашения</label><span class="select-control"><select id="invite-purpose" data-create-purpose><option value="personal">Личная связь</option><option value="event">Мероприятие</option><option value="team">Команда</option><option value="section">Секция</option></select>@include('account.partials.native-select-chevron')</span></div>
                    <div class="field-group" data-create-context hidden><label for="invite-context">Куда приглашаем</label><span class="select-control"><select id="invite-context" data-context-select></select>@include('account.partials.native-select-chevron')</span></div>
                    <div class="field-group"><label for="invite-channel">Адресат</label><span class="select-control"><select id="invite-channel" data-create-channel><option value="user">Пользователь MSKBA</option><option value="email">По email</option><option value="link">Открытая ссылка</option></select>@include('account.partials.native-select-chevron')</span></div>
                    <div class="field-group" data-create-user><label for="invite-user">Пользователь</label><span class="select-control"><select id="invite-user"><option value="">Выберите пользователя</option><option>Алексей</option><option>Мария</option></select>@include('account.partials.native-select-chevron')</span></div>
                    <div class="field-group" data-create-email hidden><label for="invite-email">Email адресата</label><input id="invite-email" type="email" placeholder="name@example.test" autocomplete="off"></div>
                    <p class="muted" data-create-link hidden>Открытая ссылка не подтверждает личность или принадлежность контакта.</p>
                    <p class="muted" data-create-trust>Приглашение к личной связи.</p>
                    <div class="field-group"><label for="invite-comment">Сообщение (необязательно)</label><textarea id="invite-comment" rows="3" maxlength="1000"></textarea></div>
                    <p class="invitation-batch__error" role="alert" data-create-error hidden></p>
                    <div class="actions"><button type="button" class="button primary" data-create-submit>Создать приглашение</button><button type="button" class="button secondary" data-preview-label="Вернуться в Мои связи">Отмена</button></div>
                </section>
                <section class="panel invitation-batch__panel" data-create-result hidden><h2 tabindex="-1">Приглашение создано</h2><p>Демонстрация результата. Реальная отправка не выполнялась.</p><div class="actions"><button class="button primary" type="button" data-preview-label="Открыть приглашение">Открыть приглашение</button><button class="button secondary" type="button" data-create-reset>Создать ещё</button></div></section>
            @elseif($kind==='invitation-private-chat')
                <section class="app-messages app-messages--thread invitation-batch__thread" aria-label="Личное приглашение">
                    <header class="panel app-messages__thread-header"><button type="button" class="app-messages__back" aria-label="Все сообщения" data-preview-label="Все сообщения"><svg aria-hidden="true"><use href="#arrow"/></svg></button><span class="app-messages__avatar" aria-hidden="true"><svg><use href="#message"/></svg></span><div class="app-messages__thread-contact"><h2>{{ $fixtureState === 'anonymous' ? 'Личное приглашение' : 'Алексей' }}</h2><p>{{ $fixtureState === 'anonymous' ? 'Требуется подтверждение личности' : 'Личное приглашение · Вечерняя игра' }}</p></div></header>
                    <div class="panel app-messages__chat-log" role="region" aria-label="История переписки" tabindex="0"><div class="app-messages__history" role="log" data-chat-log>
                    @if($fixtureState === 'anonymous')
                        <p class="muted">Переписка доступна только после подтверждения личности адресата. Принимать приглашение для этого не обязательно.</p>
                    @else
                        <article class="app-messages__bubble app-messages__bubble--system"><div class="app-messages__bubble-head"><strong>Приглашение на мероприятие</strong></div><p>Вечерняя игра в баскетбол · 12 декабря, 19:00</p><p><strong>{{ $fixtureState==='accepted' ? 'Принято' : 'Ожидает ответа' }}</strong></p><button class="button secondary" type="button" data-preview-label="Открыть приглашение">К приглашению</button></article>
                        @if($fixtureState !== 'empty')
                        @php($viewer=(object)['id'=>1])
                        @foreach([['id'=>'demo-1','kind'=>'message','sender'=>(object)['id'=>2,'username'=>'Алексей','nickname'=>'Алексей'],'text'=>'Привет! Сможешь прийти на игру?','at'=>\Illuminate\Support\Carbon::parse('2026-12-03 12:00')],['id'=>'demo-2','kind'=>'message','sender'=>(object)['id'=>1,'username'=>'Вы','nickname'=>'Вы'],'text'=>'Привет! Уточни, пожалуйста, уровень игры.','at'=>\Illuminate\Support\Carbon::parse('2026-12-03 12:03')]] as $entry)
                        {!! \Illuminate\Support\Facades\View::file(resource_path('themes/mskba_app/views/pages/account/partials/chat-bubble.blade.php'), compact('viewer','entry'))->render() !!}
                        @endforeach
                        @endif
                    @endif
                    </div></div>
                    @if(in_array($fixtureState,['blocked','anonymous','accepted'],true))
                        <div class="panel invitation-batch__panel"><p>{{ match($fixtureState) {'blocked'=>'Отправка сообщений недоступна.', 'anonymous'=>'Подтвердите личность, чтобы открыть личную переписку.', default=>'Приглашение принято. Возможность дальнейшего общения определяется правилами доступа.'} }}</p></div>
                    @else
                        <fieldset class="panel app-messages__compose invitation-batch__composer"><label for="invite-chat-text" class="sr-only">Сообщение</label><textarea id="invite-chat-text" rows="3" maxlength="2000" placeholder="Введите сообщение…"></textarea><p class="invitation-batch__error" data-chat-error role="alert" @if($fixtureState!=='error') hidden @endif>Не удалось отправить сообщение. Попробуйте ещё раз.</p><div class="app-messages__compose-footer"><button class="button primary" type="button" data-chat-send>Отправить</button></div></fieldset>
                    @endif
                </section>
            @else
                @include('ui-studio.cases.invitation-batch-context')
            @endif
            <p class="muted invitation-batch__note" role="status" data-preview-note hidden></p>
        </div>
    </div>
</main>
<script>{!! file_get_contents(resource_path('views/ui-studio/cases/invitation-batch.js')) !!}</script>
