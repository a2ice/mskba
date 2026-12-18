@php
    $title = 'Расчёт аренды · '.$venue->name;
    $requestOnly = ($inquiryOnly ?? false) || $venue->occupancy_requires_confirmation;
@endphp

@extends('theme::layouts.app', ['title' => $title])

@section('content')
    <section class="first-screen"><div class="inner">
        @include('theme::partials.breadcrumbs')
        <h1 class="section-title mb-4">{{ $title }}</h1>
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
        @if(isset($error))<div class="alert alert-danger">{{ $error['message'] }}</div>@endif
        @if(session('error'))<div class="alert alert-danger" role="alert">{{ session('error') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if(($inquiryOnly ?? false) && !auth()->check())
        @include('partials.venues.rental-inquiry-guest')
    @else
        <div class="card mb-4"><div class="card-body">
            <p>Расчёт выполняется по версии условий №{{ $policy->version }}. Он не резервирует зал.</p>
            <form method="POST" action="{{ route('venues.rental.quote', $venue) }}" data-venue-rental-court-form>
                @csrf
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="venue-rental-court">Зал</label>
                        @if(($courts ?? collect())->count() > 1)
                            <select id="venue-rental-court" class="form-select" name="venue_court_id" required data-venue-rental-court>
                                @foreach($courts as $courtOption)
                                    <option
                                        value="{{ $courtOption->id }}"
                                        data-allows-whole="{{ $courtOption->allows_whole ? '1' : '0' }}"
                                        data-allows-halves="{{ ($courtOption->supports_halves && $courtOption->allows_halves) ? '1' : '0' }}"
                                        data-min-duration="{{ $courtOption->minimum_duration_minutes ?? $policy->minimum_duration_minutes }}"
                                        data-max-duration="{{ $courtOption->maximum_duration_minutes ?? $policy->maximum_duration_minutes }}"
                                        data-time-step="{{ $courtOption->time_step_minutes ?? $policy->time_step_minutes }}"
                                        @selected((int) old('venue_court_id', $court->id) === (int) $courtOption->id)
                                    >{{ $courtOption->name }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="hidden" name="venue_court_id" value="{{ $court->id }}">
                            <div class="form-control" aria-readonly="true">{{ $court->name }}</div>
                        @endif
                    </div>
                    <div class="col-md-4"><label class="form-label">Начало</label><input class="form-control" type="datetime-local" name="starts_at" required data-venue-rental-start step="{{ ($court->time_step_minutes ?? $policy->time_step_minutes) * 60 }}" value="{{ old('starts_at', isset($submitted['starts_at']) ? \Carbon\CarbonImmutable::parse($submitted['starts_at'], $venue->schedule()->value('timezone') ?: config('app.timezone'))->setTimezone($venue->schedule()->value('timezone') ?: config('app.timezone'))->format('Y-m-d\TH:i') : '') }}"></div>
                    <div class="col-md-2"><label class="form-label">Длительность, мин</label><input class="form-control" type="number" name="duration_minutes" data-venue-rental-duration required min="{{ $court->minimum_duration_minutes ?? $policy->minimum_duration_minutes }}" max="{{ $court->maximum_duration_minutes ?? $policy->maximum_duration_minutes }}" step="{{ $court->time_step_minutes ?? $policy->time_step_minutes }}" value="{{ old('duration_minutes', $submitted['duration_minutes'] ?? $court->minimum_duration_minutes ?? $policy->minimum_duration_minutes) }}"></div>
                    <div class="col-md-2">
                        <label class="form-label" for="venue-rental-scope">Область</label>
                        <select id="venue-rental-scope" class="form-select" name="scope" data-venue-rental-scope>
                            <option value="whole" data-scope-whole @selected(old('scope', $submitted['scope'] ?? 'whole') === 'whole') @if(!$court->allows_whole) hidden disabled @endif>Весь зал</option>
                            <option value="half_a" data-scope-half @selected(old('scope', $submitted['scope'] ?? 'whole') === 'half_a') @if(!($court->supports_halves && $court->allows_halves)) hidden disabled @endif>Половина A</option>
                            <option value="half_b" data-scope-half @selected(old('scope', $submitted['scope'] ?? 'whole') === 'half_b') @if(!($court->supports_halves && $court->allows_halves)) hidden disabled @endif>Половина B</option>
                        </select>
                    </div>
                </div>
                <div class="text-muted small mt-2" data-venue-rental-scope-empty hidden>Для выбранного зала аренда сейчас отключена.</div>
                @if(config('features.venue_rental.special_terms'))
                    <label class="form-label">Промокод <input class="form-control" name="coupon_code" maxlength="32" value="{{ old('coupon_code', $submitted['coupon_code'] ?? '') }}"></label>
                @endif
                @if(!$requestOnly || !auth()->check())
                     <button class="btn btn--primary btn--sm mt-3" type="submit" data-venue-rental-submit>{{ $requestOnly ? 'Уточнить аренду' : 'Рассчитать' }}</button>
                 @endif
                @auth
                    <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
                    <label class="form-label">Комментарий к уточнению аренды (необязательно)<textarea class="form-control" name="note" maxlength="4000" rows="2">{{ old('note') }}</textarea></label>
                    <button class="{{ $requestOnly ? 'btn btn--primary btn--sm' : 'btn btn--secondary btn--sm' }}" type="submit" formaction="{{ route('venues.pre-requests.store', $venue) }}">Уточнить аренду</button>
                    <p>Уточнение аренды открывает переписку по выбранному времени. Время не резервируется, оплата не требуется.</p>
                @else
                    <a class="btn btn--secondary btn--sm" href="{{ route('login') }}">Уточнить аренду · войти</a>
                @endauth
            </form>
        </div></div>

    @endif
    @include('partials.venues.public-manager-contacts')

        @if($quote && !$requestOnly)
            <div class="card"><div class="card-body">
                <h2 class="h4">Итог предложения</h2>
                <p><strong>{{ $court->name }}</strong></p>
                @if($quote->personalDiscount)
                    <p><del>{{ number_format($quote->personalDiscount['original_amount_minor'] / 100, 2, ',', ' ') }} {{ $quote->currency }}</del>
                    <span title="{{ $quote->personalDiscount['reason'] }}" tabindex="0">{{ $quote->personalDiscount['title'] }}</span></p>
                @endif
                <p><strong>Итого: {{ number_format($quote->amountMinor / 100, 2, ',', ' ') }} {{ app(\App\Modules\VenueBooking\Application\Services\MinorAmountParser::class)->currencyLabel($quote->currency) }}</strong></p>
                <p>{{ \App\Support\PublicDate::label($quote->startsAt->setTimezone($venue->schedule?->timezone ?? config('app.timezone')), ' H:i') }}–{{ $quote->endsAt->setTimezone($venue->schedule?->timezone ?? config('app.timezone'))->format('H:i') }}</p>
                <p>Hold: {{ $quote->holdDurationMinutes }} мин. Quote действует до {{ \App\Support\PublicDate::label($quote->validUntil, ' H:i') }} UTC.</p>
                <p class="text-muted">Идентификатор: {{ $quote->publicId }}. При отправке заявки сервер повторно проверит этот snapshot.</p>
                @auth
                    <div class="venue-management-actions">
                        <form method="POST" action="{{ route('account.venue-bookings.store') }}">
                            @csrf
                            <input type="hidden" name="quote_id" value="{{ $quote->publicId }}">
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <button class="btn btn--primary btn--sm" type="submit">Отправить заявку</button>
                        </form>
                        @if(config('features.venue_rental.coordination'))
                            <form method="POST" action="{{ route('venue-rental-coordinations.store') }}">
                                @csrf
                                <input type="hidden" name="venue_id" value="{{ $venue->id }}">
                                <input type="hidden" name="venue_court_id" value="{{ $court->id }}">
                                <input type="hidden" name="starts_at" value="{{ $quote->startsAt->setTimezone($venue->schedule?->timezone ?? config('app.timezone'))->format('Y-m-d\TH:i') }}">
                                <input type="hidden" name="duration_minutes" value="{{ $quote->startsAt->diffInMinutes($quote->endsAt) }}">
                                <input type="hidden" name="scope" value="{{ $quote->scope->value }}">
                                <input type="hidden" name="participants_visibility" value="participants">
                                <label class="form-label" for="coordination-title">Название сбора</label>
                                <input class="form-control mb-2" id="coordination-title" name="title" maxlength="150" required value="{{ old('title', 'Ищем участников для аренды '.$venue->name.' · '.$court->name) }}">
                                <button class="btn btn--secondary btn--sm" type="submit">Собрать участников</button>
                            </form>
                        @endif
                    </div>
                @else
                    <p><a href="{{ route('login') }}">Войдите</a>, чтобы отправить заявку.</p>
                @endauth
            </div></div>
        @endif
    </div></section>

    <script>
    (() => {
        const form = document.querySelector('[data-venue-rental-court-form]');
        const courtSelect = form?.querySelector('[data-venue-rental-court]');
        const scopeSelect = form?.querySelector('[data-venue-rental-scope]');
        if (!form || !scopeSelect) return;

        const syncScopes = () => {
            const selected = courtSelect?.selectedOptions?.[0];
            const minDuration = Number(selected?.dataset.minDuration ?? {{ (int) ($court->minimum_duration_minutes ?? $policy->minimum_duration_minutes) }});
            const maxDuration = Number(selected?.dataset.maxDuration ?? {{ (int) ($court->maximum_duration_minutes ?? $policy->maximum_duration_minutes) }});
            const timeStep = Number(selected?.dataset.timeStep ?? {{ (int) ($court->time_step_minutes ?? $policy->time_step_minutes) }});
            const duration = form.querySelector('[data-venue-rental-duration]');
            const start = form.querySelector('[data-venue-rental-start]');
            if (duration) {
                duration.min = String(minDuration);
                duration.max = String(maxDuration);
                duration.step = String(timeStep);
                const value = Number(duration.value);
                if (!value || value < minDuration || value > maxDuration || value % timeStep !== 0) {
                    duration.value = String(minDuration);
                }
            }
            if (start) start.step = String(timeStep * 60);
            const allowsWhole = selected ? selected.dataset.allowsWhole === '1' : {{ ($court->allows_whole ? 'true' : 'false') }};
            const allowsHalves = selected ? selected.dataset.allowsHalves === '1' : {{ (($court->supports_halves && $court->allows_halves) ? 'true' : 'false') }};
            const whole = allowsWhole;
            const halves = allowsHalves;

            scopeSelect.querySelectorAll('[data-scope-whole]').forEach((option) => {
                option.hidden = !whole;
                option.disabled = !whole;
            });
            scopeSelect.querySelectorAll('[data-scope-half]').forEach((option) => {
                option.hidden = !halves;
                option.disabled = !halves;
            });

            const firstEnabled = Array.from(scopeSelect.options).find((option) => !option.disabled);
            if (scopeSelect.selectedOptions[0]?.disabled && firstEnabled) scopeSelect.value = firstEnabled.value;
            const unavailable = !firstEnabled;
            const empty = form.querySelector('[data-venue-rental-scope-empty]');
            const submit = form.querySelector('[data-venue-rental-submit]');
            if (empty) empty.hidden = !unavailable;
            if (submit) submit.disabled = unavailable;
        };

        courtSelect?.addEventListener('change', syncScopes);
        syncScopes();
    })();
    </script>
@endsection
