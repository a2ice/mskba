@if($active && $canOffer && $canWrite && !$isCustomer && config('features.venue_rental.conversations'))
<details id="rental-information-compose" class="app-rental-invoice-card rental-information-compose">
    <summary><strong>Отправить информацию по аренде</strong></summary>
    <p>Сначала определите занятость и стоимость в расписании. Карточка не создаёт бронь и не удерживает время.</p>
    <form method="POST" action="{{ route('account.venue-pre-requests.information', $pre) }}" class="app-rental-pricing__form">
        @csrf
        <input type="hidden" name="client_id" value="{{ old('client_id', (string) \Illuminate\Support\Str::uuid()) }}">
        <label class="field-group form-label d-block">Результат
            <select class="form-select" name="outcome" required>
                <option value="available" @selected(old('outcome') === 'available')>Свободно</option>
                <option value="booked" @selected(old('outcome') === 'booked')>Занято</option>
                <option value="unknown" @selected(old('outcome') === 'unknown')>Требуется уточнение</option>
            </select>
        </label>
        <label class="field-group form-label d-block">Комментарий<textarea class="form-control" name="comment" rows="3" maxlength="2000">{{ old('comment') }}</textarea></label>
        <fieldset>
            <legend>Альтернативы при занятости или неопределённости</legend>
            <p>До трёх вариантов той же длительности, в этом или другом зале площадки. Время в часовом поясе {{ $timezone }}. Оставьте пустыми, если вариантов нет.</p>
            @php
                $alternativeCourts = $pre->venue->courts()->published()->get()->filter(function ($target) use ($pre) {
                $candidate = clone $pre;
                $candidate->forceFill(['venue_court_id' => $target->id])->setRelation('court', $target);
                $access = app(\App\Modules\VenueBooking\Application\Services\VenueRentalPreRequests::class);
                return $access->can(auth()->user(), $candidate, 'offer') && $access->can(auth()->user(), $candidate, 'write');
                });
            @endphp
            @for($i = 0; $i < 3; $i++)
                <label class="field-group form-label d-block">Зал варианта {{ $i + 1 }}
                    <select class="form-select" name="alternative_court_ids[]">
                        @foreach($alternativeCourts as $alternativeCourt)
                            <option value="{{ $alternativeCourt->id }}" @selected((int) old('alternative_court_ids.'.$i, $pre->venue_court_id) === (int) $alternativeCourt->id)>{{ $alternativeCourt->publicName() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field-group form-label d-block">Начало варианта {{ $i + 1 }}
                    <input class="form-control" type="datetime-local" name="alternatives[]" value="{{ old('alternatives.'.$i) }}">
                </label>
            @endfor
        </fieldset>
        <button type="submit" class="button primary btn btn--primary btn--sm">Отправить информацию</button>
    </form>
</details>
@endif
