@php
    $quickApp = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $quickPrimary = $quickApp ? 'button primary' : 'btn btn--primary';
    $quickSecondary = $quickApp ? 'button secondary' : 'btn btn--secondary';
    $draftEditor = app(\App\Modules\Event\Application\Services\EventDraftEditor::class);
    $savedSections = $event->draft_applied_sections ?? [];
    $venues = \App\Modules\Venue\Domain\Models\Venue::query()->where('status','confirmed')->where('is_published',true)
        ->with(['courts','schedule','location.address','location.metroStations'])->orderBy('name')->get();
    $venueMeta = $venues->mapWithKeys(fn ($place) => [(string)$place->id => [
        'id'=>$place->id,'name'=>$place->name,'address'=>$place->location?->address?->full_address ?: $place->raw_address,
        'metro_stations'=>($place->location?->metroStations ?? collect())->pluck('name')->values()->all(),
        'latitude'=>$place->location?->address?->latitude,'longitude'=>$place->location?->address?->longitude,
    ]]);
    $courts = $venues->mapWithKeys(fn($place)=>[(string)$place->id=>$place->courts->map(fn($court)=>['id'=>$court->id,'name'=>$court->name])->values()]);
    $rentalPolicies = \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::query()->whereIn('venue_id',$venues->modelKeys())->where('active_marker',true)->get()->keyBy('venue_id');
    $scheduleService = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class);
    $priceVenueIds = $venues->filter(fn($place)=>($policy=$rentalPolicies->get($place->id)) !== null
        && $place->courts->contains(fn($court)=>$scheduleService->bookingEnabled($place,$court,policy:$policy)))->values()->modelKeys();
    $estimate = $event->draft_rental_estimate ?? [];
    $linkedBooking = $event->sourceBooking ?? $event->booking;
    $timezone = $event->venue?->schedule?->timezone ?: config('app.timezone','Europe/Moscow');
    $duration = $event->starts_at && $event->ends_at ? (int)$event->starts_at->diffInMinutes($event->ends_at) : 90;
    $organizerParticipates = $event->participants->contains(fn($p)=>$p->role === \App\Modules\Event\Domain\Enums\EventParticipantRoleEnum::ORGANIZER && $p->status === \App\Modules\Event\Domain\Enums\EventParticipantStatusEnum::CONFIRMED);
@endphp
@include('components.event-draft-panel-styles')
@include('components.event-quick-create-styles')
<section class="container app-account-section__inner" style="padding-block:24px">
    <header class="app-account-section__heading">
        <p><a href="{{ route('events.drafts.index') }}">← Мои черновики</a></p>
        <h1>{{ $event->title }}</h1>
        <p class="notice">Это черновик. Заполните необходимые данные, чтобы опубликовать мероприятие.</p>
    </header>
    @if(session('status') || session('error'))<p role="status">{{ session('error') ?: session('status') }}</p>@endif
    <form class="event-draft-panels {{ $quickApp ? 'quick-event-dialog--app' : 'quick-event-dialog--dark' }}" data-draft-editor data-event-draft-venue-root
        @if($quickApp) data-app-draft @endif novalidate
        data-save-url="{{ route('events.drafts.save', ['event'=>$event->routeIdentifier(),'section'=>'__SECTION__']) }}"
        data-publish-url="{{ route('events.drafts.publish',$event->routeIdentifier()) }}"
        data-price-venues='@json($priceVenueIds)' data-has-booking="{{ $linkedBooking ? '1' : '0' }}"
        data-version="{{ $event->participation_confirmation_version }}"
        data-quote-url="{{ route('events.booking.quote',$event->routeIdentifier()) }}"
        data-price-preview-url="{{ route('venues.show', '__VENUE__-preview') }}"
        data-courts='@json($courts, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
        data-venue-meta='@json($venueMeta, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
        data-venue-map-id="draft-event-venue-map">
        @csrf
        <x-event-draft-panel key="base" title="Основное" :summary="$draftEditor->summary($event,'base')" :open="true" :saved="in_array('base',$savedSections)">
            <div class="field-group"><label for="draft-title">Название</label><input id="draft-title" class="form-control" name="title" required minlength="2" maxlength="150" value="{{ $event->title }}"></div>
            <div class="field-group"><label for="draft-type">Тип мероприятия</label><span class="select-control"><select id="draft-type" name="type" required class="form-control">
                @foreach(\App\Modules\Event\Domain\Enums\EventTypeEnum::creatable() as $type)<option value="{{ $type->value }}" @selected($event->type === $type)>{{ $type->label() }}</option>@endforeach
                </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            <div class="field-group"><label for="draft-description">Описание (необязательно)</label><textarea class="form-control" id="draft-description" name="description" rows="3" maxlength="5000">{{ $event->description }}</textarea></div>
        </x-event-draft-panel>
        <x-event-draft-panel key="schedule" title="Место и время" :summary="$draftEditor->summary($event,'schedule')" :saved="in_array('schedule',$savedSections)">
            @include('components.event-predictive-venue-field',['venueSelectorId'=>'draft-event-venue','venueSelectorSelected'=>$event->venue,'venueSelectorSelectedId'=>$event->venue_id,'venuePublishRequired'=>true])
            <div class="field-group" data-draft-court-field @if(!$event->venue_id) hidden @endif><label for="draft-court">Зал или корт</label>
                <span class="select-control"><select class="form-control" id="draft-court" name="venue_court_id" data-selected="{{ $event->venue_court_id }}"><option value="">Любой зал</option></select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            <div class="form-row">
                <div class="field-group"><label for="draft-date">Дата и время</label><input class="form-control" id="draft-date" name="starts_at" type="datetime-local" data-publish-required value="{{ $event->starts_at?->setTimezone($timezone)->format('Y-m-d\TH:i') }}"></div>
                <div class="field-group"><label for="draft-duration">Продолжительность</label><span class="select-control"><select class="form-control" id="draft-duration" name="duration_minutes" required>
                    @foreach(collect(range(30,480,30))->push($duration)->unique()->sort()->values() as $minutes)<option value="{{ $minutes }}" @selected($minutes===$duration)>{{ $minutes }} мин.</option>@endforeach
                    </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            </div>
            @include('components.event-time-comment-fields',['timeCommentEvent'=>$event])
        </x-event-draft-panel>
        <x-event-draft-panel key="participants" title="Участники" :summary="$draftEditor->summary($event,'participants')" :saved="in_array('participants',$savedSections)">
            <div class="field-group"><label for="draft-capacity">Максимальное число участников</label><input class="form-control" id="draft-capacity" type="number" name="max_participants" min="2" max="500" value="{{ $event->max_participants }}" placeholder="Без ограничения"></div>
            <input type="hidden" name="organizer_participates" value="0">
            <label class="check-label"><input type="checkbox" name="organizer_participates" value="1" @checked($organizerParticipates)><span>Я участвую в мероприятии</span></label>
        </x-event-draft-panel>
        <x-event-draft-panel key="pricing" title="Стоимость" :summary="$draftEditor->summary($event,'pricing')" :saved="in_array('pricing',$savedSections)">
            @include('components.event-participation-pricing-fields',['pricingEvent'=>$event,'eventRentalPriceLink'=>true])
        </x-event-draft-panel>
        <x-event-draft-panel key="rental" title="Аренда" :summary="$draftEditor->summary($event,'rental')" :saved="in_array('rental',$savedSections)">
            @if($linkedBooking)
                <p>Статус аренды: {{ $linkedBooking->status->label() }}. Для изменения места и времени сначала отмените или измените связанную аренду.</p>
                @if($event->sourceBooking)<a class="{{ $quickSecondary }}" href="{{ route('account.venue-bookings.show',$event->sourceBooking) }}">К заявке на аренду</a>@endif
            @elseif(config('features.venue_rental.rental_flow') && config('features.venue_rental.booking_events'))
                <a class="{{ $quickSecondary }}" href="{{ route('events.booking.link',$event->routeIdentifier()) }}">Привязать существующее бронирование</a>
                <p class="muted">Перед переходом примените изменения в остальных плашках.</p>
            @endif
            <p class="muted" data-draft-rental-description>Просмотр цен и выбор интервалов не создают бронь или заявку.</p>
            <button type="button" class="{{ $quickSecondary }}" data-draft-rental-preview data-draft-error-field="estimated_rental_minor" hidden>Посмотреть цены и расписание</button>
            @foreach(['estimated_rental_minor'=>'minor','estimate_venue_id'=>'venue_id','estimate_court_id'=>'court_id','estimate_starts_at'=>'starts_at','estimate_duration_minutes'=>'duration_minutes'] as $name=>$key)
                <input type="hidden" name="{{ $name }}" value="{{ $estimate[$key] ?? '' }}">
            @endforeach
            <p role="status" data-draft-rental-result @if(!isset($estimate['minor'])) hidden @endif>@if(isset($estimate['minor'])) Ориентировочная стоимость: {{ number_format($estimate['minor']/100,2,',',' ') }} руб. @endif</p>
            <p class="muted" data-draft-rental-request-hint hidden>Примените место и время. Расчёт и подтверждение заявки откроются в новой вкладке, чтобы не потерять несохранённые данные черновика.</p>
            <button type="button" class="{{ $quickSecondary }}" data-draft-rental-request hidden>Оформить заявку на аренду</button>
            <p class="error" role="alert" data-draft-rental-error hidden></p>
        </x-event-draft-panel>
        <x-event-draft-panel key="settings" title="Настройки" :summary="$draftEditor->summary($event,'settings')" :saved="in_array('settings',$savedSections)">
            <div class="field-group"><label for="draft-visibility">Видимость</label><span class="select-control"><select id="draft-visibility" class="form-control" name="visibility" required>
                @foreach(\App\Modules\Event\Domain\Enums\EventVisibilityEnum::cases() as $visibility)<option value="{{ $visibility->value }}" @selected(($event->draft_visibility ?? \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC) === $visibility)>{{ $visibility->label() }}</option>@endforeach
                </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            @include('components.event-feedback-fields',['feedbackEvent'=>$event])
            @include('components.event-social-publication-fields',['socialEvent'=>$event])
        </x-event-draft-panel>
        <footer class="panel event-draft-panels__footer" data-draft-footer>
            <div><span class="muted">Черновик мероприятия</span><p class="error" data-draft-global-error role="alert" hidden></p></div>
            <button type="button" class="{{ $quickPrimary }}" data-draft-publish>Опубликовать</button>
        </footer>
    </form>
</section>
@include('components.event-venue-map-dialog',['venueMapId'=>'draft-event-venue-map'])
