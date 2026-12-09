@php
    $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $primary = $appTheme ? 'button primary' : 'btn btn--primary';
@endphp
<section class="container app-account-section__inner" style="padding-block:24px">
    <a href="{{ route('account.venue-bookings.index') }}">← Назад к бронированиям</a>
    <h1>Привязать мероприятие к внешней аренде</h1>
    <p>{{ $claim->venue?->name }} · {{ $claim->court?->publicName() }} · {{ $claim->starts_at->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}–{{ $claim->ends_at->setTimezone(config('app.timezone'))->format('H:i') }}</p>
    <p>Показаны ваши мероприятия с совпадающими местом, залом, временем и вариантом аренды. Привязка не создаёт оплату и не публикует черновик.</p>
    @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
    <div style="display:grid;gap:12px">
        @forelse($events as $event)
            <article class="panel card" style="padding:16px">
                <h2>{{ $event->title }}</h2>
                <p>{{ $event->status->label() }}</p>
                <form method="POST" action="{{ route('events.booking.attach', $event->routeIdentifier()) }}">
                    @csrf
                    <input type="hidden" name="booking_id" value="{{ $booking->id }}">
                    <button class="{{ $primary }}" type="submit">Привязать</button>
                </form>
            </article>
        @empty
            <p>Подходящих мероприятий пока нет. Создайте мероприятие или согласуйте его расписание, затем вернитесь к привязке.</p>
            <a class="{{ $primary }}" href="{{ route('events.index') }}">К мероприятиям</a>
        @endforelse
    </div>
    {{ $events->links() }}
</section>
