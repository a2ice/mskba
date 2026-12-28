@php
    $adjacent = (array) ($adjacent ?? []);
    $mode = $adjacent['mode'] ?? ($adjacentIndoor ? 'room' : 'outdoor');
@endphp
<div class="venue-r5-wide venue-r5-grid" data-adjacent-area @if($adjacentPrimary ?? false) data-adjacent-primary @endif>
    <strong class="venue-r5-wide">Прилегающая территория</strong>
    <label class="venue-r5-wide">Тип пространства за проёмом
        <select name="{{ $adjacentPrefix }}[mode]" data-adjacent-mode>
            @foreach(['room'=>'Простое помещение','outdoor'=>'Улица','none'=>'Не показывать (старый вид)'] as $value=>$label)
                <option value="{{ $value }}" @selected($mode === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="venue-r5-wide venue-r5-check" data-adjacent-overview>
        <input type="hidden" name="{{ $adjacentPrefix }}[show_overview]" value="0">
        <input type="checkbox" name="{{ $adjacentPrefix }}[show_overview]" value="1" @checked($adjacent['show_overview'] ?? false)>
        <span>Показывать прилегающую зону на общем виде</span>
    </label>
    <label class="venue-r5-wide venue-r5-check" data-adjacent-outdoor>
        <input type="hidden" name="{{ $adjacentPrefix }}[fence_enabled]" value="0">
        <input type="checkbox" name="{{ $adjacentPrefix }}[fence_enabled]" value="1" data-adjacent-fence @checked($adjacent['fence_enabled'] ?? true)>
        <span>Забор</span>
    </label>
    <label data-adjacent-fence-option>Отступ забора от выхода, м
        <input type="number" step=".1" min="2" max="12" name="{{ $adjacentPrefix }}[fence_offset_meters]" value="{{ $adjacent['fence_offset_meters'] ?? 4 }}">
    </label>
    <label data-adjacent-fence-option>Высота забора, м
        <input type="number" step=".1" min="2" max="3" name="{{ $adjacentPrefix }}[fence_height_meters]" value="{{ $adjacent['fence_height_meters'] ?? 2.5 }}">
    </label>
    <label class="venue-r5-wide" data-adjacent-fence-option>Расположение забора
        <select name="{{ $adjacentPrefix }}[fence_position]">
            @foreach(['front'=>'Напротив выхода (параллельно двери)','left'=>'Слева','right'=>'Справа','sides'=>'По обеим сторонам','three_sides'=>'Напротив и по обеим сторонам'] as $value=>$label)
                <option value="{{ $value }}" @selected(($adjacent['fence_position'] ?? 'front') === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <small>Лево и право указаны, если смотреть из зала в сторону проёма.</small>
    </label>
</div>
