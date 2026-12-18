@php
    $prefix = 'initial_courts['.$index.'][visual_settings]';
    $visual = (array) ($court['visual_settings'] ?? []);
    $surfaceTints = ['parquet' => '#ffffff', 'sports_pvc' => '#7eafbd', 'rubber' => '#728f8e', 'rubber_crumb' => '#aa6654', 'asphalt' => '#6e7278', 'concrete' => '#c0c0c0', 'acrylic' => '#438c80', 'other' => '#bdbdbd'];
    $surfaceTint = $surfaceTints[$court['surface_type'] ?? 'other'] ?? '#bdbdbd';
    $renderedAmenities = ['hoop-nets', 'fence', 'lighting', 'benches', 'team-benches'];
@endphp
<div class="venue-wizard__court-layout venue-r5-fields">
    <div class="venue-r5-name"><label>Название *
            <input name="initial_courts[{{ $index }}][name]" required minlength="2" maxlength="120"
                value="{{ $court['name'] ?? '' }}" placeholder="Например: Корт 1">
        </label></div>
    <details class="venue-r5-settings" open><summary>01 · Геометрия</summary>
        <div class="venue-r5-grid"><fieldset class="venue-wizard__segments" data-segment-field>
                <legend>Тип зоны *</legend>
                <div>
                    @foreach(['indoor' => 'Крытый зал', 'outdoor' => 'Уличный корт'] as $value => $caption)
                        <label><input type="radio" name="initial_courts[{{ $index }}][environment]" value="{{ $value }}" required data-court-environment @checked($environment === $value)><span>{{ $caption }}</span></label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="venue-wizard__segments" data-segment-field>
                <legend>Количество колец</legend>
                <div>
                    @foreach([2 => '2 кольца', 1 => '1 кольцо'] as $value => $caption)
                        <label><input type="radio" name="initial_courts[{{ $index }}][hoops_count]" value="{{ $value }}" @checked((int) ($court['hoops_count'] ?? 2) === $value)><span>{{ $caption }}</span></label>
                    @endforeach
                </div>
            </fieldset>@php
                $length = $court['length_meters'] ?? null;
                $width = $court['width_meters'] ?? null;
                $presets = ['28x15' => '28 × 15 м — FIBA', '26x14' => '26 × 14 м', '10x15' => '10 × 15 м', '14x15' => '14 × 15 м — половина площадки',
                    '11x15' => '11 × 15 м — 3×3', '20x12' => '20 × 12 м — компактная'];
                $size = filled($length) && filled($width) ? ((float) $length).'x'.((float) $width) : '';
                $preset = isset($presets[$size]) ? $size : ((filled($length) || filled($width)) ? 'custom' : '');
            @endphp
            <label data-court-dimension-picker hidden>Размер игровой зоны
                <span class="select-control">
                    <select data-court-dimensions>
                        <option value="" @selected($preset === '')>Не указано</option>
                        @foreach($presets as $value => $caption)
                            <option value="{{ $value }}" @selected($preset === $value)>{{ $caption }}</option>
                        @endforeach
                        <option value="custom" @selected($preset === 'custom')>Свой размер</option>
                    </select>
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </span>
            </label>
            <label data-indoor-field>Высота зала, м
                <input type="number" step="0.1" min="2" max="30" inputmode="decimal" name="initial_courts[{{ $index }}][ceiling_height_meters]" value="{{ array_key_exists('ceiling_height_meters', $court) ? $court['ceiling_height_meters'] : 7.5 }}">
            </label>
            <div data-court-dimension-fields class="venue-wizard__dimensions">
                <label>Длина, м<input type="number" step="0.01" min="1" max="200" inputmode="decimal" name="initial_courts[{{ $index }}][length_meters]" data-court-length value="{{ $length }}"></label>
                <label>Ширина, м<input type="number" step="0.01" min="1" max="200" inputmode="decimal" name="initial_courts[{{ $index }}][width_meters]" data-court-width value="{{ $width }}"></label>
            </div>
            <p class="venue-r5-size-note venue-r5-wide" data-size-note hidden>Размер не указан. Для предпросмотра используется условный размер.</p>
        </div>
    </details>
    <details class="venue-r5-settings" open><summary>02 · Материал и разметка</summary>
        <div class="venue-r5-grid"><label>Покрытие
            @if($appThemeSelects)<span class="select-control">@endif
            <select name="initial_courts[{{ $index }}][surface_type]">
                <option value="">Не указано</option>
                @foreach(\App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum::cases() as $surface)
                    <option value="{{ $surface->value }}" @selected(($court['surface_type'] ?? null) === $surface->value)>{{ $surface->label() }}</option>
                @endforeach
            </select>
            @if($appThemeSelects)
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>@endif
        </label><label class="venue-r5-color" >Цвет покрытия
    <input type="color" name="{{ $prefix }}[surface_color]" value="{{ $visual['surface_color'] ?? $surfaceTint }}">
</label><label>Разметка<span class="select-control">
<select name="initial_courts[{{ $index }}][marking_condition]">
    @foreach(\App\Modules\Venue\Domain\Enums\VenueMarkingConditionEnum::cases() as $marking)
        <option value="{{ $marking->value }}" @selected(($court['marking_condition'] ?? 'good') === $marking->value)>{{ $marking->label() }}</option>
    @endforeach
</select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span></label><label class="venue-r5-color" >Цвет линий
    <input type="color" name="{{ $prefix }}[line_color]" value="{{ $visual['line_color'] ?? '#ffffff' }}">
</label><label class="venue-r5-check" >
    <input type="hidden" name="{{ $prefix }}[key_fill]" value="0">
    <input type="checkbox" name="{{ $prefix }}[key_fill]" value="1" @checked((bool) ($visual['key_fill'] ?? true))>
    <span>Заливка штрафных зон</span>
</label><label class="venue-r5-color" >Цвет зон
    <input type="color" name="{{ $prefix }}[key_color]" value="{{ $visual['key_color'] ?? '#a96a42' }}">
</label>
<label class="venue-r5-check">
    <input type="hidden" name="{{ $prefix }}[three_point]" value="0">
    <input type="checkbox" name="{{ $prefix }}[three_point]" value="1" @checked($visual['three_point'] ?? (($court['marking_condition'] ?? 'good') === 'good'))>
    <span>Трёхочковая линия</span>
</label>
<label class="venue-r5-check">
    <input type="hidden" name="{{ $prefix }}[key_marking]" value="0">
    <input type="checkbox" name="{{ $prefix }}[key_marking]" value="1" @checked($visual['key_marking'] ?? (($court['marking_condition'] ?? 'good') !== 'none'))>
    <span>Штрафные зоны</span>
</label>
    @include('venues.partials.initial-court-marking-fields')
<label>Центральный круг
    <span class="select-control"><select name="{{ $prefix }}[center_circle]">
        @foreach(['none' => 'Нет', 'outline' => 'Без цвета', 'filled' => 'С цветом'] as $mode => $caption)
            <option value="{{ $mode }}" @selected(($visual['center_circle'] ?? (($court['marking_condition'] ?? 'good') === 'good' ? (($visual['center_fill'] ?? true) ? 'filled' : 'outline') : 'none')) === $mode)>{{ $caption }}</option>
        @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
</label><label class="venue-r5-color" >Цвет круга
    <input type="color" name="{{ $prefix }}[center_color]" value="{{ $visual['center_color'] ?? '#a96a42' }}">
</label>
    @include('venues.partials.initial-court-logo-fields')
    </div>
    </details>
    <details class="venue-r5-settings"><summary>03 · Щиты и крепления</summary>
        <div class="venue-r5-grid"><label class="venue-r5-wide">Тип крепления щитов
    <span class="select-control"><select name="{{ $prefix }}[mount]">
    @foreach(['fixed' => 'Стационарная стойка', 'mobile' => 'Мобильная стойка', 'ceiling' => 'Подвесное', 'wall' => 'Настенное'] as $value => $caption)
        <option value="{{ $value }}" @selected(($visual['mount'] ?? 'fixed') === $value)>{{ $caption }}</option>
    @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
</label><label>Материал щита
    <span class="select-control"><select name="{{ $prefix }}[board]">
    @foreach(['glass' => 'Стекло', 'opaque' => 'Непрозрачный'] as $value => $caption)
        <option value="{{ $value }}" @selected(($visual['board'] ?? 'glass') === $value)>{{ $caption }}</option>
    @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
</label><label class="venue-r5-color" >Цвет конструкции
    <input type="color" name="{{ $prefix }}[mount_color]" value="{{ $visual['mount_color'] ?? '#40525c' }}">
</label><label class="venue-r5-color">Цвет прицельного прямоугольника
    <input type="color" name="{{ $prefix }}[backboard_target_color]" value="{{ $visual['backboard_target_color'] ?? '#ffffff' }}">
</label>@foreach($courtAmenities as $amenity)
    @if(in_array($amenity->alias, ['hoop-nets'], true))
        <label data-applicability="{{ $amenity->applies_to }}" class="switch-label" data-amenity-alias="{{ $amenity->alias }}">
            <input type="checkbox" name="initial_courts[{{ $index }}][amenity_ids][]" value="{{ $amenity->id }}"
                @checked(in_array((int) $amenity->id, $selected, true))>
            <span>{{ $amenity->name }}</span>
        </label>
    @endif
@endforeach<label data-net-type>Тип сетки
    <span class="select-control"><select name="{{ $prefix }}[net_type]">
    @foreach(['rope' => 'Верёвочная', 'metal' => 'Металлическая (цепная)'] as $value => $caption)
        <option value="{{ $value }}" @selected(($visual['net_type'] ?? 'rope') === $value)>{{ $caption }}</option>
    @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
</label><label class="venue-r5-check" >
    <input type="hidden" name="{{ $prefix }}[padding]" value="0">
    <input type="checkbox" name="{{ $prefix }}[padding]" value="1" @checked((bool) ($visual['padding'] ?? true))>
    <span>Защитные накладки</span>
</label>
    @foreach(['long_1'=>'Длинная сторона 1','long_2'=>'Длинная сторона 2'] as $side=>$caption)
        @php
            $sideCount = (int) ($visual['side_hoops'][$side]['count'] ?? 0);
        @endphp
        <label data-indoor-field>Боковые корзины — {{ $caption }}
            <select name="{{ $prefix }}[side_hoops][{{ $side }}][count]" data-side-hoop-count="{{ $side }}">
                @foreach([0=>'Нет',2=>'Две',3=>'Три'] as $num=>$label)
                    <option value="{{ $num }}" @selected($sideCount === $num)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @for($i=0;$i<3;$i++)
            <label data-side-hoop-position="{{ $side }}" data-hoop-index="{{ $i }}">Корзина {{ $i+1 }} — положение, %
                <input type="number" step="0.1" min="0" max="100" name="{{ $prefix }}[side_hoops][{{ $side }}][positions][{{ $i }}]" value="{{ $visual['side_hoops'][$side]['positions'][$i] ?? '' }}" placeholder="Автоматически">
            </label>
        @endfor
    @endforeach
</div>
    </details>
    <details class="venue-r5-settings"><summary>04 · Окружение</summary>
        <div class="venue-r5-grid">
    @include('venues.partials.initial-court-wall-fields')
    @php
        $windowCeiling = (float) ($court['ceiling_height_meters'] ?? 7.5);
    @endphp
    @foreach(['long_1' => 'Окна — длинная сторона 1', 'long_2' => 'Окна — длинная сторона 2'] as $side => $caption)
        <label class="venue-r5-check" data-indoor-field>
            <input type="hidden" name="{{ $prefix }}[window_sides][{{ $side }}]" value="0">
            <input type="checkbox" name="{{ $prefix }}[window_sides][{{ $side }}]" value="1" @checked($visual['window_sides'][$side] ?? $visual['windows'] ?? true)>
            <span>{{ $caption }}</span>
        </label>
    @endforeach
    <label data-indoor-field>Высота окон от пола, м
        <input type="number" min="0" max="29" step="any" name="{{ $prefix }}[window_sill]" value="{{ $visual['window_sill'] ?? round($windowCeiling * .85 - min(1.5, $windowCeiling * .25), 2) }}">
    </label>
    <label data-indoor-field>Высота окна, м
        <input type="number" min="0.3" max="30" step="any" name="{{ $prefix }}[window_height]" value="{{ $visual['window_height'] ?? min(1.5, $windowCeiling * .25) }}">
    </label>
<label class="venue-r5-check" data-indoor-field>
    <input type="hidden" name="{{ $prefix }}[wall_pads]" value="0">
    <input type="checkbox" name="{{ $prefix }}[wall_pads]" value="1" @checked((bool) ($visual['wall_pads'] ?? false))>
    <span>Маты на стенах</span>
</label>@foreach($courtAmenities as $amenity)
    @if(in_array($amenity->alias, ['fence', 'lighting', 'benches', 'team-benches'], true))
        <label data-applicability="{{ $amenity->applies_to }}" class="switch-label" data-amenity-alias="{{ $amenity->alias }}">
            <input type="checkbox" name="initial_courts[{{ $index }}][amenity_ids][]" value="{{ $amenity->id }}"
                @checked(in_array((int) $amenity->id, $selected, true))>
            <span>{{ $amenity->name }}</span>
        </label>
    @endif
@endforeach
    @include('venues.partials.initial-court-entrance-fields')
    @include('venues.partials.initial-court-passages-fields')
<div class="venue-r5-wide venue-r5-grid" data-bench-position>
    @php
        $legacyBench = $visual['bench_position'] ?? 'long';
        $legacySides = ['long_1' => in_array($legacyBench, ['long', 'both']) ? (($court['hoops_count'] ?? 2) == 1 ? 1 : 2) : 0, 'long_2' => 0];
        foreach ([1, 2] as $end) {
            $legacySides['end_'.$end] = in_array($legacyBench, ['short', 'both'])
                ? (($court['hoops_count'] ?? 2) == 1 && $end == 2 ? 0 : 2)
                : ($legacyBench === 'short_end_'.$end ? 2 : (str_starts_with($legacyBench, 'short_end_'.$end.'_') ? 1 : 0));
        }
    @endphp
    @php
        $defaultSeatType = $visual['seat_type'] ?? 'bench';
        $chair = $defaultSeatType === 'chair';
    @endphp
    <label>Тип сидений по умолчанию
        <select name="{{ $prefix }}[seat_type]">
            <option value="bench" @selected($defaultSeatType === 'bench')>Скамейки</option>
            <option value="chair" @selected($chair)>Стулья</option>
            <option value="roll" @selected($defaultSeatType === 'roll')>Рулоны настила</option>
        </select>
    </label>
    <label>Цвет
        <select name="{{ $prefix }}[seat_color_mode]">
            <option value="two" @selected(($visual['seat_color_mode'] ?? 'two') === 'two')>Двойной</option>
            <option value="single" @selected(($visual['seat_color_mode'] ?? 'two') === 'single')>Одинарный</option>
        </select>
    </label>
    <label>Цвет скамеек и стульев
        <input type="color" name="{{ $prefix }}[seat_color]" value="{{ $visual['seat_color'] ?? ($chair ? '#171717' : '#9f7753') }}">
    </label>
    <label data-seat-frame-color>Цвет конструкции
        <input type="color" name="{{ $prefix }}[seat_frame_color]" value="{{ $visual['seat_frame_color'] ?? ($chair ? '#171717' : '#b9c0c5') }}">
    </label>
    <label>Цвет рулонов настила
        <input type="color" name="{{ $prefix }}[roll_color]" value="{{ $visual['roll_color'] ?? '#66757c' }}">
    </label>
    @if(isset($visual['bench_position']))
        <input type="hidden" name="{{ $prefix }}[bench_position]" value="{{ $legacyBench }}">
    @endif
    @foreach(['long_1' => 'Длинная сторона 1', 'long_2' => 'Длинная сторона 2', 'end_1' => 'Торец 1', 'end_2' => 'Торец 2'] as $side => $caption)
        @php
            $enabled = $visual['bench_sides'][$side]['enabled'] ?? ($legacySides[$side] > 0);
            $count = $visual['bench_sides'][$side]['count'] ?? max(1, $legacySides[$side]);
            $sideType = $visual['bench_sides'][$side]['type'] ?? 'inherit';
        @endphp
        <label class="venue-r5-check">
            <input type="hidden" name="{{ $prefix }}[bench_sides][{{ $side }}][enabled]" value="0">
            <input type="checkbox" name="{{ $prefix }}[bench_sides][{{ $side }}][enabled]" value="1" @checked($enabled)>
            <span>{{ $caption }}</span>
        </label>
        <label>Тип сидений · {{ $caption }}
            <select name="{{ $prefix }}[bench_sides][{{ $side }}][type]">
                <option value="inherit" @selected($sideType === 'inherit')>По умолчанию</option>
                <option value="bench" @selected($sideType === 'bench')>Скамейки</option>
                <option value="chair" @selected($sideType === 'chair')>Стулья</option>
                <option value="roll" @selected($sideType === 'roll')>Рулоны настила</option>
            </select>
        </label>
        <label>Количество групп сидений
            <select name="{{ $prefix }}[bench_sides][{{ $side }}][count]">
                <option value="1" @selected($count == 1)>Одна</option>
                <option value="2" @selected($count == 2)>Две</option>
            </select>
        </label>
        <label data-chair-side="{{ $side }}">Стульев в группе · {{ $caption }}
            <select name="{{ $prefix }}[bench_sides][{{ $side }}][chair_count]">
                @foreach(range(1,5) as $quantity)
                    <option value="{{ $quantity }}" @selected(($visual['bench_sides'][$side]['chair_count'] ?? 3) == $quantity)>{{ $quantity }}</option>
                @endforeach
            </select>
        </label>
        <label data-chair-side="{{ $side }}">Расстояние между стульями, м
            <input type="number" min="0.10" max="1" step="0.05" name="{{ $prefix }}[bench_sides][{{ $side }}][chair_spacing]" value="{{ $visual['bench_sides'][$side]['chair_spacing'] ?? 0.20 }}">
        </label>
    @endforeach
</div>
@foreach(['end_1' => 'Торец 1', 'end_2' => 'Торец 2'] as $side => $caption)
    <label class="venue-r5-check" data-indoor-field>
        <input type="hidden" name="{{ $prefix }}[protection_nets][{{ $side }}]" value="0">
        <input type="checkbox" name="{{ $prefix }}[protection_nets][{{ $side }}]" value="1" @checked($visual['protection_nets'][$side] ?? false)>
        <span>Защитная сетка над сиденьями · {{ $caption }}</span>
    </label>
    @php($netSettings = $visual['protection_net_settings'][$side] ?? [])
    <div class="venue-r5-wide venue-r5-grid" data-net-settings="{{ $side }}">
        <label>Цвет сетки
            <input type="color" name="{{ $prefix }}[protection_net_settings][{{ $side }}][color]" value="{{ $netSettings['color'] ?? '#50321f' }}">
        </label>
        <label>Нижний край от пола, м
            <input type="number" min="1.5" max="29" step="0.05" name="{{ $prefix }}[protection_net_settings][{{ $side }}][bottom_meters]" value="{{ $netSettings['bottom_meters'] ?? 2.5 }}">
        </label>
        <label>Ширина, % от торца
            <input type="number" min="10" max="100" step="1" name="{{ $prefix }}[protection_net_settings][{{ $side }}][width_percent]" value="{{ $netSettings['width_percent'] ?? 75 }}">
        </label>
        <label>Высота по вертикали, м
            <input type="number" min="0.5" max="30" step="0.05" name="{{ $prefix }}[protection_net_settings][{{ $side }}][height_meters]" value="{{ $netSettings['height_meters'] ?? '' }}" placeholder="До потолка">
        </label>
        <label>Положение слева направо, %
            <input type="number" min="0" max="100" step="1" name="{{ $prefix }}[protection_net_settings][{{ $side }}][position_percent]" value="{{ $netSettings['position_percent'] ?? 50 }}">
        </label>
    </div>
@endforeach
</div>
    </details>
    <details class="venue-r5-settings venue-court-entry__equipment"><summary>05 · Дополнительное оснащение</summary>
        <div class="venue-r5-grid">@foreach($courtAmenities as $amenity)
    @if(!in_array($amenity->alias, $renderedAmenities, true))
        <label data-applicability="{{ $amenity->applies_to }}" class="switch-label" data-amenity-alias="{{ $amenity->alias }}">
            <input type="checkbox" name="initial_courts[{{ $index }}][amenity_ids][]" value="{{ $amenity->id }}"
                @checked(in_array((int) $amenity->id, $selected, true))>
            <span>{{ $amenity->name }}</span>
        </label>
    @endif
@endforeach</div>
    </details>
</div>
