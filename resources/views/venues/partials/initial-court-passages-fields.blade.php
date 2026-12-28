<div class="venue-r5-wide venue-r5-grid" data-passage-list>
    <strong class="venue-r5-wide">Дополнительные проходы и помещения</strong>
    <p class="venue-r5-wide">На одной стене может быть несколько проёмов. Если позиции пересекаются, проёмы автоматически раздвигаются. Всего до восьми дополнительных проёмов.</p>
    <p class="venue-r5-wide" data-passage-warning role="status" hidden></p>
    @for($slot=0;$slot<8;$slot++)
        @php
            $passage = $visual['passages'][$slot] ?? [];
            $passagePrefix = $prefix.'[passages]['.$slot.']';
            $type = $passage['type'] ?? 'none';
        @endphp
        <details class="venue-r5-wide venue-r5-settings" data-passage-slot="{{ $slot }}" @if($type !== 'none') open @endif>
            <summary>Проём {{ $slot + 1 }}</summary>
            <div class="venue-r5-grid">
                <label class="venue-r5-wide">Назначение
                    <select name="{{ $passagePrefix }}[type]" data-passage-type>
                        @foreach(['none'=>'Нет','exit'=>'Вход / выход','passage'=>'Проход в другой зал','locker_men'=>'Мужская раздевалка','locker_women'=>'Женская раздевалка','locker_shared'=>'Общая раздевалка','toilet'=>'Туалет','storage'=>'Подсобка'] as $value=>$label)
                            <option value="{{ $value }}" @selected($type === $value) @disabled($value === 'passage' && ($passageTargets ?? collect())->isEmpty() && $type !== 'passage')>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-passage-option>Стена
                    <select name="{{ $passagePrefix }}[wall]">
                        @foreach(['long_1'=>'Длинная сторона 1','long_2'=>'Длинная сторона 2','end_1'=>'Торец 1','end_2'=>'Торец 2'] as $value=>$label)
                            <option value="{{ $value }}" @selected(($passage['wall'] ?? 'long_1') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-passage-option>Положение, %
                    <input type="number" step="1" min="0" max="100" name="{{ $passagePrefix }}[position_percent]" value="{{ $passage['position_percent'] ?? 50 }}">
                </label>
                <label data-passage-option>Ширина, м
                    <input type="number" step=".1" min=".5" max="6" name="{{ $passagePrefix }}[width_meters]" value="{{ $passage['width_meters'] ?? 1.2 }}">
                </label>
                <label data-passage-option>Высота, м
                    <input type="number" step=".1" min=".8" max="5" name="{{ $passagePrefix }}[height_meters]" value="{{ $passage['height_meters'] ?? 2.1 }}">
                </label>
                <label class="venue-r5-check" data-passage-option>
                    <input type="hidden" name="{{ $passagePrefix }}[has_door]" value="0">
                    <input type="checkbox" name="{{ $passagePrefix }}[has_door]" value="1" @checked($passage['has_door'] ?? true)>
                    <span>Дверное полотно</span>
                </label>
                <label data-passage-option>Открывание при входе
                    <select name="{{ $passagePrefix }}[door_swing]">
                        @foreach(['auto'=>'Автоматически (как сейчас)','inward'=>'От себя, внутрь зала','outward'=>'На себя, наружу'] as $value=>$label)
                            <option value="{{ $value }}" @selected(($passage['door_swing'] ?? 'auto') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-passage-color-mode>Цвет двери
                    <span class="select-control"><select data-door-color-mode>
                        <option value="inherit" @selected(empty($passage['door_color']))>Как сейчас (авто)</option>
                        <option value="custom" @selected(!empty($passage['door_color']))>Свой цвет</option>
                    </select></span>
                </label>
                <label class="venue-r5-color" data-passage-color>Цвет полотна
                    <input type="color" name="{{ $passagePrefix }}[door_color]" value="{{ $passage['door_color'] ?? '#9da9ad' }}">
                </label>
                <label data-passage-target>Соседний зал
                    <select name="{{ $passagePrefix }}[target_court_id]">
                        <option value="">Выберите зал</option>
                        @foreach($passageTargets ?? [] as $target)
                            <option value="{{ $target->id }}" @selected(($passage['target_court_id'] ?? null) == $target->id)>{{ $target->publicName() }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-passage-option>Табличка
                    <select name="{{ $passagePrefix }}[sign_mode]" data-passage-sign>
                        @foreach(['none'=>'Нет','icon'=>'Иконка','text'=>'Текст','both'=>'Иконка и текст','hours'=>'График работы зала'] as $value=>$label)
                            <option value="{{ $value }}" @selected(($passage['sign_mode'] ?? 'none') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-passage-icon>Иконка
                    <select name="{{ $passagePrefix }}[sign_icon]">
                        @foreach(['entrance'=>'Вход','exit'=>'Выход','passage'=>'Проход','men'=>'Мужская','women'=>'Женская','locker'=>'Раздевалка','toilet'=>'Туалет','storage'=>'Подсобка','schedule'=>'Расписание','info'=>'Информация'] as $value=>$label)
                            <option value="{{ $value }}" @selected(($passage['sign_icon'] ?? 'info') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="venue-r5-wide" data-passage-text>Текст
                    <textarea name="{{ $passagePrefix }}[sign_text]" maxlength="500" rows="3">{{ $passage['sign_text'] ?? '' }}</textarea>
                </label>
                <label data-passage-font>Размер шрифта
                    <input type="number" min="12" max="72" name="{{ $passagePrefix }}[sign_font_size]" value="{{ $passage['sign_font_size'] ?? 28 }}">
                </label>
                @include('venues.partials.initial-court-adjacent-fields', ['adjacent' => $passage['adjacent'] ?? [], 'adjacentPrefix' => $passagePrefix.'[adjacent]', 'adjacentIndoor' => true, 'adjacentPrimary' => false])
            </div>
        </details>
    @endfor
</div>
