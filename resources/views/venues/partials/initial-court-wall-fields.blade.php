@php
    $wallLabels = ['long_1' => 'Длинная стена 1 (основная)', 'long_2' => 'Длинная стена 2', 'end_1' => 'Торцевая стена 1', 'end_2' => 'Торцевая стена 2'];
    $banner = (array) ($visual['banner'] ?? []);
@endphp
<div class="venue-r5-wide venue-r5-wall-editor" data-indoor-field>
    <p>Остальные стены наследуют цвета и разделение основной стены, пока не выбрана индивидуальная настройка.</p>
    @foreach($wallLabels as $wallId => $wallLabel)
        @php
            $wall = (array) ($visual['walls'][$wallId] ?? []);
            $wallPrefix = $prefix.'[walls]['.$wallId.']';
            $baseColor = $visual['wall_color'] ?? '#b9c6c7';
        @endphp
        <details class="venue-r5-wall" data-wall-group="{{ $wallId }}" @if($wallId === 'long_1') open @endif>
            <summary>{{ $wallLabel }}</summary>
            <div class="venue-r5-grid">
                <label class="venue-r5-wide">Оформление
                    <span class="select-control"><select data-wall-mode name="{{ $wallPrefix }}[mode]">
                        @if($wallId !== 'long_1')<option value="inherit" @selected(($wall['mode'] ?? 'inherit') === 'inherit')>Как у основной стены</option>@endif
                        <option value="single" @selected(($wall['mode'] ?? ($wallId === 'long_1' ? 'single' : 'inherit')) === 'single')>Один цвет</option>
                        <option value="two" @selected(($wall['mode'] ?? '') === 'two')>Два цвета</option>
                    </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
                </label>
                <label class="venue-r5-color" data-wall-bottom>Основной / нижний цвет
                    <input type="color" name="{{ $wallPrefix }}[bottom_color]" value="{{ $wall['bottom_color'] ?? $baseColor }}">
                </label>
                <label class="venue-r5-color" data-wall-two>Верхний цвет
                    <input type="color" name="{{ $wallPrefix }}[top_color]" value="{{ $wall['top_color'] ?? '#f2f2ef' }}">
                </label>
                <label class="venue-r5-wide" data-wall-two>Нижняя часть — <output data-wall-percent>{{ $wall['bottom_percent'] ?? 40 }}%</output>
                    <input type="range" min="1" max="99" step="1" name="{{ $wallPrefix }}[bottom_percent]" value="{{ $wall['bottom_percent'] ?? 40 }}">
                </label>
            </div>
        </details>
    @endforeach
</div>
<details class="venue-r5-wide venue-r5-wall" data-indoor-field data-banner-group>
    <summary>Баннер на стене</summary>
    <div class="venue-r5-grid">
        <label class="venue-r5-wide">Тип баннера
            <span class="select-control"><select data-banner-mode name="{{ $prefix }}[banner][mode]">
                @foreach(['none' => 'Без баннера', 'text' => 'Текст', 'image' => 'Изображение'] as $mode => $caption)
                    <option value="{{ $mode }}" @selected(($banner['mode'] ?? 'none') === $mode)>{{ $caption }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label class="venue-r5-wide" data-banner-enabled>Стена
            <span class="select-control"><select name="{{ $prefix }}[banner][wall]">
                @foreach($wallLabels as $wallId => $wallLabel)
                    <option value="{{ $wallId }}" @selected(($banner['wall'] ?? 'long_1') === $wallId)>{{ $wallLabel }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label data-banner-enabled>Ширина, м<input type="number" step=".1" min=".1" max="200" name="{{ $prefix }}[banner][width_meters]" value="{{ $banner['width_meters'] ?? 4 }}"></label>
        <label data-banner-enabled>Высота, м<input type="number" step=".1" min=".1" max="30" name="{{ $prefix }}[banner][height_meters]" value="{{ $banner['height_meters'] ?? 1 }}"></label>
        <label class="venue-r5-wide" data-banner-text>Текст<input type="text" maxlength="120" name="{{ $prefix }}[banner][text]" value="{{ $banner['text'] ?? '' }}"></label>
        <label data-banner-enabled>Фон
            <span class="select-control"><select data-banner-background name="{{ $prefix }}[banner][background_mode]">
                <option value="solid" @selected(($banner['background_mode'] ?? 'solid') === 'solid')>Цветной фон</option>
                <option value="transparent" @selected(($banner['background_mode'] ?? '') === 'transparent')>Без фона</option>
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label class="venue-r5-color" data-banner-solid>Цвет фона<input type="color" name="{{ $prefix }}[banner][background_color]" value="{{ $banner['background_color'] ?? '#ffffff' }}"></label>
        <label class="venue-r5-color" data-banner-text>Текст<input type="color" name="{{ $prefix }}[banner][text_color]" value="{{ $banner['text_color'] ?? '#18212b' }}"></label>
        <label class="venue-r5-wide" data-banner-image>Изображение
            <input type="file" data-banner-file data-existing-url="{{ isset($mediaUrls) ? ($mediaUrls->get('court_banner')?->publicUrl() ?? '') : '' }}" name="initial_courts[{{ $index }}][banner_image]" accept="image/jpeg,image/png,image/webp">
            <small>JPEG, PNG или WebP, до 5 МБ. Для надписи или граффити без фона используйте PNG/WebP с прозрачностью.</small>
        </label>
        <p class="venue-r5-wide" data-banner-enabled>Баннер расположен по центру свободной части выбранной стены, ниже окон.</p>
    </div>
</details>
