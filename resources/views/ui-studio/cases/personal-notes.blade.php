{{-- Real venue card + reusable candidate editor; fixture only, no API or user records. --}}
@php
    require_once resource_path('views/ui-studio/cases/personal-notes-assets/VenueListItemDTO.php');
    $state = $state ?? 'normal';
    $cards = collect([101 => 'Кампус на Яхромской', 102 => 'Баскетбольный зал'])->map(function ($name, $id) {
        return new \Mskba\UiStudio\PersonalNotes\VenueListItemDTO(
            id: $id, name: $name, alias: 'studio-'.$id, status: 'Подтверждена', statusSlug: 'confirmed',
            type: 'Зал', typeSlug: 'indoor', operationalStatus: 'Работает', operationalStatusSlug: 'active',
            requiresPayment: true, requiresBookingApproval: false, shortDescription: 'Зал для баскетбола и тренировок',
            rawAddress: 'Москва, Яхромская улица', displayAddress: 'Москва, Яхромская улица', imageUrl: null,
            latitude: null, longitude: null, canView: true, canEdit: false, canEditSchedule: false, canRemove: false,
            courtAccessSummary: ['paid' => [['url' => '/studio-court-'.$id, 'operational_status' => 'active', 'requires_booking' => true]]],
        );
    });
@endphp
<main class="container" style="padding-block:24px" data-personal-notes-studio data-state="{{ $state }}">
    <p class="muted">Каталог площадок — карточки</p>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:16px">
        @foreach($cards as $card)
            @include('ui-studio.cases.personal-notes-assets.card', ['venue' => $card, 'cardUrl' => '#personal-notes'])
        @endforeach
    </div>
    @if($state !== 'guest')
        <hr style="margin-block:24px">
        <p class="muted">Отдельная страница площадки — пример нижнего блока</p>
        <nav class="app-venue-page__anchors" aria-label="Разделы площадки" style="position:static">
            <a href="#personal-notes">Мои заметки</a>
        </nav>
        <div id="personal-notes" data-personal-note-section style="margin-top:16px"></div>
    @endif
</main>
@vite('resources/themes/mskba_app/js/personal-notes/studio-fixture.js')
