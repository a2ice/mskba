@foreach(['three_point_color' => 'Цвет трёхочковой линии', 'key_line_color' => 'Цвет линий штрафной зоны'] as $color => $caption)
    <label data-marking-mode="{{ $color }}">{{ $caption }}
        <span class="select-control"><select name="{{ $prefix }}[{{ $color }}_mode]">
            <option value="inherit" @selected(!isset($visual[$color]))>Как у общей разметки</option>
            <option value="custom" @selected(isset($visual[$color]))>Свой цвет</option>
        </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
    </label>
    <label class="venue-r5-color" data-marking-color="{{ $color }}">{{ $caption }}
        <input type="color" name="{{ $prefix }}[{{ $color }}]" value="{{ $visual[$color] ?? $visual['line_color'] ?? '#ffffff' }}">
    </label>
@endforeach
<label data-free-throw-inner>Внутренний полукруг штрафной
    <span class="select-control"><select name="{{ $prefix }}[free_throw_inner]">
        <option value="solid" @selected(($visual['free_throw_inner'] ?? 'solid') === 'solid')>Сплошной</option>
        <option value="dashed" @selected(($visual['free_throw_inner'] ?? 'solid') === 'dashed')>Пунктирный</option>
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
</label>
<label class="venue-r5-wide" data-inner-marking>Дополнительная внутренняя разметка
    <span class="select-control"><select name="{{ $prefix }}[inner_marking]">
        @foreach(['none' => 'Нет', 'rectangle' => 'Прямоугольник', 'volleyball' => 'Волейбольная (с поперечными линиями)'] as $mode => $caption)
            <option value="{{ $mode }}" @selected(($visual['inner_marking'] ?? 'none') === $mode)>{{ $caption }}</option>
        @endforeach
    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
</label>
<label data-inner-marking-option>Длина, м<input type="number" step=".1" min="1" max="200" name="{{ $prefix }}[inner_marking_length]" value="{{ $visual['inner_marking_length'] ?? 18 }}"></label>
<label data-inner-marking-option>Ширина, м<input type="number" step=".1" min="1" max="200" name="{{ $prefix }}[inner_marking_width]" value="{{ $visual['inner_marking_width'] ?? 9 }}"></label>
<label class="venue-r5-color" data-inner-marking-option>Цвет дополнительной разметки<input type="color" name="{{ $prefix }}[inner_marking_color]" value="{{ $visual['inner_marking_color'] ?? '#d63b35' }}"></label>

<label>Время гостя в 3D-зале, мин
    <input type="number" min="0.5" max="5" step="any" inputmode="decimal"
           name="{{ $prefix }}[guest_minutes]" value="{{ $visual['guest_minutes'] ?? 1.5 }}">
</label>
