@php
    $wallLabels = ['long_1' => 'Длинная стена 1 (основная)', 'long_2' => 'Длинная стена 2', 'end_1' => 'Торцевая стена 1', 'end_2' => 'Торцевая стена 2'];
    $banner = (array) ($visual['banner'] ?? []);
    $scoreboard = (array) ($visual['scoreboard'] ?? []);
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
                @foreach(['none' => 'Без баннера', 'text' => 'Текст', 'image' => 'Изображение', 'event' => 'Мероприятие'] as $mode => $caption)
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
        <label class="venue-r5-wide" data-banner-enabled>Нижний край от пола, м
            <input type="number" step=".1" min="0" max="30" name="{{ $prefix }}[banner][bottom_meters]" value="{{ $banner['bottom_meters'] ?? '' }}" placeholder="Автоматически">
            <small>Пустое значение сохраняет прежнее автоматическое размещение.</small>
        </label>
        <label class="venue-r5-wide" data-banner-text>Текст<input type="text" maxlength="120" name="{{ $prefix }}[banner][text]" value="{{ $banner['text'] ?? '' }}"></label>
        <label class="venue-r5-wide" data-banner-event>Мероприятие
            @php
                $bannerEvents = isset($model) && $model instanceof \App\Modules\Venue\Domain\Models\VenueCourt
                    ? \App\Modules\Venue\Application\Services\CourtEventContent::forCourt($model) : [];
            @endphp
            <span class="select-control"><select data-banner-event-picker data-has-more="{{ count($bannerEvents) > 1 ? 1 : 0 }}" name="{{ $prefix }}[banner][event_id]">
                <option value="" data-event-content="{{ json_encode($bannerEvents[0] ?? null, JSON_UNESCAPED_UNICODE) }}">Автоматически — актуальное мероприятие</option>
                @foreach($bannerEvents as $event)
                    <option value="{{ $event['id'] }}" data-event-content="{{ json_encode($event, JSON_UNESCAPED_UNICODE) }}" @selected((int)($banner['event_id'] ?? 0) === $event['id'])>{{ $event['title'] }} · {{ $event['time'] }}</option>
                @endforeach
                @if(!empty($banner['event_id']) && !in_array((int)$banner['event_id'], array_column($bannerEvents, 'id'), true))
                    <option value="{{ (int)$banner['event_id'] }}" data-event-content="null" selected>Выбранное мероприятие недоступно</option>
                @endif
            </select></span>
            <small>При автоматическом выборе приоритет у текущего зала, затем у мероприятий без зала и остальных залов. Если актуальных событий нет, баннер не показывает вымышленные данные.</small>
        </label>
        <label data-banner-enabled>Фон
            <span class="select-control"><select data-banner-background name="{{ $prefix }}[banner][background_mode]">
                <option value="solid" @selected(($banner['background_mode'] ?? 'solid') === 'solid')>Цветной фон</option>
                <option value="transparent" @selected(($banner['background_mode'] ?? '') === 'transparent')>Без фона</option>
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label class="venue-r5-color" data-banner-solid>Цвет фона<input type="color" name="{{ $prefix }}[banner][background_color]" value="{{ $banner['background_color'] ?? '#ffffff' }}"></label>
        <label class="venue-r5-color" data-banner-text-color>Цвет текста<input type="color" name="{{ $prefix }}[banner][text_color]" value="{{ $banner['text_color'] ?? '#18212b' }}"></label>
        <label class="venue-r5-wide" data-banner-image>Изображение
            <input type="file" data-banner-file data-existing-url="{{ isset($mediaUrls) ? ($mediaUrls->get('court_banner')?->publicUrl() ?? '') : '' }}" name="initial_courts[{{ $index }}][banner_image]" accept="image/jpeg,image/png,image/webp">
            <small>JPEG, PNG или WebP, до 5 МБ. Для надписи или граффити без фона используйте PNG/WebP с прозрачностью.</small>
        </label>
        <p class="venue-r5-wide" data-banner-enabled>Баннер расположен на выбранной стене ниже окон. При пересечении с проёмом подбирается свободное место по горизонтали.</p>
    </div>
</details>

<details class="venue-r5-wide venue-r5-wall" data-indoor-field data-scoreboard-group>
    <summary>Табло</summary>
    <div class="venue-r5-grid">
        <label class="venue-r5-wide venue-r5-check">
            <input type="hidden" name="{{ $prefix }}[scoreboard][enabled]" value="0">
            <input type="checkbox" name="{{ $prefix }}[scoreboard][enabled]" value="1" data-scoreboard-enabled @checked($scoreboard['enabled'] ?? false)>
            <span>Электронное табло</span>
        </label>
        <label class="venue-r5-wide" data-scoreboard-option>Стена
            <span class="select-control"><select name="{{ $prefix }}[scoreboard][wall]">
                @foreach($wallLabels as $wallId => $wallLabel)
                    <option value="{{ $wallId }}" @selected(($scoreboard['wall'] ?? 'end_1') === $wallId)>{{ $wallLabel }}</option>
                @endforeach
            </select></span>
        </label>
        <label data-scoreboard-option>Ширина, м
            <input type="number" min=".3" max="20" step=".1" name="{{ $prefix }}[scoreboard][width_meters]" value="{{ $scoreboard['width_meters'] ?? 2.4 }}">
        </label>
        <label data-scoreboard-option>Высота, м
            <input type="number" min=".2" max="10" step=".1" name="{{ $prefix }}[scoreboard][height_meters]" value="{{ $scoreboard['height_meters'] ?? 1.2 }}">
        </label>
        <label data-scoreboard-option>Нижний край от пола, м
            <input type="number" min="0" max="30" step=".1" name="{{ $prefix }}[scoreboard][bottom_meters]" value="{{ $scoreboard['bottom_meters'] ?? 4 }}">
        </label>
        <label class="venue-r5-wide" data-scoreboard-option>Положение слева направо — <output data-scoreboard-position>{{ $scoreboard['position_percent'] ?? 50 }}%</output>
            <input type="range" min="0" max="100" step="1" name="{{ $prefix }}[scoreboard][position_percent]" value="{{ $scoreboard['position_percent'] ?? 50 }}">
        </label>
    </div>
</details>


@php
    $infoTable = (array) ($visual['information_table'] ?? []);
    $statisticAppearance = \App\Modules\Venue\Application\Services\VenueCourtVisualConfiguration::statisticAppearance($infoTable);
@endphp
<details class="venue-r5-wide venue-r5-wall" data-indoor-field data-information-table>
    <summary>Столик и статист</summary>
    <div class="venue-r5-grid">
        <label class="venue-r5-wide venue-r5-check">
            <input type="hidden" name="{{ $prefix }}[information_table][enabled]" value="0">
            <input type="checkbox" name="{{ $prefix }}[information_table][enabled]" value="1" data-table-enabled @checked($infoTable['enabled'] ?? false)>
            <span>Установить столик</span>
        </label>
        <label class="venue-r5-wide" data-table-option>Стена
            <span class="select-control"><select name="{{ $prefix }}[information_table][wall]">
                @foreach($wallLabels as $wallId => $wallLabel)
                    <option value="{{ $wallId }}" @selected(($infoTable['wall'] ?? 'long_1') === $wallId)>{{ $wallLabel }}</option>
                @endforeach
            </select></span>
        </label>
        <label class="venue-r5-wide" data-table-option>Положение слева направо — <output data-table-position>{{ $infoTable['position_percent'] ?? 50 }}%</output>
            <input type="range" min="0" max="100" step="1" name="{{ $prefix }}[information_table][position_percent]" value="{{ $infoTable['position_percent'] ?? 50 }}">
        </label>
        <label class="venue-r5-wide venue-r5-check" data-table-option>
            <input type="hidden" name="{{ $prefix }}[information_table][statistic]" value="0">
            <input type="checkbox" name="{{ $prefix }}[information_table][statistic]" value="1" data-table-statistic @checked($infoTable['statistic'] ?? false)>
            <span>Статист за столиком</span>
        </label>
        <label data-statistic-option>Внешность статиста
            <span class="select-control"><select name="{{ $prefix }}[information_table][appearance_fixed]">
                <option value="0" @selected(!($infoTable['appearance_fixed'] ?? false))>Автоматическая на сессию</option>
                <option value="1" @selected($infoTable['appearance_fixed'] ?? false)>Закреплённая</option>
            </select></span>
        </label>
        <label data-statistic-option>Вариант лица
            <span class="select-control"><select name="{{ $prefix }}[information_table][face_variant]">
                <option value="0" @selected(($infoTable['face_variant'] ?? 0) == 0)>1</option>
                <option value="1" @selected(($infoTable['face_variant'] ?? 0) == 1)>2</option>
                <option value="2" @selected(($infoTable['face_variant'] ?? 0) == 2)>3 (женское)</option>
            </select></span>
        </label>
        <label data-statistic-option>Цвет футболки закреплённого статиста
            <input type="text" placeholder="#a96a42" name="{{ $prefix }}[information_table][shirt_color]" value="{{ $infoTable['shirt_color'] ?? '' }}">
        </label>
        <label data-statistic-option>Персонаж
            <span class="select-control"><select data-statistic-gender name="{{ $prefix }}[information_table][gender]">
                <option value="female" @selected(($infoTable['gender'] ?? 'female') === 'female')>Девушка</option>
                <option value="male" @selected(($infoTable['gender'] ?? '') === 'male')>Парень</option>
            </select></span>
        </label>
        <label data-statistic-option>Рост, см — <output data-statistic-value="height">{{ $statisticAppearance['height'] }}</output>
            <input type="range" min="140" max="230" step="1" name="{{ $prefix }}[information_table][height]" value="{{ $statisticAppearance['height'] }}">
        </label>
        <label data-statistic-option>Вес, кг — <output data-statistic-value="weight">{{ $statisticAppearance['weight'] }}</output>
            <input type="range" min="45" max="180" step="1" name="{{ $prefix }}[information_table][weight]" value="{{ $statisticAppearance['weight'] }}">
        </label>
        <label data-statistic-option>Оттенок кожи
            <span class="select-control"><select name="{{ $prefix }}[information_table][skin_tone]">
                @foreach(['porcelain'=>'Очень светлый','light'=>'Светлый','warm'=>'Тёплый','tan'=>'Загорелый','brown'=>'Смуглый','deep'=>'Тёмный'] as $value=>$label)
                    <option value="{{ $value }}" @selected($statisticAppearance['skin_tone'] === $value)>{{ $label }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label data-statistic-option>Цвет волос
            <span class="select-control"><select name="{{ $prefix }}[information_table][hair_color]">
                @foreach(['black'=>'Чёрный','dark_brown'=>'Тёмно-каштановый','brown'=>'Каштановый','blond'=>'Светлый','ginger'=>'Рыжий','gray'=>'Седой'] as $value=>$label)
                    <option value="{{ $value }}" @selected($statisticAppearance['hair_color'] === $value)>{{ $label }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label data-statistic-option>Причёска
            <span class="select-control"><select data-statistic-hairstyle name="{{ $prefix }}[information_table][hairstyle]">
                @foreach(['male_bald'=>'Лысый','male_buzz'=>'Ёжик','male_short'=>'Короткие','male_curls'=>'Кудри','female_ponytail'=>'Хвост','female_short'=>'Короткие женские','female_bangs'=>'Длинные с чёлкой'] as $value=>$label)
                    <option value="{{ $value }}" @selected($statisticAppearance['hairstyle'] === $value)>{{ $label }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        @foreach([...\App\Modules\Identity\Domain\Support\PlayerCharacterAppearanceOptions::COURT_WARDROBE, 'chest_volume'=>['Размер груди',['small'=>'1','medium'=>'2','large'=>'3']]] as $wardrobeKey=>[$wardrobeTitle,$wardrobeValues])
        <label data-statistic-option>{{ $wardrobeTitle }}
            <span class="select-control"><select name="{{ $prefix }}[information_table][{{ $wardrobeKey }}]">
                @foreach($wardrobeValues as $value=>$label)
                    <option value="{{ $value }}" @selected(($statisticAppearance[$wardrobeKey]??null)===$value)>{{ $label }}</option>
                @endforeach
            </select></span>
        </label>
        @endforeach
        <label data-statistic-option>Головной убор
            <span class="select-control"><select name="{{ $prefix }}[information_table][headwear]">
                @foreach(['auto'=>'Авто · 15 декабря — 15 января', 'none'=>'Без головного убора', 'cap'=>'Кепка козырьком назад', 'santa'=>'Шапка Санта-Клауса'] as $value=>$label)
                    <option value="{{ $value }}" @selected($statisticAppearance['headwear'] === $value)>{{ $label }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
            <small>В режиме «Авто» статист носит шапку Санта-Клауса с 15 декабря по 15 января включительно, в остальное время — без головного убора.</small>
        </label>
        <label data-statistic-beard @if($statisticAppearance['gender'] === 'female') hidden @endif>Борода и усы
            <span class="select-control"><select name="{{ $prefix }}[information_table][facial_hair]" @disabled($statisticAppearance['gender'] === 'female')>
                @foreach(['none'=>'Без бороды','short_beard'=>'Короткая борода','full_beard'=>'Полная борода','goatee'=>'Эспаньолка','mustache'=>'Усы'] as $value=>$label)
                    <option value="{{ $value }}" @selected($statisticAppearance['facial_hair'] === $value)>{{ $label }}</option>
                @endforeach
            </select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
        </label>
        <label data-statistic-option>Контекст
            <span class="select-control"><select data-statistic-context name="{{ $prefix }}[information_table][context]">
                <option value="event" @selected(($infoTable['context'] ?? 'event') === 'event')>Мероприятия площадки</option>
                <option value="advertising" @selected(($infoTable['context'] ?? '') === 'advertising')>Реклама на баннере</option>
            </select></span>
        </label>
        <label class="venue-r5-wide" data-statistic-advertising>Информация о рекламе
            <textarea maxlength="1000" rows="3" name="{{ $prefix }}[information_table][advertising_text]">{{ $infoTable['advertising_text'] ?? '' }}</textarea>
            <small>Если не заполнено, статист использует текст баннера, когда он доступен.</small>
        </label>
        <label class="venue-r5-wide" data-table-option>Листовки
            <span class="select-control"><select data-flyer-mode name="{{ $prefix }}[information_table][flyer_mode]">
                @foreach(['none'=>'Нет','events'=>'Мероприятия','text'=>'Свой текст'] as $mode=>$label)
                    <option value="{{ $mode }}" @selected(($infoTable['flyer_mode'] ?? 'none') === $mode)>{{ $label }}</option>
                @endforeach
            </select></span>
        </label>
        <label class="venue-r5-wide" data-flyer-events>Мероприятие для листовок
            @php
                $flyerEvents = $bannerEvents;
                $flyerItems = \App\Modules\Venue\Application\Services\CourtLeafletContent::items(['flyer_mode'=>'events'], $flyerEvents);
            @endphp
            <span class="select-control"><select data-flyer-picker name="{{ $prefix }}[information_table][flyer_event_id]">
                <option value="">Все актуальные мероприятия</option>
                @foreach($flyerEvents as $event)
                    <option value="{{ $event['id'] }}" @selected((int)($infoTable['flyer_event_id'] ?? 0) === $event['id'])>{{ $event['title'] }} · {{ $event['time'] }}</option>
                @endforeach
                @if(!empty($infoTable['flyer_event_id']) && !in_array((int)$infoTable['flyer_event_id'], array_column($flyerEvents,'id'),true))
                    <option value="{{ (int)$infoTable['flyer_event_id'] }}" selected>Выбранное мероприятие недоступно</option>
                @endif
            </select></span>
            <script type="application/json" data-flyer-items>{!! json_encode($flyerItems, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>
            <small>Для каждого мероприятия на столе своя стопка. Если мероприятий больше десяти, остальные можно выбрать при чтении. При отсутствии событий столик остаётся пустым.</small>
        </label>
        <label class="venue-r5-wide" data-flyer-text>Заголовок листовки
            <input maxlength="100" name="{{ $prefix }}[information_table][flyer_title]" value="{{ $infoTable['flyer_title'] ?? '' }}">
        </label>
        <label class="venue-r5-wide" data-flyer-text>Текст листовки
            <textarea maxlength="1200" rows="4" name="{{ $prefix }}[information_table][flyer_text]">{{ $infoTable['flyer_text'] ?? '' }}</textarea>
        </label>
        <p class="venue-r5-wide" data-table-option>Столик размещается у выбранной стены; при пересечении с сиденьями отодвигается внутрь зала, не перекрывая проходы.</p>
    </div>
</details>
