<x-filament-panels::page>
    @php($venue = $this->venue())
    <x-filament::section heading="График, занятость и цены по датам">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Изменения применяются к сохранённому расписанию сразу после подтверждения в сетке.
            Недельные шаблоны, базовые условия аренды и правила наследования редактируются в прежних формах.
        </p>
        <div class="mt-3 flex flex-wrap gap-2">
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('edit', ['record' => $venue->id])">Настройки площадки</x-filament::button>
        </div>
    </x-filament::section>
    <div wire:ignore class="backoffice-schedule-studio">
        <div data-management-schedule-studio data-show-provider="1"
            data-endpoint="{{ route('backoffice.venues.schedule-studio.read', $venue->id) }}"
            data-tariff-endpoint="{{ route('backoffice.venues.schedule-studio.tariffs', $venue->id) }}"
            data-hours-endpoint="{{ route('backoffice.venues.schedule-studio.hours', $venue->id) }}"
            data-occupancy-endpoint="{{ route('backoffice.venues.schedule-studio.occupancy', $venue->id) }}"
            data-requests-endpoint="{{ route('backoffice.venues.schedule-studio.requests', $venue->id) }}"
            data-external-rentals-endpoint="{{ route('backoffice.venues.schedule-studio.external-rentals', $venue->id) }}"
            data-renter-search-endpoint="{{ route('account.settings.privacy.users') }}"
            data-integration-endpoint="{{ route('backoffice.venues.schedule-studio.integration-preview', $venue->id) }}"
            data-integration-apply-endpoint="{{ route('backoffice.venues.schedule-studio.integration-apply', $venue->id) }}"
            data-settings-url="{{ \App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('edit', ['record' => $venue->id]) }}"
            data-csrf="{{ csrf_token() }}" data-venue-id="{{ $venue->id }}" data-venue-name="{{ $venue->name }}"
            data-targets="{{ json_encode($this->targets(), JSON_THROW_ON_ERROR) }}"
            data-today="{{ now(config('app.timezone'))->toDateString() }}"
            data-initial-field="{{ $this->initialField }}" data-auto-load="1">
            <p>Загружаем редактор расписания. Если он не открылся, вернитесь к настройкам площадки.</p>
        </div>
    </div>
    @vite('resources/js/backoffice-schedule-studio.js')
</x-filament-panels::page>
