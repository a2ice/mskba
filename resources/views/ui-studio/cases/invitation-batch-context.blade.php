@php
    $admin = $kind==='invitation-admin-context';
    $contextStates = $admin ? [
        'normal'=>['Вы получили приглашение','Администратор MSKBA приглашает вас стать представителем площадки «Спортивный зал».','Принять','account'],
        'account'=>['У вас уже есть аккаунт на MSKBA?','Выбранное действие будет сохранено до входа.','Да, войти','email'],
        'new'=>['Давайте познакомимся','Укажите только сведения, необходимые для этого приглашения.','Продолжить','email'],
        'email'=>['Подтверждение email','В рабочем сценарии принадлежность фиксированного контакта проверяется по персональному приглашению.','Продолжить','pending'],
        'pending'=>['Приглашение принято','Назначение полномочий ожидает согласования. Доступ пока не предоставлен.','В личный кабинет',null],
        'accepted'=>['Полномочия предоставлены','Роль назначена в пределах проверенного приглашения.','В личный кабинет',null],
        'declined'=>['Вы отклонили приглашение','Ответ сохранён.',null,null],
        'conflict'=>['Контакт уже связан с аккаунтом','Войдите в соответствующий аккаунт. Не создавайте дубликат.','Войти','account'],
        'expired'=>['Срок действия приглашения истёк','Обратитесь к отправителю за новым приглашением.',null,null],
    ] : [
        'normal'=>['Вечерняя игра в баскетбол','12 декабря, 19:00 · Спортивный зал. Переход открывает мероприятие в MSKBA Mini App.','Перейти','linked'],
        'linked'=>['Вечерняя игра в баскетбол','Telegram подтверждён, существующий аккаунт найден. Вы можете продолжить без повторного входа.','Участвовать','result'],
        'new'=>['Давайте познакомимся','Telegram подтверждён. Укажите имя для продолжения.','Продолжить','result'],
        'unlinked'=>['У вас уже есть аккаунт на MSKBA?','Подтвердите владение существующим аккаунтом, чтобы безопасно привязать Telegram.','Войти',null],
        'invalid'=>['Не удалось подтвердить Telegram','Продолжите через обычный безопасный вход.','Войти',null],
        'result'=>['Вы успешно присоединились к мероприятию','Участие подтверждено. Переход по публичной ссылке не создаёт личные доверенные связи.','К мероприятию',null],
        'fallback'=>['Вечерняя игра в баскетбол','Публикация Telegram недоступна. Используется обычная разрешённая ссылка на мероприятие.','Перейти к мероприятию',null],
    ];
@endphp
<section class="panel invitation-batch__panel" data-context-panels>
    @foreach($contextStates as $key=>[$heading,$description,$action,$next])
    <div data-context-panel="{{ $key }}" @if($fixtureState!==$key) hidden @endif>
        <h2 tabindex="-1">{{ $heading }}</h2><p>{{ $description }}</p>
        @if($key==='new')<div class="field-group"><label for="context-name">Как к вам обращаться?</label><input id="context-name" maxlength="80" autocomplete="off" required></div><label class="check-label"><input type="checkbox" required data-context-consent><span>Согласен на обработку персональных данных (демонстрация)</span></label>@endif
        <div class="actions">
            @if($action)<button type="button" class="button primary" @if($next) data-context-next="{{ $next }}" @else data-preview-label="{{ $action }}" @endif>{{ $action }}</button>@endif
            @if($admin && $key==='normal')<button type="button" class="button secondary" data-context-next="account" data-context-intent="decline">Отказаться</button>@endif
            @if($admin && $key==='account')<button type="button" class="button secondary" data-context-next="new">Нет, создать аккаунт</button>@endif
            @if($key!=='normal')<button type="button" class="button ghost" data-context-next="normal">К началу демо</button>@endif
        </div>
    </div>
    @endforeach
</section>
