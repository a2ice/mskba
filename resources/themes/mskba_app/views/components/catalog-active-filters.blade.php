{{-- Candidate: applied criteria, not the unsubmitted form. Each removal has a stable key and fallback URL. --}}
<div class="app-active-filters" data-active-filters @isset($activeFilterSourceUrl) data-active-filter-source-url="{{ $activeFilterSourceUrl }}" @endisset @if(empty($activeFilters)) data-empty @endif>
    <div class="app-active-filters__scroll" data-active-filter-scroll tabindex="0" aria-label="Применённые фильтры">
        @foreach($activeFilters as $filter)
            <span class="badge app-active-filters__badge" data-active-filter-key="{{ $filter['key'] }}" @isset($filter['remove']) data-active-filter-remove-params="{{ json_encode($filter['remove'], JSON_THROW_ON_ERROR) }}" @endisset>
                @if(!empty($filter['color']) && preg_match('/^#[0-9a-f]{6}$/i', $filter['color']))
                    <span class="app-active-filters__metro" style="--metro-color:{{ $filter['color'] }}" aria-hidden="true"></span>
                @endif
                <span class="app-active-filters__label">{{ $filter['label'] }}</span>
                <a class="app-active-filters__remove" href="{{ $filter['removeUrl'] }}"
                   data-active-filter-remove data-label="{{ $filter['label'] }}"
                   aria-label="Снять фильтр: {{ $filter['label'] }}" title="Снять фильтр: {{ $filter['label'] }}">
                    <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m4 4 8 8m0-8-8 8"/></svg>
                    <span class="app-active-filters__timer" data-active-filter-timer hidden aria-hidden="true"></span>
                </a>
            </span>
        @endforeach
    </div>
    <span class="app-active-filters__announcement" data-active-filter-announcement role="status" aria-live="polite"></span>
</div>
