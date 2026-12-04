@php
    $formId = $formId ?? 'venue-catalog-filter-form';
    $scope = $scope ?? 'desktop';
    $searchValue = $filters['search'] ?? '';
    $currentView = $currentView ?? ($filters['view'] ?? 'cards');
    $resetQuery = array_filter([
        'search' => filled($searchValue) ? $searchValue : null,
        'view' => $currentView === 'cards' ? null : $currentView,
    ]);
@endphp

<form
    id="{{ $formId }}"
    method="GET"
    action="{{ route('venues') }}"
    class="default-category-filter venue-catalog-filter venue-catalog-filter--{{ $scope }}"
    data-default-category-filter-form
>
    <input type="hidden" name="search" value="{{ $searchValue }}">
    <input
        type="hidden"
        name="view"
        value="{{ $currentView === 'cards' ? '' : $currentView }}"
        data-default-category-view-input
        @disabled($currentView === 'cards')
    >

    <label class="default-category-filter__field">
        <span>Метро</span>
        <select name="metro_station_ids[]" multiple class="form-select metro_select"
            data-venue-geography-metro data-placeholder="Начните вводить станцию или линию">
            @foreach($catalogMetros as $metro)
                @php($metroHex = ltrim(trim((string) $metro->lineColor), '#'))
                @php($metroColor = preg_match('/\A[0-9a-fA-F]{6}\z/', $metroHex) ? '#'.$metroHex : '#64748b')
                <option value="{{ $metro->id }}" data-line-name="{{ $metro->lineName }}" data-line-color="{{ $metroColor }}"
                    @selected(in_array((int) $metro->id, $filters['metro_station_ids'] ?? [], true))>{{ $metro->name }}@if($metro->lineName) ({{ $metro->lineName }})@endif</option>
            @endforeach
        </select>
    </label>
    @include('components.venue-catalog-nearby-filter', ['scope' => $scope])
    @include('components.venue-catalog-geography-filter', ['geographyTheme' => 'dark'])
    @include('components.venue-catalog-rental-filter')

    @include('components.venue-catalog-type-filter', ['typeFilterTheme' => 'dark'])

    <label class="default-category-filter__field">
        <span>Состояние</span>
        <select name="operational_status" class="form-select">
            <option value="">Любое</option>
            @foreach($operationalStatuses as $status)
                <option value="{{ $status->value }}" @selected(($filters['operational_status'] ?? '') === $status->value)>{{ $status->label() }}</option>
            @endforeach
        </select>
    </label>

    <label class="default-category-filter__field">
        <span>Доступ</span>
        <select name="access" class="form-select">
            <option value="">Любой</option>
            <option value="free" @selected(($filters['access'] ?? '') === 'free')>Бесплатно</option>
            <option value="paid" @selected(($filters['access'] ?? '') === 'paid')>Платно</option>
            <option value="approval" @selected(($filters['access'] ?? '') === 'approval')>По подтверждению</option>
        </select>
    </label>

    <div class="default-category-filter__actions">
        <button class="btn btn--primary btn--sm" type="submit">Применить</button>
        <a class="btn btn--secondary btn--sm" href="{{ route('venues', $resetQuery) }}">Сбросить</a>
    </div>
</form>
