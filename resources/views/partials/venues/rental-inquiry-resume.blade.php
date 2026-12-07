<section class="container app-rental-pricing">
    <h1>Уточнение аренды</h1>
    <p>{{ $venue->name }} · {{ $court->publicName() }}</p>
    <p>{{ \Carbon\CarbonImmutable::parse($payload['starts_at'], $venue->schedule()->value('timezone') ?: config('app.timezone'))->format('d.m.Y H:i') }} · {{ $payload['duration_minutes'] }} мин.</p>
    @if($payload['note'])<p><strong>Ваш вопрос:</strong> {{ $payload['note'] }}</p>@endif
    @if(session('error'))<p role="alert">{{ session('error') }}</p>@endif
    @if($canSend)
        <form method="POST" action="{{ route('venues.pre-requests.complete', [$venue->id, $token]) }}" @if($autoResume && !session('error')) data-rental-inquiry-auto-resume @endif>
            @csrf
            <button type="submit" class="button primary btn btn--primary">Отправить вопрос</button>
        </form>
    @elseif($needsPrivacy)
        <p>Завершите настройку приватности аккаунта. Вопрос сохранён в течение часа.</p>
        <a class="button primary btn btn--primary" href="{{ route('account.privacy.distribution') }}">Продолжить настройку</a>
        <p><a href="{{ route('venues.pre-requests.resume', [$venue->id, $token]) }}">Вернуться к вопросу</a></p>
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
