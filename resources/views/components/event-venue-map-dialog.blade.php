<dialog class="mskba-modal quick-event-venue-map {{ $quickApp ? 'quick-event-venue-map--app' : 'quick-event-venue-map--dark' }}"
    id="{{ $venueMapId }}" data-quick-venue-map-dialog aria-labelledby="{{ $venueMapId }}-title">
    <header class="mskba-modal__header quick-event-dialog__heading">
        <h2 id="{{ $venueMapId }}-title">Выбрать площадку на карте</h2>
        <button type="button" class="icon-button quick-event-dialog__close" data-quick-venue-map-close aria-label="Закрыть">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12"/><path d="M6 6l12 12"/></svg>
        </button>
    </header>
    <div class="mskba-modal__body quick-event-venue-map__body">
        <p class="quick-event-dialog__hint" data-quick-venue-map-status role="status">Нажмите на площадку на карте.</p>
        <div class="quick-event-venue-map__stage">
            <div class="quick-event-venue-map__canvas" data-quick-venue-map-canvas
                data-map-api-key="{{ config('integrations.yandex.api_key') }}" aria-label="Карта площадок"></div>
            <div class="quick-event-venue-map__preview" data-quick-venue-map-preview
                aria-label="Информация о площадке" hidden></div>
        </div>
        <div class="quick-event-venue-map__toolbar">
            <button type="button" class="{{ $quickSecondary }}" data-quick-venue-map-nearby
                aria-pressed="false" hidden>Рядом со мной</button>
        </div>
        <div class="quick-event-venue-map__fallback" data-quick-venue-map-fallback hidden></div>
    </div>
    <footer class="mskba-modal__footer quick-event-dialog__actions">
        <button type="button" class="{{ $quickSecondary }}" data-quick-venue-map-close>Закрыть</button>
    </footer>
</dialog>
