@php
    $title = $catalogTitle;
    $paginationPrevUrl = $events->previousPageUrl();
    $paginationNextUrl = $events->nextPageUrl();
    $categoryTitle = $title;
    $categoryDescription = $catalogDescription;
    $categoryRootId = 'events-catalog';
    $categorySidebarLabel = 'Навигация и фильтры мероприятий';
    $categoryView = request('view') === 'list' ? 'list' : 'cards';
    $categoryBaseUrl = route('events.index');
    $categoryViewQuery = request()->except(['view', 'page', 'fragment', 'has_mini_games']);
    $categoryResetUrl = route('events.index', array_filter(['type' => $typeFilter, 'view' => $categoryView === 'list' ? 'list' : null]));
    $eventNavigationQuery = array_filter(['view' => $categoryView === 'list' ? 'list' : null]);
    $categoryToolbarCount = 'Найдено '.$events->total().' мероприятий';
    $categoryCompactToolbar = true;
    $categoryToolbarSearch = ['form' => 'events-category-filter-desktop', 'name' => 'q', 'value' => $search, 'placeholder' => 'Название, описание, площадка', 'label' => 'Поиск мероприятий', 'maxlength' => 100];
    $categoryVisibleCount = $events->count();
    $categoryResultTotal = $events->total();
    $categoryActiveFilters = new \App\Presentation\Http\CatalogFilterChips($categoryBaseUrl, request()->except(['has_mini_games']));
    $categoryActiveFilters
        ->choice('type', $typeFilter, $types, fn ($type) => $type->value, fn ($type) => $type->label())
        ->text('q', $search, 'Поиск: ')
        ->one('venue_id', $venueId, $filterVenues->firstWhere('id', $venueId)?->name, ['venue_court_id'])
        ->one('venue_court_id', $venueCourt?->id, $venueCourt?->publicName())
        ->one('status', $statusFilter === 'not_cancelled' ? null : $statusFilter, ['all'=>'Все статусы', 'cancelled'=>'Отменённые'][$statusFilter] ?? null)
        ->one('outcome', $showOutcome ? $outcome : null, ['completed'=>'Завершённые', 'cancelled'=>'Отменённые', 'unmarked'=>'Без результата'][$outcome ?? ''] ?? null)
        ->group('period', filled($dateFrom) || filled($dateTo) ? 'Период: '.($dateFrom ?: '…').' — '.($dateTo ?: '…') : null, ['date_from', 'date_to']);
    if (isset($personalTagFilter)) $personalTagFilter->chips($categoryActiveFilters);
@endphp
@extends('theme::layouts.category')

@section('category-heading-action')
    <a class="button primary" href="{{ route('events.create') }}" data-quick-event-open>+ Создать мероприятие</a>
@endsection

@section('category-sidebar')
    <h2>Мероприятия</h2>
    <nav class="app-category__nav" aria-label="Разделы мероприятий">
        <a href="{{ route('events.index', $eventNavigationQuery) }}" @class(['is-active' => !filled($typeFilter)])>Все мероприятия</a>
        @foreach($types as $eventType)
            <a href="{{ route('events.index', [...$eventNavigationQuery, 'type' => $eventType->value]) }}"
               @class(['is-active' => $typeFilter === $eventType->value])>{{ $eventType === \App\Modules\Event\Domain\Enums\EventTypeEnum::GAME ? 'Игры' : 'Тренировки' }}</a>
        @endforeach
    </nav>
    <div class="app-category__separator" aria-hidden="true"></div>
    <h2>Фильтры</h2>
    @include('theme::pages.events.partials.category-filters', ['scope' => 'desktop'])
@endsection

@section('category-before-items')
    <details class="app-category__mobile-filters panel">
        <summary>Категории и фильтры <span aria-hidden="true">⌄</span></summary>
        <div class="app-category__mobile-filters-body">
            <h2>Мероприятия</h2>
            <nav class="app-category__nav" aria-label="Разделы мероприятий">
                <a href="{{ route('events.index', $eventNavigationQuery) }}" @class(['is-active' => !filled($typeFilter)])>Все мероприятия</a>
                @foreach($types as $eventType)
                    <a href="{{ route('events.index', [...$eventNavigationQuery, 'type' => $eventType->value]) }}"
                        @class(['is-active' => $typeFilter === $eventType->value])>{{ $eventType === \App\Modules\Event\Domain\Enums\EventTypeEnum::GAME ? 'Игры' : 'Тренировки' }}</a>
                @endforeach
            </nav>
            <h2>Фильтры</h2>
            @include('theme::pages.events.partials.category-filters', ['scope' => 'mobile'])
        </div>
    </details>
@endsection

@section('category-items')
    @include('theme::pages.events.partials.quick-create')
    @forelse($events as $event)
        @php
            $eventUrl = route('events.show', $event->routeIdentifier());
            $photo = $event->venue?->media?->first();
            $timezone = config('app.timezone');
            $starts = $event->starts_at->setTimezone($timezone);
        @endphp
        <article class="panel app-category__card" data-event-id="{{ $event->id }}">
            <a class="app-category__card-cover" href="{{ $eventUrl }}" aria-label="{{ $event->title }}">
                <img loading="lazy" src="{{ $photo?->publicUrl() ?: asset('images/venue-placeholder.png') }}" alt="{{ $event->title }}">
            </a>
            <div class="app-category__card-body">
                <div class="app-category__badges">
                    @include('theme::components.personal-note-mount', ['noteType' => 'event', 'noteId' => $event->id, 'noteTitle' => $event->title, 'noteMode' => 'card'])
                    <span>{{ $event->type->label() }}</span>
                    <span>{{ $event->status->label() }}</span>
                </div>
                <h2><a href="{{ $eventUrl }}">{{ $event->title }}</a></h2>
                <p><time datetime="{{ $event->starts_at->toIso8601String() }}">{{ \App\Support\PublicDate::label($starts, ' · H:i') }}</time></p>
                @if($event->venue)
                    <p>{{ $event->venue->name }}@if($event->venue->raw_address || $event->venue->location?->address) · {{ app(\App\Modules\Location\Application\Services\AddressDisplayFormatter::class)->forVenue($event->venue) }}@endif</p>
                @endif
                <p>Участники: {{ $event->participants_count }}{{ $event->max_participants ? ' / '.$event->max_participants : '' }}</p>
                @if($event->games->isNotEmpty())
                    <p>Игры: {{ $event->games->count() }}</p>
                @endif
                @if($event->description)<p class="app-category__description">{{ \Illuminate\Support\Str::limit($event->description, 145) }}</p>@endif
                <a class="button secondary app-category__details" href="{{ $eventUrl }}">Подробнее</a>
            </div>
        </article>
    @empty
        <section class="panel app-category__empty">
            <h2>{{ $catalogTitle }} не найдены</h2>
            <p>Попробуйте изменить условия поиска или сбросить параметры.</p>
            <a class="button secondary" href="{{ $categoryResetUrl }}">Сбросить параметры</a>
        </section>
    @endforelse
@endsection

@section('category-after-items')
    @if($events->hasPages())
        <nav class="app-category__pagination" aria-label="Страницы мероприятий">{{ $events->links() }}</nav>
    @endif
@endsection
