@php
    $title = 'Аренда · '.$venue->name;
    $requestOnly = ($inquiryOnly ?? false) || $venue->occupancy_requires_confirmation;
    $inquiryFeature = \App\Support\Features\VenueRentalFeature::RENTAL_FLOW;
    $inquiryUser = auth()->user()?->canonical();
    $rentalWriteAvailable = app(\App\Support\Features\FeatureFlags::class)->enabled($inquiryFeature)
        && app(\App\Support\Features\VenueRentalRollout::class)->allows(
            $inquiryFeature, $inquiryUser, (int) $venue->id, null, (string) ($inquiryUser?->id ?? $venue->id), true
        )
        && ! ($inquiryUser && ($inquiryUser->isBlocked() || $inquiryUser->trashed() || $inquiryUser->isAnonymized()));
    $inquiryAvailable = $rentalWriteAvailable;
    $inquiryReady = $inquiryUser && app(\App\Modules\VenueBooking\Presentation\Http\Support\RentalInquiryIntentSession::class)->ready($inquiryUser);
    $formatter = app(\App\Modules\VenueBooking\Application\Services\MinorAmountParser::class);
    $timezone = config('app.timezone');
    $publicCalendar = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class);
    $calendarMaxDates = $courts->mapWithKeys(fn ($option) => [$option->id => $publicCalendar->maximumDisplayDate($venue, $option, $policy)->toDateString()]);
    $calendarMaxDate = $calendarMaxDates->get($court->id) ?? $publicCalendar->maximumDisplayDate($venue, $court, $policy)->toDateString();
    $calendarMaxDatePayload = (object) $calendarMaxDates->all();
    $quoteStartsLocal = $quote?->startsAt->setTimezone($timezone);
    $quoteEndsLocal = $quote?->endsAt->setTimezone($timezone);
    $quoteDuration = $quote ? (int) $quote->startsAt->diffInMinutes($quote->endsAt) : null;
    $submittedStarts = isset($submitted['starts_at'])
        ? \Carbon\CarbonImmutable::parse((string) $submitted['starts_at'], $timezone)
            ->setTimezone($timezone)->format('Y-m-d\TH:i')
        : '';
    $formStarts = old('starts_at', $quoteStartsLocal?->format('Y-m-d\TH:i') ?? $submittedStarts);
    $formDuration = old('duration_minutes', $quoteDuration ?? ($submitted['duration_minutes']
        ?? ($court->minimum_duration_minutes ?? $policy?->minimum_duration_minutes ?? 60)));
    $formScope = old('scope', $quote?->scope->value ?? ($submitted['scope'] ?? 'whole'));
    $formCourt = (int) old('venue_court_id', $submitted['venue_court_id'] ?? $court->id);
@endphp
@extends('theme::layouts.app', ['title' => $title])

@section('content')
<section class="container app-rental-pricing app-rental-pricing__public" data-rental-quote-page
    data-rental-venue-id="{{ $venue->id }}" data-rental-current-court="{{ $court->id }}" data-rental-timezone="{{ $timezone }}"
    data-rental-original-date="{{ $quoteStartsLocal?->toDateString() ?? '' }}"
    aria-labelledby="rental-quote-heading">
    <header class="app-account-overview__intro">
        <h1 id="rental-quote-heading">Аренда зала</h1>
        <p>{{ $venue->name }}</p>
    </header>

    @if(isset($rentalInformationPreview))
        @php
            $historical = $rentalInformationPreview['historical'];
            $current = $rentalInformationPreview['current'];
            $moneyFormatter = app(\App\Modules\VenueBooking\Application\Services\MinorAmountParser::class);
        @endphp
        <section class="panel card card-body mb-3">
            <h2>Актуальные условия аренды</h2>
            <p>Текущая стоимость: <strong>{{ $moneyFormatter->format($current['amount_minor'], $current['currency']) }} {{ $current['currency'] }}</strong></p>
            @if($historical['amount_minor'] !== $current['amount_minor'] || $historical['currency'] !== $current['currency'])
                <p role="status">Стоимость изменилась: ранее {{ $moneyFormatter->format($historical['amount_minor'], $historical['currency']) }} {{ $historical['currency'] }}. Проверьте новые условия.</p>
            @endif
            <p>Интервал не зарезервирован. Продолжите обычный расчёт и подтвердите актуальные условия перед арендой.</p>
        </section>
    @endif
    @foreach(array_filter([$error['message'] ?? null, $errors->first(), session('error')]) as $rentalError)
        <p class="app-rental-pricing__error" role="alert">{{ $rentalError }}</p>
        @if(in_array(trim((string) $rentalError), ['Требуется обновление расписания', 'Необходимо обновить расписание'], true))
            <div class="app-rental-pricing__actions">
                <button class="button secondary" type="button" data-rental-refresh-calendar>Обновить расписание</button>
            </div>
        @endif
    @endforeach

    @if(($inquiryOnly ?? false) && !auth()->check() && $inquiryAvailable)
        @include('partials.venues.rental-inquiry-guest')
    @else
    <section class="panel app-rental-pricing__panel" aria-labelledby="rental-quote-form-heading">
        <h2 id="rental-quote-form-heading">Параметры аренды</h2>
        <form method="POST" action="{{ route('venues.rental.quote', $venue->id) }}"
            class="app-rental-pricing__form" data-venue-rental-form>
            @csrf
            <div class="app-rental-pricing__grid">
                <label class="field-group app-rental-pricing__field" for="rental-court">
                    <span>Зал</span>
                    <span class="app-rental-pricing__select-wrap">
                        <select id="rental-court" name="venue_court_id" required
                            class="app-rental-pricing__select" data-rental-court>
                            @foreach($courts as $option)
                                <option value="{{ $option->id }}" @selected($formCourt === (int) $option->id)
                                    data-min="{{ $option->minimum_duration_minutes ?? $policy?->minimum_duration_minutes ?? 60 }}"
                                    data-max="{{ $option->maximum_duration_minutes ?? $policy?->maximum_duration_minutes ?? 480 }}"
                                    data-step="{{ $option->time_step_minutes ?? $policy?->time_step_minutes ?? 30 }}"
                                    data-calendar-max-date="{{ $calendarMaxDates->get($option->id) }}"
                                    data-whole="{{ $option->allows_whole ? 1 : 0 }}"
                                    data-halves="{{ $option->supports_halves && $option->allows_halves ? 1 : 0 }}">
                                    {{ $option->publicName() }}
                                </option>
                            @endforeach
                        </select>
                    </span>
                </label>
                <label class="field-group app-rental-pricing__field" for="rental-starts">
                    <span>Начало</span>
                    <input id="rental-starts" name="starts_at" type="datetime-local" required data-rental-starts
                        step="{{ (int) ($court->time_step_minutes ?? $policy?->time_step_minutes ?? 30) * 60 }}"
                        value="{{ $formStarts }}">
                </label>
                <label class="field-group app-rental-pricing__field" for="rental-duration">
                    <span>Длительность, мин</span>
                    <input id="rental-duration" name="duration_minutes" type="number" required data-rental-duration
                        min="{{ $court->minimum_duration_minutes ?? $policy?->minimum_duration_minutes ?? 60 }}"
                        max="{{ $court->maximum_duration_minutes ?? $policy?->maximum_duration_minutes ?? 480 }}"
                        step="{{ $court->time_step_minutes ?? $policy?->time_step_minutes ?? 30 }}"
                        value="{{ $formDuration }}">
                </label>
                <label class="field-group app-rental-pricing__field" for="rental-scope">
                    <span>Область аренды</span>
                    <span class="app-rental-pricing__select-wrap">
                        <select id="rental-scope" name="scope" required class="app-rental-pricing__select" data-rental-scope>
                            <option value="whole" data-scope="whole" @selected($formScope === 'whole')
                                @if(!$court->allows_whole) disabled hidden @endif>Весь зал</option>
                            <option value="half_a" data-scope="half" @selected($formScope === 'half_a')
                                @if(!$court->supports_halves || !$court->allows_halves) disabled hidden @endif>Половина А</option>
                            <option value="half_b" data-scope="half" @selected($formScope === 'half_b')
                                @if(!$court->supports_halves || !$court->allows_halves) disabled hidden @endif>Половина Б</option>
                        </select>
                    </span>
                </label>
            </div>
            <div data-rental-inline-calendar data-inquiry-available="{{ $inquiryAvailable ? 1 : 0 }}" hidden
                data-day-url="{{ route('venues.schedule.day', $venue->id) }}"
                data-timezone="{{ $timezone }}"
                data-from="{{ \Carbon\CarbonImmutable::now(config('app.timezone'))->toDateString() }}"
                data-to="{{ $calendarMaxDate }}">
                <label class="field-group">Дата расписания
                    <input type="date" data-quote-calendar-date disabled
                        min="{{ \Carbon\CarbonImmutable::now(config('app.timezone'))->toDateString() }}"
                        max="{{ $calendarMaxDate }}">
                </label>
                <div data-quote-calendar-host></div>
                <p data-quote-calendar-status role="status" aria-live="polite"></p>
                <div class="app-rental-pricing__actions">
                    <button class="button secondary" type="button" data-quote-calendar-retry>Обновить расписание</button>
                    <button class="button primary" type="button" data-quote-calendar-apply disabled>Применить выбранное время</button>
                </div>
            </div>
            <p data-rental-calendar-note role="status" hidden></p>
            @if(config('features.venue_rental.special_terms'))
                <label class="field-group">Промокод <input name="coupon_code" maxlength="32" value="{{ old('coupon_code', $submitted['coupon_code'] ?? '') }}"></label>
            @endif
            <div class="app-rental-pricing__actions">
                @if(!$requestOnly && $rentalWriteAvailable)
                    <button class="button primary" type="submit" data-rental-submit>Рассчитать</button>
                @endif
                @if($inquiryAvailable)
                    @auth
                        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
                        <button class="{{ $requestOnly ? 'button primary' : 'button secondary' }}" type="submit" data-rental-inquiry @if($requestOnly) data-rental-submit @endif name="{{ $inquiryReady ? 'inline_inquiry' : 'viewer' }}" value="{{ $inquiryReady ? '1' : 'verify' }}" formaction="{{ route($inquiryReady ? 'venues.pre-requests.store' : 'venues.pre-requests.stage', $venue->id) }}">Уточнить аренду</button>
                    @else
                        <a class="{{ $requestOnly ? 'button primary' : 'button secondary' }}" data-rental-guest-inquiry data-prepare-url="{{ route('venues.pre-requests.prepare', $venue->id) }}" href="{{ route('login') }}">Уточнить аренду</a>
                    @endauth
                @endif
                <button class="button secondary" type="button" data-rental-open-calendar>Выбрать время</button>
                <a class="button secondary" href="{{ route('venues.show', $venue->routeIdentifier()) }}">К площадке</a>
            </div>
            @if($inquiryAvailable)
                @auth
                    <label class="field-group">Комментарий к уточнению аренды (необязательно)<textarea name="note" maxlength="4000" rows="2">{{ old('note') }}</textarea></label>
                    <p>Уточнение аренды открывает переписку по выбранному времени. Время не резервируется, оплата не требуется.</p>
                @endauth
            @else
                <p class="muted">Уточнение аренды через портал сейчас недоступно. Проверьте контакты площадки.</p>
            @endif
        </form>
    </section>

    @endif
    @include('partials.venues.public-manager-contacts')

    @if($quote && !$requestOnly)
        <section class="panel app-rental-pricing__panel" aria-labelledby="rental-quote-result-heading"
            data-rental-quote-monitor data-quote-id="{{ $quote->publicId }}"
            data-quote-status-url="{{ route('venues.rental.quote.status', $venue->id) }}"
            data-quote-expiration="{{ $quote->validUntil->toIso8601String() }}">
            <h2 id="rental-quote-result-heading">Стоимость аренды</h2>
            <p class="app-rental-pricing__summary">
                <strong>{{ $court->publicName() }}</strong> ·
                {{ \App\Support\PublicDate::label($quoteStartsLocal, ' H:i') }}–{{ $quoteStartsLocal->isSameDay($quoteEndsLocal)
                    ? $quoteEndsLocal->format('H:i') : \App\Support\PublicDate::label($quoteEndsLocal, ' H:i') }}
            </p>
            <p class="app-rental-pricing__availability-message" data-rental-live-message aria-live="polite" hidden></p>
            <div class="app-rental-pricing__confirm">
                <p class="app-rental-pricing__total">
                    @if($quote->personalDiscount)
                        <del>{{ $formatter->format($quote->personalDiscount['original_amount_minor'], $quote->currency) }} {{ $formatter->currencyLabel($quote->currency) }}</del>
                        <span title="{{ $quote->personalDiscount['reason'] }}" tabindex="0">{{ $quote->personalDiscount['title'] }}</span>
                    @endif
                    Итого: {{ $formatter->format($quote->amountMinor, $quote->currency) }}
                    {{ $formatter->currencyLabel($quote->currency) }}
                </p>
                @auth
                    <form method="POST" action="{{ route('account.venue-bookings.store') }}"
                        data-rental-send-form>
                        @csrf
                        <input type="hidden" name="quote_id" value="{{ $quote->publicId }}">
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <button class="button primary" type="submit" data-rental-send-button>Отправить заявку</button>
                    </form>
                @else
                    <a class="button primary" data-rental-send-button href="{{ route('login') }}">Войти и отправить</a>
                @endauth
            </div>
        </section>
    @endif
</section>

<dialog class="app-venue-overlay app-venue-day-dialog" data-venue-day-dialog
    data-venue-name="{{ $venue->name }}"
    data-court-name="{{ $court->publicName() }}"
    data-studio-timezone="{{ config('app.timezone') }}"
    data-day-url="{{ route('venues.schedule.day', $venue->id) }}"
    data-court-id="{{ $court->id }}"
    data-initial-calendar-court="{{ $court->id }}"
    data-calendar-max-dates='@json($calendarMaxDatePayload, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG)'
    aria-labelledby="app-venue-day-dialog-title">
    <div class="app-venue-overlay__header">
        <h2 id="app-venue-day-dialog-title" data-venue-day-title>{{ $venue->name }}</h2>
        <button type="button" data-venue-overlay-close aria-label="Закрыть">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 5L19 19M19 5L5 19"/></svg>
        </button>
    </div>
    @include('theme::pages.venues.partials.day-calendar')
    <label data-venue-extra-date-label hidden>Перейти к дате <input type="date" data-venue-extra-date></label>
    <p class="app-venue-day-dialog__status" role="status" aria-live="polite"
        data-venue-day-status hidden></p>
    <div class="app-venue-day-dialog__grid" data-venue-day-slots data-schedule-studio="1" aria-label="Интервалы бронирования"></div>
    <form method="POST" action="{{ route('venues.rental.quote', $venue->id) }}"
        class="app-venue-day-dialog__footer" data-venue-day-booking-form
        @if($inquiryAvailable)
            data-pre-request-url="{{ route('venues.pre-requests.store', $venue->id) }}"
            data-pre-request-prepare-url="{{ route('venues.pre-requests.prepare', $venue->id) }}"
            data-pre-request-stage-url="{{ route('venues.pre-requests.stage', $venue->id) }}"
        @endif>
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <input type="hidden" name="venue_court_id" data-venue-day-court>
        <input type="hidden" name="starts_at" data-venue-day-start>
        <input type="hidden" name="duration_minutes" data-venue-day-duration>
        <input type="hidden" name="scope" value="whole">
        <div class="app-venue-day-dialog__selection">
            <strong data-venue-day-summary>Выберите время</strong>
            <span data-venue-day-minimum></span>
        </div>
        <button type="submit" class="button primary" data-venue-day-book disabled>Выбрать это время</button>
    </form>
    @include('partials.venues.schedule-inquiry-drawer')
</dialog>
@include('theme::pages.venues.partials.day-event-dialog')
@auth
    @include('theme::pages.account.partials.direct-message-dialog')
@endauth
@if($quote && !$requestOnly)
    <dialog class="app-venue-overlay app-rental-pricing__conflict-dialog" data-rental-conflict-dialog
        aria-labelledby="rental-conflict-heading">
        <div class="app-venue-overlay__header">
            <h2 id="rental-conflict-heading">Время стало недоступно</h2>
            <button type="button" data-rental-conflict-close aria-label="Закрыть">
                <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M5 5L19 19M19 5L5 19"/></svg>
            </button>
        </div>
        <div class="app-rental-pricing__conflict-body">
            <p data-rental-conflict-message>К сожалению, выбранный интервал уже заняли.</p>
            <button class="button primary" type="button" data-rental-conflict-choose>Выбрать новое время</button>
        </div>
    </dialog>
@endif
@endsection
