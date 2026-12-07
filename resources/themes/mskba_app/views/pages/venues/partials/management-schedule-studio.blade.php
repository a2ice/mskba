@php
    $studioUser = auth()->user();
    $studioActor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolveForRequest(request());
    $studioAccess = app(\App\Modules\Venue\Application\Services\VenueAccessResolver::class);
    $studioCommercial = app(\App\Modules\Venue\Application\Services\VenueCommercialAccess::class);
    $studioPermission = \App\Modules\Venue\Domain\Enums\VenuePermissionEnum::MANAGE_BOOKING_POLICY;
    $studioTargets = $bookingScheduleTargets ?? [];
    if (!isset($bookingScheduleTargets) && $studioUser && ($studioAccess->canEditSchedule($studioUser, $venue, $studioActor)
        || $studioCommercial->allows($studioUser, $venue, $studioPermission))) {
        $studioTargets[] = ['id' => '', 'label' => 'Площадка · общие параметры'];
    }
    foreach (isset($bookingScheduleTargets) ? [] : $venue->courts as $studioCourt) {
        if (!isset($bookingScheduleTargets) && $studioUser && ($studioAccess->canEditCourtSchedule($studioUser, $studioCourt, $studioActor)
            || $studioCommercial->allowsForCourt($studioUser, $studioCourt, $studioPermission))) {
            $studioTargets[] = ['id' => (string) $studioCourt->id, 'label' => $studioCourt->name];
        }
    }
@endphp
@if($studioTargets !== [])
    <div id="schedule-studio" data-management-schedule-studio
        data-endpoint="{{ route('account.venues.schedule-studio.read', $venue->id) }}"
        data-tariff-endpoint="{{ route('account.venues.schedule-studio.tariffs', $venue->id) }}"
        data-hours-endpoint="{{ route('account.venues.schedule-studio.hours', $venue->id) }}"
        data-occupancy-endpoint="{{ route('account.venues.schedule-studio.occupancy', $venue->id) }}"
        data-requests-endpoint="{{ route('account.venues.schedule-studio.requests', $venue->id) }}"
        data-external-rentals-endpoint="{{ route('account.venues.schedule-studio.external-rentals', $venue->id) }}"
        data-renter-search-endpoint="{{ route('account.settings.privacy.users') }}"
        data-integration-endpoint="{{ route('account.venues.schedule-studio.integration-preview', $venue->id) }}"
        data-integration-apply-endpoint="{{ route('account.venues.schedule-studio.integration-apply', $venue->id) }}"
        @if($studioUser && config('features.venue_rental.rental_flow') && $studioCommercial->allows($studioUser, $venue, $studioPermission))
            data-settings-url="{{ route('account.venues.booking-policy.edit', $venue->id) }}"
        @endif
        data-csrf="{{ csrf_token() }}" data-venue-id="{{ $venue->id }}" data-venue-name="{{ $venue->name }}"
        data-targets="{{ json_encode($studioTargets, JSON_THROW_ON_ERROR) }}"
        @if(isset($bookingScheduleTargets)) data-auto-load="1" @endif
        data-today="{{ now(config('app.timezone'))->toDateString() }}"></div>
@endif
