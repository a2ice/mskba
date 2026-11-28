            <div class="quick-event-dialog__field" data-quick-venue-field>
                <label for="{{ $venueSelectorId }}-search">Площадка @unless($venuePublishRequired ?? false)<small>(необязательно)</small>@endunless</label>
                <div class="quick-event-dialog__venue-selector predictive-search__input-wrap" data-quick-venue-selector data-search-url="{{ route('venues.search') }}" data-confirmed-only="1">
                    <input id="{{ $venueSelectorId }}-search" class="predictive-search__input" type="search" data-draft-error-field="venue_id" @if($venuePublishRequired ?? false) data-publish-required @endif autocomplete="off"
                        placeholder="Название, адрес или метро" role="combobox" aria-autocomplete="list"
                        aria-expanded="false" aria-controls="{{ $venueSelectorId }}-results"
                        value="{{ $venueSelectorSelected?->name ?? '' }}" data-quick-venue-search>
                    <input type="hidden" name="venue_id" value="{{ $venueSelectorSelectedId ?: '' }}" data-quick-venue>
                    <button type="button" class="quick-event-dialog__venue-clear predictive-search__control" data-quick-venue-clear
                        aria-label="Очистить площадку" @if(!$venueSelectorSelected) hidden @endif></button>
                    <div id="{{ $venueSelectorId }}-results" class="quick-event-dialog__venue-results predictive-search__list" role="listbox"
                        data-quick-venue-results hidden></div>
                </div>
                <p class="quick-event-dialog__hint" data-quick-venue-message role="status" hidden></p>
                <button type="button" class="quick-event-dialog__venue-map-link" data-quick-venue-map-open>Выбрать на карте</button>
            </div>
