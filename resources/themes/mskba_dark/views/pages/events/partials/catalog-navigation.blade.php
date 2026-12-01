@php
    $navQuery = array_filter(['view' => $currentView === 'cards' ? null : $currentView]);
@endphp
<nav class="default-category-sidebar__nav" aria-label="Навигация мероприятий">
    <a @class(['is-active' => !filled($typeFilter)]) href="{{ route('events.index', $navQuery) }}"><span>Все мероприятия</span></a>
    <a @class(['is-active' => $typeFilter === 'game']) href="{{ route('events.index', [...$navQuery, 'type' => 'game']) }}"><span>Игры</span></a>
    <a @class(['is-active' => $typeFilter === 'training']) href="{{ route('events.index', [...$navQuery, 'type' => 'training']) }}"><span>Тренировки</span></a>
    <a href="{{ $createUrl }}"><span>Создать мероприятие</span><i class="ti ti-plus" aria-hidden="true"></i></a>
</nav>
