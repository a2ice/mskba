<section class="container app-rental-pricing">
    <h1>Уточнение аренды</h1>
    <p>{{ $venue->name }} · {{ $court->publicName() }}</p>
    <p>{{ \Carbon\CarbonImmutable::parse($payload['starts_at'], $venue->schedule()->value('timezone') ?: config('app.timezone'))->format('d.m.Y H:i') }} · {{ $payload['duration_minutes'] }} мин.</p>
    @if($payload['note'])<p><strong>Ваш вопрос:</strong> {{ $payload['note'] }}</p>@endif
    @if(session('error'))<p role="alert">{{ session('error') }}</p>@endif
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @error('code')<p role="alert">{{ $message }}</p>@enderror
    @if($canSend)
        <form method="POST" action="{{ route('venues.pre-requests.complete', [$venue->id, $token]) }}" @if($autoResume && !session('error')) data-rental-inquiry-auto-resume @endif>
            @csrf
            <button type="submit" class="button primary btn btn--primary">Отправить вопрос</button>
        </form>
    @elseif($needsPrivacy)
        <p>Завершите настройку приватности аккаунта. Вопрос сохранён в течение часа.</p>
        <a class="button primary btn btn--primary" href="{{ route('account.privacy.distribution') }}">Продолжить настройку</a>
        <p><a href="{{ route('venues.pre-requests.resume', [$venue->id, $token]) }}">Вернуться к вопросу</a></p>
    @elseif($contextualEmail)
        <p>Подтвердите email {{ $contextualEmail->displayValue() }}. Ваш вопрос сохранён.</p>
        <form method="POST" action="{{ route('venues.pre-requests.registration.code', [$venue->id, $token]) }}">
            @csrf
            <button type="submit" class="button secondary btn btn--secondary">Отправить код на email</button>
        </form>
        <form method="POST" action="{{ route('venues.pre-requests.registration.verify', [$venue->id, $token]) }}">
            @csrf
            <label class="field-group form-label d-block">Код из письма
                <input class="form-control" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
            </label>
            <button type="submit" class="button primary btn btn--primary">Подтвердить и отправить вопрос</button>
        </form>
    @else
        <p>Для отправки подтвердите аккаунт и основной контакт. Вопрос сохранён в течение часа.</p>
        <a class="button primary btn btn--primary" href="{{ route('account.confirmation') }}">Подтвердить аккаунт</a>
        <p><a href="{{ route('venues.pre-requests.resume', [$venue->id, $token]) }}">Вернуться к вопросу после подтверждения</a></p>
    @endif
    <small>Время не резервируется, оплата не требуется.</small>
</section>

@if($canSend && $autoResume && !session('error'))
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelector('form[data-rental-inquiry-auto-resume]')?.requestSubmit();
        }, {once: true});
    </script>
@endif
