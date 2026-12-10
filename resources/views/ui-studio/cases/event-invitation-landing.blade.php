{{-- UI Studio only. Synthetic event, no production requests. --}}
@php
    $eilAsset = static function (string $name): string {
        $mime = str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg';
        return 'data:'.$mime.';base64,'.base64_encode(file_get_contents(resource_path('views/ui-studio/cases/event-invitation-assets/'.$name)));
    };
    $eilCss = file_get_contents(resource_path('views/ui-studio/cases/event-invitation-landing.css'));
    foreach (['hero.jpg','gym.jpg'] as $name) {
        $eilCss = str_replace('/ui-studio/event-invitation/'.$name, $eilAsset($name), $eilCss);
    }
@endphp
<style>{!! $eilCss !!}</style>
<div class="eil" data-state="{{ $state ?? 'normal' }}" data-assets="/ui-studio/event-invitation/">
<header class="eil-header">
  <div class="eil-nav eil-wrap">
    <a class="eil-logo" href="#eil-top" aria-label="MSKBA"><img src="{{ $eilAsset('logo.png') }}" alt=""><b>MSK<span>BA</span></b></a>
    <nav aria-label="Основное меню"><span>Площадки</span><span>Лиги</span><span class="active">Мероприятия <small>⌄</small></span><span>Участники <small>⌄</small></span><span>Новости</span><span>Магазин</span><span>Ещё <small>⌄</small></span></nav>
    <div class="eil-profile"><span>♡ 4</span><b>superadmin</b><i class="eil-avatar"></i></div>
  </div>
  <div class="eil-crumb"><div class="eil-wrap"><span>Главная</span><span>/</span><span>Мероприятия</span><span>/</span><strong>Приглашение</strong><span class="eil-crumb-end">‹　☰</span></div></div>
</header>
<section class="eil-hero" id="eil-top">
  <div class="eil-art" aria-hidden="true"><div class="eil-gym"></div><img class="eil-hoop" src="{{ $eilAsset('hoop.png') }}" alt=""><img class="eil-player" src="{{ $eilAsset('player.png') }}" alt=""><div class="eil-art-shade"></div></div>
  <div class="eil-ribbons"></div>
  <div class="eil-wrap eil-hero-inner">
    <div class="eil-eyebrow"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 6 9 7 9-7"/></svg>Личное приглашение на мероприятие</div>
    <h1>Игра <em>5×5</em></h1>
    <p class="eil-intro">Присоединяйся к игре! Собираем команду,<br class="eil-desk-break"> чтобы провести активный и яркий матч.</p>
    <div class="eil-facts">
      <div><i><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4m8-4v4m-8 7h1m6 0h1"/></svg></i><span><b>12 декабря 2026</b><small>13:30 – 14:30</small></span></div>
      <div><i><svg viewBox="0 0 24 24"><circle cx="12" cy="7" r="3"/><path d="M5 21v-2a7 7 0 0 1 14 0v2M5 5a3 3 0 0 0 0 6m14-6a3 3 0 0 1 0 6M2 19v-2m20 2v-2"/></svg></i><span><b>5×5</b><small><span data-eil-count>1</span> участник</small></span></div>
      <div><i><svg viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 4 16 4 16 0V5M4 10c0 4 16 4 16 0M4 15c0 4 16 4 16 0"/></svg></i><span><b>242 руб.</b><small>с участника</small></span></div>
    </div>
  </div>
  <svg class="eil-wave" viewBox="0 0 1440 108" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="eil-orange"><stop stop-color="#ff8b38" stop-opacity="0"/><stop offset="1" stop-color="#ff7800"/></linearGradient></defs><path fill="url(#eil-orange)" d="M0 74C240 40 400 112 800 99C1150 92 1300 42 1440 0V108H0Z"/><path fill="#fff0e6" d="M0 75C180 53 372 100 650 104C1010 115 1290 39 1440 23V108H0Z"/></svg>
</section>
<div class="eil-action-band" data-eil-band>
 <div class="eil-wrap eil-action-inner">
 <div class="eil-actions" role="group" aria-label="Ответ на приглашение">
  <button type="button" class="eil-action eil-accept" data-action="accept"><svg viewBox="0 0 24 24"><path d="m4 12 5 5L20 6"/></svg><span><span class="eil-long">Принять участие</span><span class="eil-short">Принять</span></span></button>
  <button type="button" class="eil-action" data-action="maybe"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Подумаю</span></button>
  <button type="button" class="eil-action" data-action="decline"><svg viewBox="0 0 24 24"><path d="M5 5l14 14M19 5 5 19"/></svg><span>Отклонить</span></button>
  <button type="button" class="eil-action eil-question" data-action="question"><svg viewBox="0 0 24 24"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l2.2-4A8.5 8.5 0 1 1 21 11.5Z"/></svg><span>Уточнить</span></button>
 </div>
 <div class="eil-summary"><b>5×5 · 12 декабря · 13:30–14:30</b><span>Баскетпоинт на Дубнинской · 242 ₽</span></div>
 </div>
</div>
<div class="eil-after">
 <div class="eil-wrap eil-venue">
  <div class="eil-venue-details"><img src="{{ $eilAsset('venue.jpg') }}" alt="Баскетбольный зал на Дубнинской"><div><small>Где играем</small><a href="#eil-location">Баскетпоинт на <span class="eil-venue-link-end">Дубнинской&nbsp;<span aria-hidden="true">›</span></span></a><p id="eil-location"><svg viewBox="0 0 24 24"><path d="M12 22S4 15 4 9a8 8 0 1 1 16 0c0 6-8 13-8 13Z"/><circle cx="12" cy="9" r="3"/></svg>Москва, Дубнинская улица, 75с1Б</p><div class="eil-metro"><span><i></i>Яхромская</span><span><i></i>Лианозово</span></div></div></div>
  <div class="eil-people"><h2>Участники <span><span data-eil-count>1</span> / 10</span></h2><div class="eil-people-row"><div class="eil-avatars"><i class="eil-avatar eil-online"></i>@for($i=0;$i<5;$i++)<i class="eil-avatar eil-empty"></i>@endfor<button type="button" class="eil-more" data-action="friend" aria-label="Пригласить друга">+</button></div><span class="eil-capacity" data-eil-capacity>Осталось 9 мест</span></div></div>
 </div>
 <section class="eil-wrap eil-discussion" id="eil-discussion"><h2>Обсуждение</h2><div class="eil-messages">
  <article><i class="eil-avatar"></i><div><header><b>Алексей Смирнов</b><time>Сегодня в 11:24</time></header><p>Привет! Играем по стандартным правилам? У нас будет замена или прямо 5 на 5 без ротации?</p></div></article>
  <article><i class="eil-avatar eil-avatar-alt"></i><div><header><b>Иван Ковалёв</b><time>Сегодня в 11:37</time></header><p>Привет! Я за. Могу взять с собой ещё одного игрока, если нужно добрать до 10. Дай знать!</p></div></article>
 </div>
 <form class="eil-composer"><textarea maxlength="200" rows="3" placeholder="Написать сообщение" aria-label="Сообщение"></textarea><div><span data-eil-remaining>200</span><small>Ctrl / ⌘ + Enter</small><button type="button" class="eil-options" aria-label="Действия сообщения" aria-expanded="false"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button><button type="submit" class="eil-send" aria-label="Отправить сообщение"><svg viewBox="0 0 24 24"><path d="M4 12h16m-7-7 7 7-7 7"/></svg></button></div></form>
 </section>
</div>
<footer class="eil-footer"><div class="eil-wrap eil-footer-inner"><div><a class="eil-logo" href="#eil-top"><img src="{{ $eilAsset('logo.png') }}" alt=""><b>MSK<span>BA</span></b></a><p>Баскетбольные площадки, игры, тренировки и сообщество Москвы и области.</p></div><details open><summary>ПОРТАЛ</summary><p>Площадки　 Мероприятия　 Опросы　 FAQ</p></details><details open><summary>ИНФОРМАЦИЯ</summary><p>О проекте　 Партнёрам　 Персональные данные<br>Настройки cookie　 support@mskba.ru</p></details><small>© 2026 MSKBA. Все права защищены.</small></div></footer>
<div class="eil-bottom-nav" aria-label="Мобильная навигация"><span>⌂<small>Главная</small></span><span>▦<small>Площадки</small></span><span class="eil-coin"><img src="{{ $eilAsset('logo.png') }}" alt="Личный кабинет"></span><span>◷<small>Игры</small></span><span>☰<small>Меню</small></span></div>
<dialog class="mskba-modal eil-native-modal" data-dialog="accept" aria-labelledby="eil-accept-title" data-surface-tone="success"><header class="mskba-modal__header"><h2 id="eil-accept-title">Вы участвуете!</h2><button type="button" class="icon-button" data-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header><div class="mskba-modal__body mskba-scroll"><p class="eil-result-copy">Вы успешно присоединились к игре.</p><div class="eil-friend-offer" data-friend-offer><i aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="3.5"/><path d="M2.5 21v-2a6.5 6.5 0 0 1 13 0v2M19 8v8m-4-4h8"/></svg></i><div><b>Пригласить друга?</b><p>Вместе играть ещё интереснее.</p></div></div></div><footer class="mskba-modal__footer"><button class="button secondary" type="button" data-close>Закрыть</button><button class="button primary" type="button" data-action="friend" data-friend-offer>Пригласить</button></footer></dialog>
<dialog class="mskba-modal eil-native-modal" data-dialog="decline" aria-labelledby="eil-decline-title" ><header class="mskba-modal__header"><h2 id="eil-decline-title">Отклонить приглашение?</h2><button type="button" class="icon-button" data-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header><div class="mskba-modal__body mskba-scroll"><form id="eil-decline-form" data-decline-form><p>Укажите причину, если хотите.</p><label class="field-group">Причина (необязательно)<select aria-label="Причина отказа"><option value="">Выберите причину</option><option>Не подходит время</option><option>Не подходит место</option><option>Не подходит стоимость</option><option>Другая причина</option></select></label><label class="field-group">Комментарий (необязательно)<textarea rows="4" maxlength="300" aria-label="Комментарий" placeholder="Комментарий"></textarea></label></form></div><footer class="mskba-modal__footer"><button class="button secondary" type="button" data-close>Отмена</button><button class="button primary" type="submit" form="eil-decline-form">Отклонить</button></footer></dialog>
<dialog class="mskba-modal eil-native-modal" data-dialog="friend" aria-labelledby="eil-friend-title" ><header class="mskba-modal__header"><h2 id="eil-friend-title">Пригласить друга</h2><button type="button" class="icon-button" data-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#close"/></svg></button></header><div class="mskba-modal__body mskba-scroll"><p>Демонстрационная ссылка на приглашение. Реальная рассылка не выполняется.</p></div><footer class="mskba-modal__footer"><button class="button primary" data-close type="button">Готово</button></footer></dialog>
<div class="eil-toast" role="status" hidden></div>
</div>
<script>{!! file_get_contents(resource_path('views/ui-studio/cases/event-invitation-landing.js')) !!}</script>

<script type="module">{!! file_get_contents(resource_path('themes/mskba_app/js/modal-dragging.js')) !!}
initModalDragging();</script>
