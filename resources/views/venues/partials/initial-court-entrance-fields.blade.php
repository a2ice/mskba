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

<label class="venue-r5-check" data-entrance-option>
    <input type="hidden" name="{{ $prefix }}[entrance][has_door]" value="0">
    <input type="checkbox" name="{{ $prefix }}[entrance][has_door]" value="1" @checked($entrance['has_door'] ?? true)>
    <span>Дверное полотно</span>
</label>
<label data-entrance-option>Открывание при входе
    <select name="{{ $prefix }}[entrance][door_swing]">
        @foreach(['auto'=>'Автоматически (как сейчас)','inward'=>'От себя, внутрь зала','outward'=>'На себя, наружу'] as $value=>$label)
            <option value="{{ $value }}" @selected(($entrance['door_swing'] ?? 'auto') === $value)>{{ $label }}</option>
        @endforeach
    </select>
</label>
<label data-entrance-option>Цвет двери
    <span class="select-control"><select data-door-color-mode>
        <option value="inherit" @selected(empty($entrance['door_color']))>Как сейчас (авто)</option>
        <option value="custom" @selected(!empty($entrance['door_color']))>Свой цвет</option>
    </select></span>
</label>
<label class="venue-r5-color" data-door-color>Цвет полотна
    <input type="color" name="{{ $prefix }}[entrance][door_color]" value="{{ $entrance['door_color'] ?? '#9da9ad' }}">
</label>
<label data-entrance-option>Табличка на двери
    <select name="{{ $prefix }}[entrance][sign_mode]">
        @foreach(['none'=>'Нет','icon'=>'Иконка','text'=>'Текст','both'=>'Иконка и текст','hours'=>'График работы зала'] as $mode=>$label)
            <option value="{{ $mode }}" @selected(($entrance['sign_mode'] ?? 'none') === $mode)>{{ $label }}</option>
        @endforeach
    </select>
</label>
<label data-door-sign-icon>Иконка
    <select name="{{ $prefix }}[entrance][sign_icon]">
        @foreach(['entrance'=>'Вход','exit'=>'Выход','passage'=>'Проход','men'=>'Мужская','women'=>'Женская','locker'=>'Раздевалка','toilet'=>'Туалет','storage'=>'Подсобка','schedule'=>'Расписание','info'=>'Информация'] as $icon=>$label)
            <option value="{{ $icon }}" @selected(($entrance['sign_icon'] ?? 'info') === $icon)>{{ $label }}</option>
        @endforeach
    </select>
</label>
<label class="venue-r5-wide" data-door-sign-text>Текст таблички
    <textarea name="{{ $prefix }}[entrance][sign_text]" maxlength="500" rows="3">{{ $entrance['sign_text'] ?? '' }}</textarea>
</label>
<label data-door-sign-font>Размер шрифта
    <input type="number" min="12" max="72" step="1" name="{{ $prefix }}[entrance][sign_font_size]" value="{{ $entrance['sign_font_size'] ?? 28 }}">
</label>

@include('venues.partials.initial-court-adjacent-fields', ['adjacent' => $entrance['adjacent'] ?? [], 'adjacentPrefix' => $prefix.'[entrance][adjacent]', 'adjacentIndoor' => $environment === 'indoor', 'adjacentPrimary' => true])
