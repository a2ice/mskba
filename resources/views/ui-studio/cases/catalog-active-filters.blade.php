@php
    $allFilters = [
        ['key'=>'city_id','label'=>'Москва'],
        ['key'=>'rental','label'=>'Есть аренда'],
        ['key'=>'access','label'=>'Платно'],
        ['key'=>'metro:1','label'=>'Сокол','color'=>'#4fb04f'],
        ['key'=>'metro:3','label'=>'Петровский парк','color'=>'#88cdcf'],
        ['key'=>'events','label'=>'Есть ближайшие мероприятия'],
    ];
    $activeFilters = match ($state ?? 'normal') {
        'empty' => [],
        'single' => array_slice($allFilters, 0, 1),
        'multiple' => $allFilters,
        default => array_slice($allFilters, 0, 3),
    };
    $activeFilters = array_map(fn ($filter) => $filter + ['removeUrl'=>'#'], $activeFilters);
    $activeFilterCount = count($activeFilters) ? '4/11' : '11/11';
@endphp
<style>
{!! file_get_contents(resource_path('themes/mskba_app/css/catalog-controls.css')) !!}
{!! file_get_contents(resource_path('themes/mskba_app/css/catalog-active-filters.css')) !!}
</style>
<main class="container" style="padding-block:24px">
    <div class="app-category__toolbar panel app-category-toolbar--compact app-active-filter-toolbar">
        <div class="app-active-filter-toolbar__top">
            <input class="app-category-toolbar__search" type="search" placeholder="Название, адрес или описание" aria-label="Поиск площадок" enterkeyhint="search">
            @include('theme::components.catalog-toolbar', [
                'baseUrl'=>'#', 'viewQuery'=>[], 'currentView'=>'cards', 'defaultView'=>'cards',
                'enableMapView'=>true, 'showReset'=>false, 'enableSorting'=>true,
                'sortChoices'=>['name_asc'=>'По названию','rating_desc'=>'По рейтингу'],
                'sortValue'=>'',
            ])
        </div>
        @include('theme::components.catalog-active-filters')
    </div>
    {{-- In the real catalog this count is rendered after results, next to pagination.
         Studio has no result cards in this specimen, so keep the value available
         to assistive technology without adding an artificial empty footer. --}}
    <span class="app-active-filters__announcement" data-active-filter-count role="status">{{ $activeFilterCount }}</span>
</main>
<script type="module">
{!! file_get_contents(resource_path('themes/mskba_app/js/catalog-active-filters.js')) !!}
const root = document.querySelector('[data-active-filters]');
let remaining = root.querySelectorAll('[data-active-filter-key]').length;
const fail = @json(($state ?? 'normal') === 'error');
mountActiveFilters(root, {count: document.querySelector('[data-active-filter-count]'), apply: async keys => {
    await new Promise(resolve => setTimeout(resolve, 220));
    if (fail) throw new Error('Fixture error');
    remaining -= keys.length;
    return {count: Math.min(11, 11 - remaining) + '/11'};
}});
document.querySelectorAll('.app-catalog-tools a').forEach(link => link.addEventListener('click', e => e.preventDefault()));
</script>
