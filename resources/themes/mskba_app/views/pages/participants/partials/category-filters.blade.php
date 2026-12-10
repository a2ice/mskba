<form id="participants-category-filter-{{ $scope ?? 'desktop' }}"
      class="app-category__filters" method="GET" action="{{ url()->current() }}" @isset($categoryResultTotal) data-catalog-preview-endpoint @endisset
      @if(($scope ?? '') === 'mobile') data-participant-catalog-filters @endif>
    @if(($categoryView ?? 'cards') === 'list')
        <input type="hidden" name="view" value="list">
    @endif
    @if(($scope ?? 'desktop') === 'mobile')
    <label><span>Поиск участника</span>
        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}"
               maxlength="100" placeholder="Имя или никнейм">
    </label>
    @endif
    @if($presetRole === null)

    <details class="app-catalog-advanced" @if(filled($filters['role'] ?? null)) open @endif>
        <summary>Расширенные фильтры</summary>
        <div class="app-catalog-advanced__fields">
        <label><span>Роль</span>
            <span class="select-control">
                <select name="role">
                    <option value="">Все участники</option>
                    @foreach($roleOptions as $roleOption)
                        <option value="{{ $roleOption->value }}" @selected(($filters['role'] ?? '') === $roleOption->value)>{{ $roleOption->label() }}</option>
                    @endforeach
                </select>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>
        </label>
        </div>
    </details>
    @endif
    @include('theme::components.personal-tag-filter')
    @isset($categoryResultTotal)
    <div class="app-catalog-filter-footer">
        @include('theme::components.catalog-preview-count', ['total' => $categoryResultTotal])
    @endisset
    <div class="app-category__filter-actions">
        @include('theme::components.catalog-reset', ['resetUrl' => $categoryResetUrl])
        <button type="submit" class="button primary">Применить</button>
    </div>
    @isset($categoryResultTotal)</div>@endisset
</form>
