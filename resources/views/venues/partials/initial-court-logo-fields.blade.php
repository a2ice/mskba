@php($logo = (array) ($visual['center_logo'] ?? []))
<details class="venue-r5-wall venue-r5-wide" data-logo-group>
    <summary>Центральный логотип</summary>
    <div class="venue-r5-grid">
        <label class="venue-r5-check venue-r5-wide">
            <input type="hidden" name="{{ $prefix }}[center_logo][enabled]" value="0">
            <input type="checkbox" data-logo-enabled name="{{ $prefix }}[center_logo][enabled]" value="1" @checked($logo['enabled'] ?? false)>
            <span>Показывать логотип</span>
        </label>
        <label class="venue-r5-wide" data-logo-option>Изображение
            <input type="file" data-logo-file data-existing-url="{{ isset($mediaUrls) ? ($mediaUrls->get('court_center_logo')?->publicUrl() ?? '') : '' }}" name="initial_courts[{{ $index }}][center_logo_image]" accept="image/png,image/webp,image/jpeg">
            <small>PNG, WebP или JPEG до 5 МБ. Прозрачность сохраняется.</small>
        </label>
        <label data-logo-option>Фон круга
            <span class="select-control"><select name="{{ $prefix }}[center_logo][background_mode]">
                <option value="transparent" @selected(($logo['background_mode'] ?? 'transparent') === 'transparent')>Без фона</option>
                <option value="solid" @selected(($logo['background_mode'] ?? '') === 'solid')>Цветной</option>
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label class="venue-r5-color" data-logo-solid>Цвет фона<input type="color" name="{{ $prefix }}[center_logo][background_color]" value="{{ $logo['background_color'] ?? '#ffffff' }}"></label>
        <label data-logo-option>Диаметр круга, м<input type="number" step=".1" min=".5" max="20" name="{{ $prefix }}[center_logo][circle_size]" value="{{ $logo['circle_size'] ?? 3.6 }}"></label>
        <label data-logo-option>Масштаб, %<input type="number" step="1" min="25" max="300" name="{{ $prefix }}[center_logo][logo_scale]" value="{{ $logo['logo_scale'] ?? 100 }}"></label>
        <label class="venue-r5-wide" data-logo-option>Поворот, ° <output data-logo-angle>{{ $logo['rotation_deg'] ?? 0 }}</output>
            <input type="range" min="-180" max="180" step="1" name="{{ $prefix }}[center_logo][rotation_deg]" value="{{ $logo['rotation_deg'] ?? 0 }}">
        </label>
        <label class="venue-r5-check venue-r5-wide" data-logo-option>
            <input type="hidden" name="{{ $prefix }}[center_logo][allow_overflow]" value="0">
            <input type="checkbox" name="{{ $prefix }}[center_logo][allow_overflow]" value="1" @checked($logo['allow_overflow'] ?? true)>
            <span>Разрешить выход за пределы круга</span>
        </label>
    </div>
</details>
