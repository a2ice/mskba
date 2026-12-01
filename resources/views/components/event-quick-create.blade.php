@php
    $quickApp = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $quickPrimary = $quickApp ? 'button primary' : 'btn btn--primary';
    $quickSecondary = $quickApp ? 'button secondary' : 'btn btn--secondary';
    $quickVenues = \App\Modules\Venue\Domain\Models\Venue::query()
        ->where('status', 'confirmed')->where('is_published', true)
        ->where(fn ($query) => $query->whereHas('publishedCourts')->orWhereDoesntHave('courts'))->with(['courts', 'location.address', 'location.metroStations'])
        ->orderBy('name')->get();
    $quickSelectedVenue = (int) ($quickEventVenueId ?? 0);
    $quickSelectedCourt = (int) ($quickEventCourtId ?? 0);
    $quickCourtChoices = $quickVenues->mapWithKeys(fn ($place) => [(string) $place->id =>
        $place->courts->where('is_published', true)->map(fn ($court) => ['id' => $court->id, 'name' => $court->name])->values()->all()])->all();
    $quickVenueMeta = $quickVenues->mapWithKeys(fn ($place) => [(string) $place->id => [
        'id' => (int) $place->id,
        'name' => $place->name,
        'address' => $place->location?->address?->full_address ?: $place->raw_address,
        'street' => $place->location?->address?->street,
        'metro_stations' => ($place->location?->metroStations ?? collect())
            ->sortBy(fn ($station) => $station->pivot?->distance_meters ?? PHP_INT_MAX)
            ->pluck('name')->values()->all(),
        'latitude' => $place->location?->address?->latitude,
        'longitude' => $place->location?->address?->longitude,
    ]])->all();
    $quickInitialVenue = $quickVenues->firstWhere('id', $quickSelectedVenue);
@endphp
<dialog class="mskba-modal quick-event-dialog {{ $quickApp ? 'quick-event-dialog--app' : 'quick-event-dialog--dark' }}"
    data-quick-event-dialog data-authenticated="{{ auth()->check() ? '1' : '0' }}"
    data-venue-map-id="quick-event-venue-map"
    data-initial-court-id="{{ $quickSelectedCourt }}"
    data-courts='@json($quickCourtChoices)'
    data-venue-meta='@json($quickVenueMeta, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
    aria-labelledby="quick-event-title">
    <header class="mskba-modal__header quick-event-dialog__heading">
        <div><h2 id="quick-event-title">Создать мероприятие</h2></div>
        <button type="button" class="icon-button quick-event-dialog__close" data-quick-event-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12"/><path d="M6 6l12 12"/></svg></button>
    </header>
    <form method="POST" action="{{ route('events.drafts.store') }}" data-quick-event-form novalidate>
        @csrf
        <input type="hidden" name="event_request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="venue_court_id" data-quick-court value="{{ $quickSelectedCourt ?: '' }}">
        <section class="mskba-modal__body quick-event-dialog__body mskba-scroll">
            <label class="field-group quick-event-dialog__field"><span>Название</span>
                <input type="text" name="title" maxlength="150" minlength="2" required value="Игра" data-quick-title>
            </label>
            <label class="field-group quick-event-dialog__field"><span>Тип мероприятия</span>
                <span class="select-control"><select name="type" required data-quick-type>
                    @foreach(\App\Modules\Event\Domain\Enums\EventTypeEnum::creatable() as $kind)
                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                    @endforeach
                </select><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#chevron-down"/></svg></span>
            </label>
            @include('components.event-predictive-venue-field', ['venueSelectorId'=>'quick-event-venue','venueSelectorSelected'=>$quickInitialVenue,'venueSelectorSelectedId'=>$quickSelectedVenue])
            <div data-draft-schedule-fields data-draft-timezone="{{ config('app.timezone','Europe/Moscow') }}">
                @include('components.event-preliminary-datetime', ['dateTimeId'=>'quick','dateTimeValue'=>'','dateTimeQuick'=>false,'dateTimePublishRequired'=>false])
            </div>
            <p class="quick-event-dialog__hint">Остальные данные можно заполнить на странице мероприятия перед публикацией.</p>
            <p data-quick-feedback role="alert" hidden></p>
        </section>
        <footer class="mskba-modal__footer quick-event-dialog__actions">
            <button type="submit" class="{{ $quickPrimary }}" data-quick-submit>Создать мероприятие</button>
        </footer>
    </form>
</dialog>
@include('components.event-venue-map-dialog', ['venueMapId'=>'quick-event-venue-map'])
<dialog class="mskba-modal quick-event-auth {{ $quickApp ? 'quick-event-auth--app' : 'quick-event-auth--dark' }}" data-quick-auth-info aria-labelledby="quick-event-auth-title">
    <header class="mskba-modal__header quick-event-dialog__heading"><h2 id="quick-event-auth-title">Нужна авторизация</h2>
        <button type="button" class="icon-button quick-event-dialog__close" data-quick-auth-close aria-label="Закрыть"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6l-12 12"/><path d="M6 6l12 12"/></svg></button></header>
    <div class="mskba-modal__body quick-event-auth__content mskba-scroll">
        <p>Чтобы создать мероприятие, необходимо войти или зарегистрироваться. Введённые данные сохранятся. После входа мы создадим и откроем черновик.</p>
    </div>
    <footer class="mskba-modal__footer quick-event-dialog__actions">
        <button type="button" class="{{ $quickSecondary }}" data-quick-auth-close>Позже</button>
        <button type="button" class="{{ $quickPrimary }}" data-quick-auth-login>Войти</button>
    </footer>
</dialog>

@include('components.event-quick-create-styles')
