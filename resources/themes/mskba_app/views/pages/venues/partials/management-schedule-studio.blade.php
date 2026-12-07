@php
    $studioUser = auth()->user();
    $studioActor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request());
    $studioAccess = app(\App\Modules\Venue\Application\Services\VenueAccessResolver::class);
    $studioCommercial = app(\App\Modules\Venue\Application\Services\VenueCommercialAccess::class);
    $studioPermission = \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::MANAGE_BOOKING_POLICY;
    $studioTargets = [];
    if ($studioUser && ($studioAccess->canEditSchedule($studioUser, $venue, $studioActor)
        || $studioCommercial->allows($studioUser, $venue, $studioPermission))) {
        $studioTargets[] = ['id' => '', 'label' => 'Площадка · общие параметры'];
    }
    foreach ($venue->courts as $studioCourt) {
        if ($studioUser && ($studioAccess->canEditCourtSchedule($studioUser, $studioCourt, $studioActor)
            || $studioCommercial->allowsForCourt($studioUser, $studioCourt, $studioPermission))) {
            $studioTargets[] = ['id' => (string) $studioCourt->id, 'label' => $studioCourt->name];
        }
    }
@endphp
@if($studioTargets !== [])
    <div data-management-schedule-studio
        data-endpoint="{{ route('account.venues.schedule-studio.read', $venue->id) }}"
        data-tariff-endpoint="{{ route('account.venues.schedule-studio.tariffs', $venue->id) }}"
        data-hours-endpoint="{{ route('account.venues.schedule-studio.hours', $venue->id) }}"
        data-occupancy-endpoint="{{ route('account.venues.schedule-studio.occupancy', $venue->id) }}"
        data-occupancy-audit-endpoint="{{ route('account.venues.schedule-studio.occupancy-audit', $venue->id) }}"
        data-occupancy-activate-endpoint="{{ route('account.venues.schedule-studio.occupancy-activate', $venue->id) }}"
        data-requests-endpoint="{{ route('account.venues.schedule-studio.requests', $venue->id) }}"
        data-integration-endpoint="{{ route('account.venues.schedule-studio.integration-preview', $venue->id) }}"
        data-integration-apply-endpoint="{{ route('account.venues.schedule-studio.integration-apply', $venue->id) }}"
        data-csrf="{{ csrf_token() }}" data-venue-id="{{ $venue->id }}" data-venue-name="{{ $venue->name }}"
        data-targets="{{ json_encode($studioTargets, JSON_THROW_ON_ERROR) }}"
        data-today="{{ now($venue->schedule?->timezone ?: config('app.timezone'))->toDateString() }}"></div>
@endif
