@php
    $selected = array_map('intval', (array) ($court['amenity_ids'] ?? []));
    $environment = (string) ($court['environment'] ?? '');
    $appThemeSelects = (bool) ($useAppSelects ?? false);
@endphp
<fieldset class="venue-court-entry" data-court-entry data-index="{{ $index }}">
    <legend data-court-caption>{{ $court['name'] ?? 'Зал / корт' }}</legend>
    @if($useWizard ?? false)
        @include('venues.partials.initial-court-visual-fields')
    @else
    @if($useWizard ?? false)<div class="venue-wizard__court-layout">@endif
    <div class="venue-court-entry__grid">
        <label>Название *
            <input name="initial_courts[{{ $index }}][name]" required minlength="2" maxlength="120"
                value="{{ $court['name'] ?? '' }}" placeholder="Например: Корт 1">
        </label>
        @if($useWizard ?? false)
            <fieldset class="venue-wizard__segments" data-segment-field>
                <legend>Тип зоны *</legend>
                <div>
                    @foreach(['outdoor' => 'Уличный корт', 'indoor' => 'Крытый зал'] as $value => $caption)
                        <label><input type="radio" name="initial_courts[{{ $index }}][environment]" value="{{ $value }}" required data-court-environment @checked($environment === $value)><span>{{ $caption }}</span></label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="venue-wizard__segments" data-segment-field>
                <legend>Количество колец</legend>
                <div>
                    @foreach([1 => '1 кольцо', 2 => '2 кольца'] as $value => $caption)
                        <label><input type="radio" name="initial_courts[{{ $index }}][hoops_count]" value="{{ $value }}" @checked((int) ($court['hoops_count'] ?? 2) === $value)><span>{{ $caption }}</span></label>
                    @endforeach
                </div>
            </fieldset>
        @else
        <label>Тип *
            @if($appThemeSelects)<span class="select-control">@endif
            <select name="initial_courts[{{ $index }}][environment]" required data-court-environment>
                <option value="">Выберите тип</option>
                <option value="indoor" @selected($environment === 'indoor')>Крытый зал</option>
                <option value="outdoor" @selected($environment === 'outdoor')>Уличный корт</option>
            </select>
            @if($appThemeSelects)
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>@endif
        </label>
        <label>Количество колец
            @if($appThemeSelects)<span class="select-control">@endif
            <select name="initial_courts[{{ $index }}][hoops_count]">
                <option value="1" @selected((int) ($court['hoops_count'] ?? 2) === 1)>1</option>
                <option value="2" @selected((int) ($court['hoops_count'] ?? 2) === 2)>2</option>
            </select>
            @if($appThemeSelects)
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>@endif
        </label>
        @endif
        <label>Покрытие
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
        </label>
        @if($useWizard ?? false)
            @php
                $length = $court['length_meters'] ?? null;
                $width = $court['width_meters'] ?? null;
                $presets = ['28x15' => '28 × 15 м — FIBA', '14x15' => '14 × 15 м — половина площадки',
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
            <div data-court-dimension-fields class="venue-wizard__dimensions">
                <label>Длина, м<input type="number" step="0.01" min="1" max="200" inputmode="decimal" name="initial_courts[{{ $index }}][length_meters]" data-court-length value="{{ $length }}"></label>
                <label>Ширина, м<input type="number" step="0.01" min="1" max="200" inputmode="decimal" name="initial_courts[{{ $index }}][width_meters]" data-court-width value="{{ $width }}"></label>
            </div>
        @endif
    </div>
    <fieldset class="venue-court-entry__equipment">
        <legend>Оснащение зала / корта</legend>
        <div class="venue-court-entry__choices">
            @foreach($courtAmenities as $amenity)
                <label data-applicability="{{ $amenity->applies_to }}" @if($useWizard ?? false) class="switch-label" data-amenity-alias="{{ $amenity->alias }}" @endif>
                    <input type="checkbox" name="initial_courts[{{ $index }}][amenity_ids][]"
                        value="{{ $amenity->id }}" @checked(in_array((int) $amenity->id, $selected, true))>
                    <span>{{ $amenity->name }}</span>
                </label>
            @endforeach
        </div>
    </fieldset>
    @if($useWizard ?? false)</div>@endif
    @endif
    <button type="button" class="venue-court-entry__remove" data-court-remove>Удалить</button>
</fieldset>
