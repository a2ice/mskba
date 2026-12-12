@foreach($venueUpcomingEvents as $upcomingEvent)
    @php
        $eventUrl = route('events.show', $upcomingEvent->routeIdentifier());
        $eventStart = $upcomingEvent->starts_at->setTimezone(config('app.timezone'))->locale('ru');
        $roster = app(\App\Modules\Event\Application\Services\EventPreviewRoster::class)->forEvent($upcomingEvent, auth()->user());
    @endphp
    <li class="app-venue-activities__item" data-venue-upcoming-item="{{ $upcomingEvent->id }}">
        <article class="app-venue-activity app-venue-upcoming__card">
            <div class="app-venue-activity__meta">
                <time datetime="{{ $upcomingEvent->starts_at->toIso8601String() }}">{{ $eventStart->isoFormat($eventStart->month === 5 ? 'D MMMM HH:mm' : 'D MMM[.] HH:mm') }}</time>
                <span class="app-venue-activity__type">{{ $upcomingEvent->type->label() }}</span>
                @include('components.event-participation-price', ['pricingEvent' => $upcomingEvent, 'compactPrice' => true])
                @if(!$upcomingEvent->is_paid)<strong class="app-venue-upcoming__free">Бесплатно</strong>@endif
            </div>
            <a class="app-venue-activity__title app-venue-upcoming__link" href="{{ $eventUrl }}" data-venue-play-open-event="{{ $upcomingEvent->id }}">{{ $upcomingEvent->title }}</a>
            <div class="app-venue-upcoming__footer">
                @if($upcomingEvent->booking_deferred && !$upcomingEvent->booking_id)
                    <span class="app-venue-activity__description app-venue-activity__description--collecting">Сбор участников</span>
                @endif
                @include('theme::components.event-audience', ['audienceRoster' => $roster, 'audienceHref' => $eventUrl.'#event-participants', 'audienceAvatarLimit' => 3])
            </div>
        </article>
    </li>
@endforeach
<template data-venue-upcoming-next="{{ $venueUpcomingEvents->nextPageUrl() ?? '' }}"></template>
