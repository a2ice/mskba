<dialog class="mskba-modal app-event-dialog" id="event-closure" aria-labelledby="event-closure-title">
    <header class="mskba-modal__header">
        <h2 id="event-closure-title">{{ $event->isClosed() ? 'Повторно открыть мероприятие?' : 'Закрыть мероприятие?' }}</h2>
        <button type="button" class="icon-button" data-event-dialog-close aria-label="Закрыть"><svg aria-hidden="true"><use href="#close"/></svg></button>
    </header>
    <form method="POST" action="{{ route('events.closure', $event->routeIdentifier()) }}">
        @csrf @method('PATCH')
        <input type="hidden" name="closed" value="{{ $event->isClosed() ? '0' : '1' }}">
        <div class="mskba-modal__body mskba-scroll">
            @if($event->isClosed())
                <p>Снова будут доступны приглашения фактических участников, комментарии и реакции. Ранее отозванные приглашения не восстановятся.</p>
            @else
                <p>Состав участников будет зафиксирован. Действующие незавершённые приглашения прекратят действовать, а фотографии, комментарии и реакции останутся доступны для просмотра.</p>
                <p>Выставление и оплата счетов останутся доступны.</p>
            @endif
        </div>
        <footer class="mskba-modal__footer">
            <button type="button" class="button secondary" data-event-dialog-close>Отмена</button>
            <button type="submit" class="button primary">{{ $event->isClosed() ? 'Повторно открыть' : 'Закрыть мероприятие' }}</button>
        </footer>
    </form>
</dialog>
