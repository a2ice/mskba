@php
    $metros = collect([
        new \App\Modules\Location\Application\DTO\MetroStationOptionDTO(1, 'Сокол', 'Замоскворецкая', '#4FB04F'),
        new \App\Modules\Location\Application\DTO\MetroStationOptionDTO(2, 'Динамо', 'Замоскворецкая', '#4FB04F'),
        new \App\Modules\Location\Application\DTO\MetroStationOptionDTO(3, 'Петровский парк', 'Большая кольцевая', '#88CDCF'),
        new \App\Modules\Location\Application\DTO\MetroStationOptionDTO(4, 'Аэропорт', 'Замоскворецкая', '#4FB04F'),
    ]);
@endphp
<main class="container" style="padding-block:24px">
    <div class="panel app-venues-catalog__filters" style="max-width:380px;padding:16px">
        @include('theme::pages.venues.partials.editor-metro-picker', [
            'metros' => $metros, 'selectedMetroIds' => ($state ?? 'normal') === 'selected' ? [1, 3] : [],
            'metroField' => 'metro_station_ids[]', 'metroPickerId' => 'venue-catalog-metro',
            'metroLabel' => 'Метро', 'pending' => false, 'catalogMetro' => true,
        ])
        <label class="check-label"><input type="checkbox" disabled><span>Рядом со мной</span></label>
    </div>
</main>
<script type="module">{!! file_get_contents(resource_path('themes/mskba_app/js/venue-metro-picker.js')) !!}</script>
