@if(!($ownerInbox ?? false) && app(\App\Modules\VenueBooking\Application\Services\ExternalRentalClaimHandover::class)->allowed(auth()->user()))
    <p><a href="{{ route('account.external-rental-claims.moderation') }}">Распределение внешних заявок</a></p>
@endif
@if(!($ownerInbox ?? false) && !empty($projection['external_claims']['data']))
    @php
        $external = $projection['external_claims'];
        $appTheme = app(\App\Presentation\Theming\ThemeResolver::class)->active() === 'mskba_app';
        $button = $appTheme ? 'button secondary' : 'btn btn--secondary';
    @endphp
    <section aria-label="Внешняя аренда" style="display:grid;gap:12px;margin-block:16px">
        <h2>Внешняя аренда</h2>
        @if(session('error'))<p role="alert">{{ session('error') }}</p>@endif
        @foreach($external['data'] as $row)
            <article class="{{ $appTheme ? 'panel app-rental-inbox__entry' : 'card' }}" style="padding:16px">
                <div class="app-rental-inbox__entry-head">
                    <h3>{{ $row['venue'] ?? 'Площадка' }}</h3>
                    <span class="app-rental-inbox__status" data-status="{{ $row['status'] }}">{{ $row['status_label'] }}</span>
                </div>
                <p>{{ $row['court'] }} · {{ \Carbon\CarbonImmutable::parse($row['starts_at'])->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }}–{{ \Carbon\CarbonImmutable::parse($row['ends_at'])->setTimezone(config('app.timezone'))->format('H:i') }}</p>
                @if($row['source_check_label'] ?? null)<p class="muted">{{ $row['source_check_label'] }}</p>@endif
                <div class="app-rental-inbox__entry-bottom" style="display:flex;gap:8px;flex-wrap:wrap">
                    <a class="{{ $button }}" href="{{ $row['conversation_url'] }}">К заявке и переписке</a>
                    @if($row['event_url'])
                        <a class="{{ $button }}" href="{{ $row['event_url'] }}">К мероприятию</a>
                    @else
                        @if($row['planned_event_url'] ?? null)
                            <a class="{{ $button }}" href="{{ $row['planned_event_url'] }}">К черновику (предварительная связь)</a>
                        @endif
                        @if($row['link_url'])
                        <a class="{{ $button }}" href="{{ $row['link_url'] }}">{{ ($row['planned_event_url'] ?? null) ? 'Изменить связь' : 'Связать с мероприятием' }}</a>
                        @endif
                    @endif
                </div>
            </article>
        @endforeach
        @if($external['meta']['last_page'] > 1)
            <nav aria-label="Страницы внешних аренд" style="display:flex;gap:8px;flex-wrap:wrap">
                @if($external['meta']['current_page'] > 1)
                    <a class="{{ $button }}" href="{{ request()->fullUrlWithQuery(['external_page' => $external['meta']['current_page'] - 1]) }}">Назад</a>
                @endif
                <span>{{ $external['meta']['current_page'] }} / {{ $external['meta']['last_page'] }}</span>
                @if($external['meta']['current_page'] < $external['meta']['last_page'])
                    <a class="{{ $button }}" href="{{ request()->fullUrlWithQuery(['external_page' => $external['meta']['current_page'] + 1]) }}">Далее</a>
                @endif
            </nav>
        @endif
    </section>
@endif
