@php
    $admin = $kind==='invitation-admin-context';
    $contextStates = $admin ? [
        'normal'=>['Вы получили приглашение','Администратор MSKBA приглашает вас стать представителем площадки «Спортивный зал».','Принять','account'],
        'account'=>['У вас уже есть аккаунт на MSKBA?','Мы запомним ваш ответ. Осталось войти или зарегистрироваться.','Да, войти','email'],
        'new'=>['Давайте познакомимся','Расскажите немного о себе, чтобы продолжить.','Продолжить','email'],
        'email'=>['Подтвердите электронную почту','Подтвердите, что приглашение пришло на вашу электронную почту.','Продолжить','pending'],
        'pending'=>['Приглашение принято','Осталось дождаться подтверждения от MSKBA. Мы сообщим, когда всё будет готово.','В личный кабинет',null],
        'accepted'=>['Теперь вы представитель площадки','В личном кабинете доступны возможности вашей новой роли.','В личный кабинет',null],
        'declined'=>['Вы отклонили приглашение','Ответ сохранён.',null,null],
        'conflict'=>['У вас уже есть аккаунт','Эта почта уже используется. Войдите в свой аккаунт.','Войти','account'],
        'expired'=>['Приглашение больше не действует','Попросите отправителя пригласить вас снова.',null,null],
    ] : [
        'normal'=>['Вечерняя игра в баскетбол','12 декабря, 19:00 · Спортивный зал.','Открыть в Telegram','linked'],
        'linked'=>['Вечерняя игра в баскетбол','Вы уже вошли. Присоединяйтесь к игре!','Участвовать','result'],
        'new'=>['Давайте познакомимся','Как к вам обращаться?','Продолжить','result'],
        'unlinked'=>['У вас уже есть аккаунт на MSKBA?','Войдите в свой аккаунт, чтобы связать его с Telegram.','Войти',null],
        'invalid'=>['Не удалось войти через Telegram','Войдите в MSKBA другим способом.','Войти',null],
        'result'=>['Вы участвуете!','Участие подтверждено. До встречи на игре!','К мероприятию',null],
        'fallback'=>['Вечерняя игра в баскетбол','Не получилось открыть в Telegram. Можно посмотреть мероприятие на сайте MSKBA.','Перейти к мероприятию',null],
    ];
@endphp
<section class="panel invitation-batch__panel" data-context-panels>
    @foreach($contextStates as $key=>[$heading,$description,$action,$next])
    <div data-context-panel="{{ $key }}" @if($fixtureState!==$key) hidden @endif>
        <h2 tabindex="-1">{{ $heading }}</h2><p>{{ $description }}</p>
        @if($key==='new')<div class="field-group"><label for="context-name">Как к вам обращаться?</label><input id="context-name" maxlength="80" autocomplete="off" required></div><label class="check-label"><input type="checkbox" required data-context-consent><span>Согласен на обработку персональных данных</span></label>@endif
        <div class="actions">
            @if($action)<button type="button" class="button primary" @if($next) data-context-next="{{ $next }}" @else data-preview-label="{{ $action }}" @endif>{{ $action }}</button>@endif
            @if($admin && $key==='normal')<button type="button" class="button secondary" data-context-next="account" data-context-intent="decline">Отказаться</button>@endif
            @if($admin && $key==='account')<button type="button" class="button secondary" data-context-next="new">Нет, создать аккаунт</button>@endif
            @if($key!=='normal')<button type="button" class="button ghost" data-context-next="normal">К началу (демо)</button>@endif
        </div>
    </div>
    @endforeach
</section>
