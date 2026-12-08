@php
    $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
    $primary = $appTheme ? 'button primary' : 'btn btn--primary';
    $secondary = $appTheme ? 'button secondary' : 'btn btn--secondary';
    $linker = app(\App\Modules\VenueBooking\Application\Services\LinkExistingEventBooking::class);
    $back = $linkEvent ? route('events.show',$linkEvent->routeIdentifier()) : route('account.venue-bookings.show',$linkBooking);
@endphp
<section class="container app-account-section__inner" style="padding-block:24px">
    <header class="app-account-section__heading">
        <a href="{{ $back }}">← Назад</a>
        <h1>{{ $linkEvent ? 'Привязать существующее бронирование' : 'Привязать существующее мероприятие' }}</h1>
        <p>{{ $linkEvent?->title ?? $linkBooking->venue->name }} · {{ ($linkEvent ?? $linkBooking)->status->label() }}</p>
        <p>Привязка не публикует мероприятие и не подтверждает аренду.</p>
    </header>
    @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
    <div style="display:grid;gap:12px">
        @forelse($candidates as $candidate)
            @php
                $event = $linkEvent ?? $candidate;
                $booking = $linkBooking ?? $candidate;
                $matches = $linker->matches($event,$booking);
                $tz = config('app.timezone');
            @endphp
            <article class="panel {{ $appTheme ? '' : 'card' }}" style="padding:16px">
                <h2>{{ $linkEvent ? $booking->venue->name : $event->title }}</h2>
                <p>{{ $candidate->status->label() }} @if($booking->flow === 'external') · Внешняя аренда @endif</p>
                <p>Аренда: {{ $booking->venue->name }} · {{ $booking->court?->publicName() ?? 'Вся площадка' }} · {{ $booking->starts_at->setTimezone($tz)->format('d.m.Y H:i') }}–{{ $booking->ends_at->setTimezone($tz)->format('H:i') }}</p>
                @unless($matches)
                    <p>Мероприятие: {{ $event->venue?->name ?? 'Место не указано' }} · {{ $event->court?->publicName() ?? 'Зал не указан' }} · {{ $event->starts_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i') ?? 'Время не указано' }}</p>
                @endunless
                @if($matches || $event->isPreparationDraft())
                    <form method="POST" action="{{ $linkEvent ? route('events.booking.attach',$event->routeIdentifier()) : route('account.venue-bookings.event.attach',$booking) }}">
                        @csrf
                        <input type="hidden" name="{{ $linkEvent ? 'booking_id' : 'event_id' }}" value="{{ $candidate->id }}">
                        @unless($matches)
                            <label class="check-label"><input type="checkbox" name="adopt_schedule" value="1" required><span>Перенести место, зал и время аренды в черновик мероприятия</span></label>
                        @endunless
                        <button class="{{ $primary }}" type="submit">Привязать</button>
                    </form>
                @else
                    <p class="muted">Место или время не совпадают. Сначала согласуйте расписание мероприятия.</p>
                    <a class="{{ $secondary }}" href="{{ route('events.show',$event->routeIdentifier()) }}">К мероприятию</a>
                @endif
            </article>
        @empty
            <p>Нет подходящих свободных для привязки записей.</p>
        @endforelse
    </div>
    {{ $candidates->links() }}
    @if($appTheme && $linkEvent && ($canRequestExternalLink ?? false))
        <article class="panel" style="padding:16px">
            <h2>Аренда оформлена напрямую у площадки?</h2>
            <p>Попросите представителя подтвердить существующую внешнюю аренду на это время. Запрос не создаёт новую бронь.</p>
            <form method="POST" action="{{ route('events.booking.request-external-link', $linkEvent->routeIdentifier()) }}">
                @csrf
                <button class="{{ $secondary }}" type="submit">Запросить подтверждение у площадки</button>
            </form>
        </article>
    @endif
</section>
