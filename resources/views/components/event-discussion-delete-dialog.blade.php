@once
<dialog class="mskba-modal venue-play-dialog venue-play-delete-dialog {{ $isAppTheme ? 'venue-play-dialog--app' : '' }}" data-venue-play-delete-dialog aria-labelledby="venue-play-delete-title" aria-describedby="venue-play-delete-question">
    <header class="mskba-modal__header venue-play-dialog__header">
        <h2 id="venue-play-delete-title">Удалить сообщение</h2>
        <button type="button" class="icon-button venue-play-dialog__close" data-venue-play-delete-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button>
    </header>
    <div class="mskba-modal__body venue-play-dialog__body">
        <p id="venue-play-delete-question">Вы уверены, что хотите удалить?</p>
        <p data-venue-play-delete-error role="alert" hidden></p>
    </div>
    <footer class="mskba-modal__footer venue-play-dialog__footer">
        <button type="button" class="{{ $isAppTheme ? 'button danger' : 'btn btn--danger' }}" data-venue-play-delete-confirm>Да, удалить</button>
    </footer>
</dialog>
<dialog class="mskba-modal venue-play-dialog venue-play-participant-dialog {{ ($isAppTheme ?? false) ? 'venue-play-dialog--app' : '' }}" data-venue-play-participant-dialog aria-labelledby="venue-play-participant-title">
    <header class="mskba-modal__header venue-play-dialog__header">
        <h2 id="venue-play-participant-title">Участник</h2>
        <button type="button" class="icon-button venue-play-dialog__close" data-participant-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12M6 6l12 12"/></svg></button>
    </header>
    <div class="mskba-modal__body venue-play-dialog__body mskba-scroll">
        <p data-participant-state role="status"></p>
        <div data-participant-details hidden></div>
    </div>
    <footer class="mskba-modal__footer venue-play-dialog__footer">
        <a class="{{ ($isAppTheme ?? false) ? 'button secondary' : 'btn btn--secondary' }}" data-participant-profile hidden>К профилю</a>
        <button type="button" class="{{ ($isAppTheme ?? false) ? 'button primary' : 'btn btn--primary' }}" data-participant-message hidden>Написать сообщение</button>
    </footer>
</dialog>
@endonce
