<section class="panel card card-body app-rental-pricing__panel">
    <h2>Уточнить аренду</h2>
    <p>{{ $court->publicName() }} · {{ \Carbon\CarbonImmutable::parse($submitted['starts_at'], $timezone ?? config('app.timezone'))->setTimezone($timezone ?? config('app.timezone'))->format('d.m.Y H:i') }} · {{ $submitted['duration_minutes'] }} мин.</p>
    <form method="POST" action="{{ route('venues.pre-requests.stage', $venue->id) }}">
        @csrf
        @foreach(['venue_court_id', 'starts_at', 'duration_minutes', 'scope'] as $key)
            <input type="hidden" name="{{ $key }}" value="{{ $submitted[$key] }}">
        @endforeach
        <label class="field-group form-label d-block">Ваш вопрос<textarea class="form-control" name="note" maxlength="4000" rows="4">{{ old('note') }}</textarea></label>
        <p>Сохраним вопрос и выбранное время. Войдите или зарегистрируйтесь, чтобы получить ответ. Время не резервируется.</p>
        <button class="button primary btn btn--primary" type="submit" name="next" value="register">Представиться и отправить вопрос</button>
        <button class="button secondary btn btn--secondary" type="submit" name="next" value="login">У меня уже есть аккаунт</button>
    </form>
</section>
