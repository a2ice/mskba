@php
    $instance = $instance ?? 'venue-page';
    $useWizard = (bool) ($useWizard ?? false);
    $studio = (bool) ($studio ?? false);
    $types = $types ?? \App\Modules\Venue\Domain\Enums\VenueTypeEnum::cases();
    $metros = $metros ?? app(\App\Modules\Location\Application\UseCases\ListMetrostationsHandler::class)->handle();
@endphp
<form method="POST" action="{{ $studio ? '#' : route('venues.store') }}" enctype="multipart/form-data"
    class="app-venue-create" data-mskba-venue-create @if($useWizard) data-venue-wizard @endif @if($studio) data-venue-studio @endif data-success-url="{{ route('account.venues') }}">
    @csrf
    {{-- The landing displays only the promotion description in its hero; retain the shared banner for other callers. --}}
    @unless($useWizard)
    @php
        $venueCreationPromotions = $studio ? collect() : collect(app(\App\Modules\Promotions\Application\Queries\ResolveActivePromotions::class)
            ->forPlacement('venue_create'))
            ->where('reward_code', 'venue_first_approval');
    @endphp
    <div class="app-venue-create__notice">
        <p class="app-venue-create__help">Поля со звёздочкой обязательны. После добавления площадку можно дополнить и отправить на модерацию.</p>
        @foreach($venueCreationPromotions as $promotion)
            <div class="app-venue-create__promotion">
                <strong>{{ $promotion['title'] }}</strong>
                @if($promotion['description'])
                    <span>{{ $promotion['description'] }}</span>
                @endif
                @if($promotion['amount_caption'])
                    <span class="app-venue-create__promotion-amount">{{ $promotion['amount_caption'] }}</span>
                @endif
            </div>
        @endforeach
    </div>
    @endunless
    <input type="hidden" name="creation_role" value="contributor">
    @if($useWizard)
        <nav class="venue-wizard__steps" data-wizard-nav hidden aria-label="Шаги добавления площадки">
            @foreach(['Конфигурация', 'Расположение', 'Детали', 'Проверка'] as $step => $label)
                <button type="button" class="venue-wizard__step" data-wizard-go="{{ $step }}"><span>0{{ $step + 1 }}</span> {{ $label }}</button>
            @endforeach
        </nav>
        <div class="venue-r5-workspace" data-workspace>
            <section class="venue-r5-preview" data-scene-sticky aria-label="Предпросмотр игровой зоны">
                <div class="venue-r5-preview-top">
                    <span class="select-control" data-preview-picker hidden><select data-preview-zone aria-label="Активная игровая зона"></select><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></span>
                    <button class="app-player-workspace__secondary venue-r5-fullscreen" data-preview-expand type="button" aria-label="На весь экран" aria-expanded="false">⛶</button>
                </div>
                <div class="venue-r5-preview-anchor" data-preview-anchor>
                    <svg data-court-placeholder viewBox="0 0 100 66" width="82" height="54" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="94" height="60" rx="4"/><path d="M50 3v60M3 19h18v28H3M97 19H79v28h18M3 9h6a24 24 0 0 1 0 48H3M97 9h-6a24 24 0 0 0 0 48h6"/><circle cx="50" cy="33" r="9"/><circle cx="21" cy="33" r="8"/><circle cx="79" cy="33" r="8"/></svg>
                </div>
                <div class="venue-r5-camera">
                    <label class="venue-r5-camera-angle"><strong>Ракурс</strong><span>Высоко <input type="range" min="0" max="1" step=".01" value="0" data-camera-angle aria-label="Высота камеры"> Низко</span></label>
                    <label class="switch-label"><input type="checkbox" data-camera-auto checked><span>Автовращение</span></label>
                </div>
            </section>
            <div class="venue-r5-config">
                <div class="venue-r5-body">
        <section data-wizard-step="0" class="venue-wizard__panel">
            <h2>Как выглядит игровая зона?</h2>
            @include('venues.partials.initial-courts', ['useAppSelects' => true, 'useWizard' => true])
        </section>
        <section data-wizard-step="1" class="venue-wizard__panel"><h2>Где находится площадка?</h2>
    @endif
    <fieldset class="app-venue-create__address" data-address-suggest data-address-proximity-url="{{ route('venues.proximity-check') }}">
        <legend>Адрес площадки *</legend>
        <div class="app-venue-create__address-actions">
            <button type="button" class="app-player-workspace__secondary" data-address-current-location
                data-address-reverse-url="{{ route('integrations.address-reverse') }}">Я на площадке</button>
            <button type="button" class="app-player-workspace__secondary" data-venue-address-manual>Ввести адрес</button>
        </div>
        <div class="address-suggest__input-wrap">
            <input name="location[raw_address]" type="search" data-address-suggest-input data-validation-label="Адрес площадки"
                data-address-suggest-url="{{ route('integrations.address-suggest') }}"
                value="{{ old('location.raw_address') }}" autocomplete="off" required
                placeholder="Начните вводить адрес и выберите вариант из подсказок">
            <button type="button" class="address-suggest__control" aria-label="Очистить адрес" data-address-clear hidden>×</button>
            <div data-address-suggest-list class="address-suggest__list d-none" role="listbox"></div>
        </div>
        <div class="app-venue-create__metro">Ближайшее метро: <span class="app-venue-create__metro-chips" data-address-metro-summary data-address-metro-badges>Подставится после выбора адреса</span></div>
        <span class="app-venue-create__warning" data-address-proximity-warning role="status" hidden></span>
        <span class="app-venue-create__error d-none" data-address-suggest-error role="alert"></span>
        <input type="hidden" name="location[address_selected]" value="" data-address-selected>
        <input type="hidden" name="location[city_id]" value="" data-address-city-id>
        <input type="hidden" name="location[district_id]" value="" data-address-district-id>
        <input type="hidden" name="location[city]" value="" data-address-city>
        <input type="hidden" name="location[street]" value="" data-address-street>
        <input type="hidden" name="location[building]" value="" data-address-building>
        <input type="hidden" name="location[postal_code]" value="" data-address-postal-code>
        <input type="hidden" name="location[latitude]" value="" data-address-latitude>
        <input type="hidden" name="location[longitude]" value="" data-address-longitude>
    </fieldset>
    <select class="app-venue-create__hidden-metro" name="location[metro_station_ids][]" multiple data-address-metro-select tabindex="-1" aria-hidden="true">
        @foreach($metros as $metro)
            <option value="{{ $metro->id }}" data-line-color="{{ preg_match('/\A#?[0-9A-Fa-f]{6}\z/D', (string) $metro->lineColor) ? '#'.ltrim((string) $metro->lineColor, '#') : '#64748b' }}">{{ $metro->name }}@if($metro->lineName) ({{ $metro->lineName }}) @endif</option>
        @endforeach
    </select>
    @if($useWizard)
        </section>
        <section data-wizard-step="2" class="venue-wizard__panel"><h2>Расскажи о площадке</h2>
    @endif
    <div class="app-venue-create__grid">
        <label class="app-venue-create__field">Название *
            <input name="name" type="text" maxlength="255" minlength="3" required placeholder="Название площадки" value="{{ old('name') }}">
        </label>
        <label class="app-venue-create__field">Тип *
            <span class="select-control">
                <select name="type" required>
                <option value="">Выберите тип</option>
                @foreach($types as $type)
                    <option value="{{ $type->value }}" @selected(old('type') === $type->value)>{{ $type->label() }}</option>
                @endforeach
                </select>
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>
        </label>
    </div>
    @if(!$useWizard)
        @include('venues.partials.initial-courts', ['useAppSelects' => true])
    @endif
    <div class="app-venue-create__grid">
        <label class="app-venue-create__field">Условия посещения
            <span class="select-control">
                <select name="access_type">
                <option value="unknown" @selected(old('access_type', 'unknown') === 'unknown')>Не знаю</option>
                <option value="free" @selected(old('access_type', 'unknown') === 'free')>Бесплатно</option>
                <option value="paid" @selected(old('access_type', 'unknown') === 'paid')>Платно</option>
                </select>
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </span>
        </label>
    </div>
    @if($useWizard)
        @include('venues.partials.initial-court-shared-amenities', ['useWizard' => true])
    @endif
    <label class="app-venue-create__field">Фото площадки (необязательно)
        <input type="file" name="photo" accept="image/png,image/jpeg,image/webp">
        <small>До 10 МБ, JPEG/PNG/WebP. При ошибке загрузки площадка останется в черновиках.</small>
    </label>
    <label class="app-venue-create__field">Краткое описание (необязательно)
        <textarea name="short_description" rows="2" maxlength="500" placeholder="Что полезно знать об этой площадке">{{ old('short_description') }}</textarea>
    </label>
    <label class="app-venue-create__field">Подробное описание (необязательно)
        <textarea name="full_description" rows="3" maxlength="10000">{{ old('full_description') }}</textarea>
    </label>
    @if($useWizard)
        </section>
        <section data-wizard-step="3" class="venue-wizard__panel" hidden>
            <h2>Всё верно?</h2>
            <p>Проверь данные перед добавлением.</p>
            <div class="venue-wizard__review" data-wizard-review></div>
            <p>После добавления площадку можно дополнить и отправить на модерацию.</p>
        </section>
    @endif
    @if($useWizard)</div>@endif
    <div class="app-venue-create__actions">
        @if($useWizard)
            <button type="button" class="app-player-workspace__secondary" data-wizard-back hidden>Назад</button>
            <span data-wizard-count hidden>Шаг 1 из 4</span>
            <button type="button" class="app-player-workspace__primary" data-wizard-next hidden>Продолжить →</button>
        @endif
        <button class="app-player-workspace__primary" type="submit" data-venue-submit @if($useWizard && !$studio && auth()->guest()) disabled @endif>Добавить площадку</button>
        @if($useWizard && !$studio)
            @guest
                <button type="button" hidden data-venue-auth-trigger data-auth-trigger data-auth-mode="login" data-auth-redirect="{{ request()->getRequestUri() }}">Войти</button>
                <noscript><p>Для продолжения без потери данных включите JavaScript или <a href="{{ route('login', ['redirect_to' => request()->getRequestUri()]) }}">войдите</a> перед заполнением.</p></noscript>
            @endguest
        @endif
        <p role="status" aria-live="polite" data-venue-create-status></p>
    </div>
    @if($useWizard)</div></div>@endif
</form>
