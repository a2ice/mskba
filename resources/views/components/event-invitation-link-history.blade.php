<div class="event-invite-history" data-invite-history data-history-url="{{ route('events.participation-invitations.links.history', [$event->routeIdentifier(),$source->id]) }}" hidden>
    <div class="event-invite-history__header">
        <strong data-history-heading>История переходов</strong>
        <button class="button ghost" type="button" data-history-close>Свернуть</button>
    </div>
    <p class="muted" data-history-status role="status"></p>
    <div class="event-invite-history__scroll">
        <table class="event-invite-history__table">
            <thead><tr><th>№</th><th>Ключ</th><th>Переход</th><th>Приглашение</th><th>Пользователь</th><th>Статус</th><th>Ответ</th></tr></thead>
            <tbody data-history-rows></tbody>
        </table>
    </div>
    <div class="event-invite-history__pagination">
        <button class="button secondary" type="button" data-history-prev disabled>Назад</button>
        <span class="muted" data-history-page></span>
        <button class="button secondary" type="button" data-history-next disabled>Далее</button>
    </div>
</div>
