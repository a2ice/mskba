@php
    $title = $ownerInbox ? 'Входящие заявки на аренду' : 'Мои бронирования';
    $bookingRows = collect($projection['data'] ?? []);
    $metadata = $projection['meta'] ?? ['current_page' => 1, 'last_page' => 1, 'total' => $bookingRows->count()];
@endphp
@extends('theme::layouts.app', ['title' => $title])

@section('content')
<section class="container app-rental-inbox" aria-labelledby="rental-inbox-heading">
    <header class="app-account-overview__intro">
        <h1 id="rental-inbox-heading">{{ $title }}</h1>
        <p>{{ $ownerInbox ? 'Заявки площадок, доступные вам для рассмотрения.' : 'Ваши заявки на аренду и их актуальные статусы.' }}</p>
    </header>

    <nav class="app-rental-inbox__tabs" aria-label="Заявки на аренду">
        <a class="button secondary" href="{{ route('account.venue-pre-requests.index') }}">Предзаявки</a>
        <a class="button {{ $ownerInbox ? 'primary' : 'secondary' }}"
           @if($ownerInbox) aria-current="page" @endif
           href="{{ route('account.venue-bookings.inbox') }}">Входящие</a>
        <a class="button {{ !$ownerInbox ? 'primary' : 'secondary' }}"
           @if(!$ownerInbox) aria-current="page" @endif
           href="{{ route('account.venue-bookings.index') }}">Мои бронирования</a>
    </nav>

    <form method="GET" action="{{ url()->current() }}" class="personal-note-list-filter panel">
        @foreach(\Illuminate\Support\Arr::except(request()->query(), ['page','external_page','personal_tag_ids']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @elseif(is_array($value)) @foreach($value as $item) @if(is_scalar($item))<input type="hidden" name="{{ $key }}[]" value="{{ $item }}">@endif @endforeach @endif
        @endforeach
        @include('theme::components.personal-tag-filter')
        <button type="submit" class="button primary">Применить</button>
        <a class="button secondary" href="{{ request()->fullUrlWithoutQuery(['personal_tag_ids','page','external_page']) }}">Сбросить теги</a>
    </form>
    @unless($personalTagFilter->active()) @include('account.partials.external-rental-claims-list') @endunless
    <div class="app-rental-inbox__list" aria-live="polite">
        @forelse($bookingRows as $booking)
            @php
                $startsAt = \Carbon\CarbonImmutable::parse($booking['starts_at'])->setTimezone($booking['venue_timezone'] ?? config('app.timezone'));
                $endsAt = \Carbon\CarbonImmutable::parse($booking['ends_at'])->setTimezone($booking['venue_timezone'] ?? config('app.timezone'));
                $durationMinutes = (int) $startsAt->diffInMinutes($endsAt);
            @endphp
            <article class="panel app-rental-inbox__entry">
                <div class="app-rental-inbox__entry-head">
                    <h2>{{ $booking['venue']['name'] ?? 'Площадка' }}</h2>
                    @include('theme::components.personal-note-mount', ['noteType' => 'venue_booking', 'noteId' => $noteIds[$booking['booking_id']] ?? 0, 'noteTitle' => $booking['venue']['name'] ?? 'Бронирование', 'noteMode' => 'card'])
                    <span class="app-rental-inbox__status" data-status="{{ $booking['status'] ?? '' }}">{{ $booking['status_label'] ?? 'Заявка' }}</span>
                </div>
                <p class="app-rental-inbox__date">{{ \App\Support\PublicDate::label($startsAt, ' H:i') }}–{{ $endsAt->format('H:i') }} · {{ $durationMinutes }} мин</p>
                @if($ownerInbox && isset($booking['requester']['name']))
                    <p class="app-rental-inbox__muted">Заявитель: {{ $booking['requester']['name'] }}</p>
                @endif
                <div class="app-rental-inbox__entry-bottom">
                    <span class="app-rental-inbox__muted">Версия {{ $booking['version'] ?? 1 }}</span>
                    @if(!empty($booking['schedule_url']))
                        <a class="button secondary" href="{{ $booking['schedule_url'] }}">В расписании</a>
                    @endif
                    <a class="button primary" href="{{ route('account.venue-bookings.show', $booking['booking_id']) }}">Открыть заявку</a>
                </div>
            </article>
        @empty
            <div class="panel app-rental-inbox__empty">
                <strong>{{ !empty($projection['external_claims']['data']) ? 'Обычных заявок пока нет' : 'Заявок пока нет' }}</strong>
                <p class="app-rental-inbox__muted">{{ $ownerInbox ? 'Новые обращения появятся здесь после отправки пользователем.' : 'Выберите площадку и подходящее время для аренды.' }}</p>
                @unless($ownerInbox)
                    <a class="button primary" href="{{ route('venues') }}">Посмотреть площадки</a>
                @endunless
            </div>
        @endforelse
    </div>

    @if(($metadata['last_page'] ?? 1) > 1)
        <nav class="app-rental-inbox__pages" aria-label="Страницы заявок">
            @for($page = 1; $page <= $metadata['last_page']; $page++)
                <a class="button {{ $page === $metadata['current_page'] ? 'primary' : 'secondary' }}"
                   @if($page === $metadata['current_page']) aria-current="page" @endif
                   href="{{ request()->fullUrlWithQuery(['page' => $page]) }}">{{ $page }}</a>
            @endfor
        </nav>
    @endif
</section>
@endsection
