    @php
        $courtAmenities = \App\Modules\Venue\Domain\Models\Amenity::query()
            ->where('scope', 'court')->where('is_active', true)->orderBy('sort_order')->get();
    @endphp
    @if(session('status'))
        <p role="status" class="text-sm">{{ session('status') }}</p>
    @endif
    @if(session('error') || $errors->any())
        <p role="alert" class="text-sm text-danger-600">{{ session('error') ?: $errors->first() }}</p>
    @endif
    <section class="court-visual-editor">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Тот же 3D-конфигуратор, что в личном кабинете. Изменения вступят в силу после сохранения.
        </p>
        <div wire:ignore class="backoffice-court-visual">
            <form class="venue-landing venue-r56-edit" data-venue-landing data-court-editor
                method="POST" enctype="multipart/form-data"
                action="{{ route('backoffice.venues.courts.visual.update', [$venue->routeIdentifier(), $court->routeIdentifier()]) }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="court_edit_version" value="{{ \App\Filament\Backoffice\Resources\Venues\Support\VenueCourtConditionFormState::version($court) }}">
                @if($embedded ?? false)<input type="hidden" name="embedded" value="1">@endif
                @include('venues.partials.court-configurator-edit', ['model' => $court])
                <div class="mt-4 flex flex-wrap gap-3">
                    <button class="court-visual-save" type="submit">Сохранить 3D-модель</button>
                    @unless($embedded ?? false)
                    <x-filament::button tag="a" color="gray" :href="\App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('edit', ['record' => $venue->id])">К настройкам площадки</x-filament::button>
                    @endunless
                </div>
            </form>
        </div>
    </section>
    <style>
        .court-visual-save{background:#b45309;color:#fff;border:0;border-radius:8px;padding:10px 16px;font-weight:600;cursor:pointer}
        .court-visual-editor{max-width:100%;min-width:0}
        .court-visual-editor>p{margin:0 0 12px}
        .backoffice-court-visual{--surface:#fff;--surface-raised:#f3f4f6;--bg:#fff;--text:#111827;--muted:#6b7280;--line:#d1d5db;--accent:#b45309;--on-accent:#fff;--control-line:#d1d5db}
        .dark .backoffice-court-visual{--surface:#18181b;--surface-raised:#27272a;--bg:#18181b;--text:#f4f4f5;--muted:#a1a1aa;--line:#52525b;--accent:#fbbf24;--on-accent:#18181b;--control-line:#52525b}
        .backoffice-court-visual .select-control{display:flex;position:relative;align-items:center}
        .backoffice-court-visual .select-control>svg{position:absolute;right:9px;pointer-events:none;width:16px;height:16px}
        .backoffice-court-visual :is(input[type=text],input[type=number],select){border:1px solid var(--control-line);background:var(--surface);color:var(--text);border-radius:8px;padding:8px;box-sizing:border-box}
        .backoffice-court-visual select{appearance:none;padding-right:28px}
        .backoffice-court-visual input[type=checkbox],.backoffice-court-visual input[type=radio]{appearance:auto;accent-color:var(--accent)}
        .backoffice-court-visual .venue-r5-preview{background:var(--surface-raised)}
        .backoffice-court-visual .venue-r5-fields label{min-width:0}
        .backoffice-court-visual .venue-r5-fields input[type=file]{max-width:100%}
    </style>
    @vite('resources/themes/mskba_app/js/venue-creator.js')
