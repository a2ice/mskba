<form id="events-category-filter-{{ $scope ?? 'desktop' }}" class="app-category__filters" method="GET" action="{{ route('events.index') }}" @isset($categoryResultTotal) data-catalog-preview-endpoint @endisset>
    @if(filled($typeFilter))<input type="hidden" name="type" value="{{ $typeFilter }}">@endif
    @if(($categoryView ?? 'cards') === 'list')<input type="hidden" name="view" value="list">@endif
    @if(($scope ?? 'desktop') === 'mobile')
    <label><span>Поиск мероприятия</span>
        <input name="q" type="search" value="{{ $search }}" maxlength="100" placeholder="Название, описание, площадка">
    </label>
    @endif
    @include('components.compact-date-range', ['from' => $dateFrom, 'to' => $dateTo, 'rangeRequired' => true])

    <details class="app-catalog-advanced" @if((int) $venueId > 0 || $statusFilter !== 'not_cancelled' || $hasMiniGames || filled($outcome)) open @endif>
        <summary>Расширенные фильтры</summary>
        <div class="app-catalog-advanced__fields">
    @if($showGamesInProgramFilter)
        <label class="app-category__toggle"><input type="checkbox" name="has_mini_games" value="1" @checked($hasMiniGames)><span>С играми в программе</span></label>
    @endif
    <label><span>Площадка</span>
        <span class="select-control"><select name="venue_id">
            <option value="">Все площадки</option>
            @foreach($filterVenues as $venue)
                <option value="{{ $venue->id }}" @selected($venueId === (int) $venue->id)>{{ $venue->name }}</option>
            @endforeach
        </select><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
    </label>
    <label><span>Статус</span>
        <span class="select-control"><select name="status">
            <option value="not_cancelled" @selected($statusFilter === 'not_cancelled')>Кроме отменённых</option>
            <option value="all" @selected($statusFilter === 'all')>Все</option>
            <option value="cancelled" @selected($statusFilter === 'cancelled')>Отменённые</option>
        </select><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
    </label>
    @if($showOutcome)
        <label><span>Результат</span>
            <span class="select-control"><select name="outcome">
                <option value="">Все</option>
                <option value="completed" @selected($outcome === 'completed')>Завершённые</option>
                <option value="cancelled" @selected($outcome === 'cancelled')>Отменённые</option>
                <option value="unmarked" @selected($outcome === 'unmarked')>Без результата</option>
            </select><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
    @endif
        </div>
    </details>
    @isset($categoryResultTotal)
    <div class="app-catalog-filter-footer">
        @include('theme::components.catalog-preview-count', ['total' => $categoryResultTotal])
    @endisset
    <div class="app-category__filter-actions">
        @include('theme::components.catalog-reset', ['resetUrl' => $categoryResetUrl])
        <button class="button primary" type="submit">Применить</button>
    </div>
    @isset($categoryResultTotal)</div>@endisset
</form>
