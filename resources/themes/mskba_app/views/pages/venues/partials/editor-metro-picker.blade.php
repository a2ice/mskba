@php
    $metroField = $metroField ?? 'location[metro_station_ids][]';
    $metroPickerId = $metroPickerId ?? 'venue-metro';
    $metroLabel = $metroLabel ?? 'Станции метро';
    $catalogMetro = $catalogMetro ?? false;
    $selectedMetroIds = collect($selectedMetroIds ?? [])
        ->map(static fn ($id): string => (string) $id)->all();
@endphp
<div class="app-venue-metro" data-venue-metro-picker @if($catalogMetro) data-venue-catalog-metro @endif>
    <label class="app-venue-editor__field" for="{{ $metroPickerId }}-search">{{ $metroLabel }}</label>
    <div class="app-venue-metro__search">
        <input id="{{ $metroPickerId }}-search" type="search" placeholder="Начните вводить станцию или линию"
            autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
            aria-controls="{{ $metroPickerId }}-options" data-venue-metro-search @disabled($pending)>
        <div class="app-venue-metro__options" role="listbox" id="{{ $metroPickerId }}-options" data-venue-metro-options hidden></div>
    </div>
    <div class="app-venue-metro__chips" data-venue-metro-chips aria-label="Выбранные станции метро"></div>
    <select name="{{ $metroField }}" multiple data-venue-metro-select @if($catalogMetro) data-venue-geography-metro @endif hidden
        aria-label="Выбранные станции метро" @disabled($pending)>
        @foreach($metros as $metro)
            <option value="{{ $metro->id }}"
                data-station-name="{{ $metro->name }}"
                data-line-name="{{ $metro->lineName }}"
                data-line-color="{{ $metro->lineColor ?? '#667788' }}"
                @selected(in_array((string) $metro->id, $selectedMetroIds, true))>
                {{ $metro->name }}@if($metro->lineName) ({{ $metro->lineName }}) @endif
            </option>
        @endforeach
    </select>
</div>
