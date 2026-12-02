@php
    $records = $isConnections ? [
        ['id'=>'c1','type'=>'personal','type_label'=>'Личная связь','status'=>'active','status_label'=>'Доверенная связь','direction'=>'outgoing','title'=>'Алексей','meta'=>'Основание: принято приглашение на мероприятие · 2 декабря','action'=>'Подробнее'],
        ['id'=>'c2','type'=>'event','type_label'=>'Мероприятие','status'=>'active','status_label'=>'Участвую','direction'=>'outgoing','title'=>'Вечерняя игра в баскетбол','meta'=>'12 декабря · 19:00','action'=>'К мероприятию'],
        ['id'=>'c3','type'=>'team','type_label'=>'Команда','status'=>'active','status_label'=>'Участник','direction'=>'outgoing','title'=>'Баскетбольная команда','meta'=>'Действующее членство','action'=>'К команде'],
        ['id'=>'c4','type'=>'section','type_label'=>'Секция','status'=>'pending','status_label'=>'Заявка на рассмотрении','direction'=>'outgoing','title'=>'Баскетбольная секция','meta'=>'Заявка · 2 декабря','action'=>'Подробнее'],
        ['id'=>'c5','type'=>'personal','type_label'=>'Личная связь','status'=>'pending','status_label'=>'Ожидает ответа','direction'=>'incoming','title'=>'Мария','meta'=>'Входящее приглашение','action'=>'К приглашению'],
    ] : [
        ['id'=>'i1','type'=>'event','type_label'=>'Мероприятие','status'=>'pending','status_label'=>'Ожидает ответа','direction'=>'incoming','title'=>'Вечерняя игра в баскетбол','meta'=>'От Алексея · 12 декабря, 19:00','action'=>'Подробнее'],
        ['id'=>'i2','type'=>'personal','type_label'=>'Личная связь','status'=>'accepted','status_label'=>'Принято','direction'=>'incoming','title'=>'Мария','meta'=>'От Марии · 2 декабря','action'=>'Подробнее'],
        ['id'=>'i3','type'=>'team','type_label'=>'Команда','status'=>'declined','status_label'=>'Отклонено','direction'=>'incoming','title'=>'Баскетбольная команда','meta'=>'От представителя команды · 1 декабря','action'=>'Подробнее'],
        ['id'=>'i4','type'=>'event','type_label'=>'Мероприятие','status'=>'pending','status_label'=>'Ожидает ответа','direction'=>'outgoing','title'=>'Тренировка','meta'=>'Для Марии · 13 декабря','action'=>'Подробнее'],
        ['id'=>'i5','type'=>'personal','type_label'=>'Личная связь','status'=>'expired','status_label'=>'Просрочено','direction'=>'outgoing','title'=>'Алексей','meta'=>'Для Алексея · 1 декабря','action'=>'Подробнее'],
        ['id'=>'i6','type'=>'section','type_label'=>'Секция','status'=>'revoked','status_label'=>'Аннулировано','direction'=>'outgoing','title'=>'Баскетбольная секция','meta'=>'Для нового участника · 1 декабря','action'=>'Подробнее'],
    ];
    if ($fixtureState==='empty') $records=[];
@endphp
<section class="account-collection invitation-batch__collection" data-batch-list data-connections="{{ $isConnections ? '1' : '0' }}">
    @if($isConnections)
    <div class="account-collection__toolbar"><button type="button" class="button primary" data-preview-label="Создать приглашение">Создать приглашение</button></div>
    @else
    <div class="account-collection__tabs" role="group" aria-label="Направление приглашений"><button type="button" data-direction="incoming" aria-pressed="true" class="is-current">Входящие</button><button type="button" data-direction="outgoing" aria-pressed="false">Исходящие</button></div>
    @endif
    <div class="account-collection__filters" aria-label="Фильтры">
        <label class="account-collection__field" for="batch-type"><span>Тип</span><span class="select-control"><select id="batch-type" data-batch-type><option value="">Все типы</option></select>@include('account.partials.native-select-chevron')</span></label>
        <label class="account-collection__field" for="batch-status"><span>Статус</span><span class="select-control"><select id="batch-status" data-batch-status><option value="">Все статусы</option></select>@include('account.partials.native-select-chevron')</span></label>
        <button class="account-collection__reset" type="button" data-batch-reset><svg aria-hidden="true"><use href="#refresh"/></svg>Сбросить</button>
    </div>
    <p class="account-collection__count" role="status" data-batch-count></p>
    <div class="account-collection__cards" data-batch-cards>
    @foreach($records as $record)
        <article class="account-collection__card" data-record data-record-type="{{ $record['type'] }}" data-record-type-label="{{ $record['type_label'] }}" data-record-status="{{ $record['status'] }}" data-record-status-label="{{ $record['status_label'] }}" data-record-direction="{{ $record['direction'] }}">
            <div class="account-collection__card-head"><div><p class="account-collection__eyebrow">{{ $record['type_label'] }}</p><h2>{{ $record['title'] }}</h2></div><span class="account-collection__status @if(in_array($record['status'],['accepted','active'])) is-active @elseif($record['status']==='pending') invitation-batch__pending @elseif($record['status']==='declined') invitation-batch__declined @endif">{{ $record['status_label'] }}</span></div>
            <p class="account-collection__meta">{{ $record['meta'] }}</p>
            <div class="account-collection__actions"><button class="account-collection__action" type="button" data-preview-label="{{ $record['action'] }}: {{ $record['title'] }}">{{ $record['action'] }}</button>
            @if(!$isConnections && $record['direction']==='incoming' && $record['status']==='pending')<button class="account-collection__action" type="button" data-preview-label="Личная переписка">Обсудить</button>@endif
            @if($isConnections && $record['type']==='personal' && $record['status']==='active')<button class="account-collection__action" type="button" data-remove-connection>Удалить из доверенных</button>@endif
            </div>
        </article>
    @endforeach
    </div>
    <p class="account-collection__empty" data-batch-empty hidden></p>
    <p class="muted" data-batch-loading role="status" hidden>Загружаем…</p>
    <div class="account-collection__empty" data-batch-error hidden><p role="alert">Не удалось загрузить список.</p><button class="account-collection__action" type="button" data-batch-retry>Повторить</button></div>
</section>
<dialog class="mskba-modal invitation-batch__dialog" data-remove-dialog aria-labelledby="remove-connection-title"><header class="mskba-modal__header"><h2 id="remove-connection-title">Удалить доверенную связь?</h2></header><div class="mskba-modal__body"><p>Пользователь будет удалён из вашего доверенного списка. Обратная связь не меняется.</p></div><footer class="mskba-modal__footer actions"><button class="button secondary" type="button" data-remove-cancel>Отмена</button><button class="button primary" type="button" data-remove-confirm>Удалить</button></footer></dialog>
