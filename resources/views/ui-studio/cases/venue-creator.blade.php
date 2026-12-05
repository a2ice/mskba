@php
    $courtAmenities = collect([
        ['id' => 1, 'alias' => 'hoop-nets', 'name' => 'Сетки на кольцах', 'applies_to' => 'all'],
        ['id' => 2, 'alias' => 'fence', 'name' => 'Ограждение', 'applies_to' => 'all'],
        ['id' => 3, 'alias' => 'lighting', 'name' => 'Освещение', 'applies_to' => 'all'],
        ['id' => 4, 'alias' => 'benches', 'name' => 'Скамейки', 'applies_to' => 'outdoor'],
        ['id' => 5, 'alias' => 'stands', 'name' => 'Трибуны / зрительские места', 'applies_to' => 'all'],
        ['id' => 6, 'alias' => 'canopy', 'name' => 'Навес', 'applies_to' => 'outdoor'],
        ['id' => 7, 'alias' => 'winter-operation', 'name' => 'Зимняя эксплуатация', 'applies_to' => 'outdoor'],
        ['id' => 8, 'alias' => 'snow-removal', 'name' => 'Уборка снега', 'applies_to' => 'outdoor'],
        ['id' => 9, 'alias' => 'round-the-clock-access', 'name' => 'Круглосуточный доступ', 'applies_to' => 'outdoor'],
        ['id' => 15, 'alias' => 'team-benches', 'name' => 'Скамейки команд', 'applies_to' => 'indoor'],
        ['id' => 16, 'alias' => 'scoreboard', 'name' => 'Табло', 'applies_to' => 'indoor'],
        ['id' => 17, 'alias' => 'equipment', 'name' => 'Инвентарь', 'applies_to' => 'indoor'],
        ['id' => 18, 'alias' => 'ventilation', 'name' => 'Вентиляция', 'applies_to' => 'indoor'],
        ['id' => 19, 'alias' => 'heating', 'name' => 'Отопление', 'applies_to' => 'indoor'],
    ])->map(fn ($item) => (object) $item);
    $commonAmenities = collect([
        ['id' => 11, 'name' => 'Парковка'], ['id' => 12, 'name' => 'Раздевалка'],
        ['id' => 13, 'name' => 'Душевая'], ['id' => 14, 'name' => 'Туалет'],
    ])->map(fn ($item) => (object) $item);
    $initialCourts = [[
        'name' => 'Игровая зона 1', 'environment' => ($state ?? '') === 'indoor' ? 'indoor' : 'outdoor',
        'hoops_count' => ($state ?? '') === 'half' ? 1 : 2, 'surface_type' => ($state ?? '') === 'indoor' ? 'parquet' : 'rubber',
        'length_meters' => ($state ?? '') === 'half' ? 14 : 28, 'width_meters' => 15, 'amenity_ids' => [1],
    ]];
@endphp
<div data-studio-header style="position:sticky;top:0;z-index:10;background:var(--surface);border-bottom:1px solid var(--line);padding:16px 24px;min-height:60px">
    <strong>MSK<span style="color:var(--accent)">BA</span></strong>
    <span style="margin-inline-start:24px;color:var(--muted)">Главная / Площадки / Добавить площадку</span>
</div>
{!! \Illuminate\Support\Facades\View::file(resource_path('themes/mskba_app/views/pages/venues/partials/creator-landing.blade.php'), [
    'studio' => true, 'types' => \App\Modules\Venue\Domain\Enums\VenueTypeEnum::cases(), 'metros' => [],
    'initialCourts' => $initialCourts, 'courtAmenities' => $courtAmenities, 'commonAmenities' => $commonAmenities,
])->render() !!}
@vite('resources/themes/mskba_app/js/venue-creator.js')
