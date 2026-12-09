@php($entrance = (array) ($visual['entrance'] ?? []))
<label class="venue-r5-wide venue-r5-check" data-entrance-toggle>
    <input type="hidden" name="{{ $prefix }}[entrance][enabled]" value="0">
    <input type="checkbox" name="{{ $prefix }}[entrance][enabled]" value="1" data-entrance-enabled @checked($entrance['enabled'] ?? false)>
    <span>Вход в зал или ограждение</span>
</label>
<label class="venue-r5-wide" data-entrance-option>Сторона входа
    <span class="select-control"><select name="{{ $prefix }}[entrance][wall]">
        @foreach(['long_1' => 'Длинная сторона 1 (основная)', 'long_2' => 'Длинная сторона 2', 'end_1' => 'Торец 1', 'end_2' => 'Торец 2'] as $side => $caption)
            <option value="{{ $side }}" @selected(($entrance['wall'] ?? 'long_1') === $side)>{{ $caption }}</option>
        @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
</label>
<label data-entrance-option>Ширина проёма, м<input type="number" step=".1" min=".5" max="6" name="{{ $prefix }}[entrance][width_meters]" value="{{ $entrance['width_meters'] ?? 1.2 }}"></label>
<label data-entrance-option>Высота проёма, м<input type="number" step=".1" min=".8" max="5" name="{{ $prefix }}[entrance][height_meters]" value="{{ $entrance['height_meters'] ?? 2.1 }}"></label>
<label class="venue-r5-wide" data-entrance-option>Положение слева направо — <output data-entrance-position>{{ $entrance['position_percent'] ?? 50 }}%</output>
    <input type="range" min="0" max="100" step="1" name="{{ $prefix }}[entrance][position_percent]" value="{{ $entrance['position_percent'] ?? 50 }}">
    <small>Если смотреть на выбранную сторону изнутри площадки.</small>
</label>
