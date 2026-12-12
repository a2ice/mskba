<x-filament-panels::page>
    @include('filament.backoffice.resources.venues.court-visual-editor', ['venue' => $this->venue(), 'court' => $this->court()])
</x-filament-panels::page>
