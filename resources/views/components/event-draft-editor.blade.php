@php
    $quickApp = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $quickPrimary = $quickApp ? 'button primary' : 'btn btn--primary';
    $quickSecondary = $quickApp ? 'button secondary' : 'btn btn--secondary';
    $draftEditor = app(\App\Modules\Event\Application\Services\EventDraftEditor::class);
    $creating = ! $event->exists;
    $savedSections = $event->draft_applied_sections ?? [];
    $venues = \App\Modules\Venue\Domain\Models\Venue::query()->where('status','confirmed')->where('is_published',true)
        ->with(['courts','schedule','location.address','location.metroStations'])->orderBy('name')->get();
    $venueMeta = $venues->mapWithKeys(fn ($place) => [(string)$place->id => [
        'id'=>$place->id,'name'=>$place->name,'address'=>$place->location?->address?->full_address ?: $place->raw_address,
        'metro_stations'=>($place->location?->metroStations ?? collect())->pluck('name')->values()->all(),
        'latitude'=>$place->location?->address?->latitude,'longitude'=>$place->location?->address?->longitude,
    ]]);
    $courts = $venues->mapWithKeys(fn($place)=>[(string)$place->id=>$place->courts->map(fn($court)=>['id'=>$court->id,'name'=>$court->name])->values()]);
    $priceVenueIds = $venues->filter(fn($place)=>$place->courts->isNotEmpty())->values()->modelKeys();
    $linkedBooking = $event->sourceBooking ?? $event->booking;
    $pendingExternalClaim = app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimEvents::class)->pendingForDraft($event, auth()->user());
    $timezone = config('app.timezone');
    $duration = $event->starts_at && $event->ends_at ? (int)$event->starts_at->diffInMinutes($event->ends_at) : ($event->draft_duration_minutes ?? 90);
    $organizerParticipates = $event->participants->contains(fn($p)=>$p->role === \App\Modules\Event\Domain\Enums\EventParticipantRoleEnum::ORGANIZER && $p->status === \App\Modules\Event\Domain\Enums\EventParticipantStatusEnum::CONFIRMED);
@endphp
@include('components.event-draft-panel-styles')
@include('components.event-quick-create-styles')
<section class="container app-account-section__inner event-draft-page" style="padding-block:24px">
    <header class="app-account-section__heading">
        <p><a href="{{ route('account.my-events') }}">← Мои мероприятия</a></p>
        <h1>{{ $creating ? 'Создать мероприятие' : $event->title }}</h1>
        @if(!$creating && app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)->canIssue($event, auth()->user()))
            <p><a class="button secondary" href="{{ route('events.participation-invitations.index', $event->routeIdentifier()) }}">Персональные приглашения</a></p>
        @endif
        @if($pendingExternalClaim)
            <div class="event-draft-notice" role="status" data-state="info">
                <p><strong>Внешняя аренда на рассмотрении.</strong> {{ $pendingExternalClaim['matches'] ? 'Это предварительная связь, а не подтверждённая бронь.' : 'Расписание изменилось. Автоматическая привязка невозможна без совпадения интервалов.' }} <a href="{{ $pendingExternalClaim['url'] }}">К заявке</a></p>
            </div>
        @endif
        <div class="event-draft-notice" data-draft-notice data-state="info" role="status" aria-live="polite">
            <p data-draft-notice-text>{{ $creating ? 'Заполните данные мероприятия. Можно сохранить черновик или сразу опубликовать.' : 'Это черновик. Заполните необходимые данные, чтобы опубликовать мероприятие.' }}</p>
            <ul data-draft-notice-errors hidden></ul>
        </div>
    </header>
    @if(session('error'))<p role="alert">{{ session('error') }}</p>@else<x-flash-banner />@endif
    <form class="event-draft-panels {{ $quickApp ? 'quick-event-dialog--app' : 'quick-event-dialog--dark' }}" data-draft-editor data-event-draft-venue-root
        @if($quickApp) data-app-draft @endif novalidate
        data-creating="{{ $creating ? '1' : '0' }}"
        @if($creating)
            data-create-url="{{ route('events.drafts.store') }}"
        @else
            data-save-url="{{ route('events.drafts.save', ['event'=>$event->routeIdentifier(),'section'=>'__SECTION__']) }}"
            data-publish-url="{{ route('events.drafts.publish',$event->routeIdentifier()) }}"
            data-check-url="{{ route('events.drafts.check',$event->routeIdentifier()) }}" data-check-on-load="{{ request()->boolean('check') ? '1' : '0' }}"
        @endif
        data-price-venues='@json($priceVenueIds)' data-has-booking="{{ $linkedBooking ? '1' : '0' }}"
        data-version="{{ $event->participation_confirmation_version }}"
        data-price-preview-url="{{ route('venues.show', '__VENUE__-preview') }}"
        data-courts='@json($courts, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
        data-venue-meta='@json($venueMeta, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
        data-venue-map-id="draft-event-venue-map">
        @csrf
        @if($creating)<input type="hidden" name="event_request_id" value="{{ $eventRequestId ?? (string) \Illuminate\Support\Str::uuid() }}">@endif
        @include('components.event-draft-section-nav')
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
            @include('components.event-draft-schedule-fields',['draftStart'=>$event->starts_at?->setTimezone($timezone)->format('Y-m-d\TH:i') ?? $event->draft_date?->format('Y-m-d') ?? '', 'draftDuration'=>$duration])
            <div class="field-group">
                <button type="button" class="quick-event-dialog__venue-map-link" data-draft-schedule-preview hidden>Посмотреть расписание и цены</button>
                <p class="error" role="alert" data-draft-schedule-preview-error hidden></p>
                <p class="muted" role="status" data-draft-schedule-preview-result hidden></p>
            </div>
            @include('components.event-time-comment-fields',['timeCommentEvent'=>$event])
        </x-event-draft-panel>
        <x-event-draft-panel key="participants" title="Участники" :summary="$draftEditor->summary($event,'participants')" :saved="in_array('participants',$savedSections)">
            <div class="field-group"><label for="draft-capacity">Максимальное число участников</label><input class="form-control" id="draft-capacity" type="number" name="max_participants" min="2" max="500" value="{{ $event->max_participants }}" placeholder="Без ограничения"></div>
            <input type="hidden" name="organizer_participates" value="{{ $event->max_participants ? '0' : ($organizerParticipates ? '1' : '0') }}" data-draft-organizer-fallback>
            <label class="check-label" data-draft-organizer-toggle @if(!$event->max_participants) hidden @endif><input type="checkbox" name="organizer_participates" value="1" @checked($organizerParticipates) @disabled(!$event->max_participants)><span>Я участвую в мероприятии</span></label>
        </x-event-draft-panel>
        <x-event-draft-panel key="pricing" title="Стоимость" :summary="$draftEditor->summary($event,'pricing')" :saved="in_array('pricing',$savedSections)">
            @include('components.event-participation-pricing-fields',['pricingEvent'=>$event,'eventRentalPriceLink'=>true,'draftPricing'=>true])
        </x-event-draft-panel>
        <x-event-draft-panel key="settings" title="Настройки" :summary="$draftEditor->summary($event,'settings')" :saved="in_array('settings',$savedSections)">
            <div class="field-group"><label for="draft-visibility">Видимость</label><span class="select-control"><select id="draft-visibility" class="form-control" name="visibility" required>
                @foreach(\App\Modules\Event\Domain\Enums\EventVisibilityEnum::cases() as $visibility)<option value="{{ $visibility->value }}" @selected(($event->draft_visibility ?? \App\Modules\Event\Domain\Enums\EventVisibilityEnum::PUBLIC) === $visibility)>{{ $visibility->label() }}</option>@endforeach
                </select><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#chevron-down"/></svg></span></div>
            @include('components.event-participant-invitation-policy', ['policyEvent' => $event])
            @include('components.event-feedback-fields',['feedbackEvent'=>$event])
            @include('components.event-social-publication-fields',['socialEvent'=>$event])
        </x-event-draft-panel>
        <footer class="panel event-draft-panels__footer" data-draft-footer @if($quickApp) data-app-keyboard-hide @endif>
            <p class="error" data-draft-global-error role="alert" hidden></p>
            <div class="event-draft-footer-actions">
                @if($creating)<button type="button" class="{{ $quickSecondary }}" data-draft-save-all>Сохранить черновик</button>@endif
                <button type="button" class="{{ $quickPrimary }}" data-draft-publish>Опубликовать</button>
            </div>
        </footer>
    </form>
</section>
@include('components.event-venue-map-dialog',['venueMapId'=>'draft-event-venue-map'])
