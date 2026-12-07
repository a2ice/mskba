<?php

namespace App\Modules\Venue\Application\Services;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Event\Domain\Models\EventVenueInterest;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Presentation\Theming\ThemeResolver;
use Carbon\CarbonImmutable;

/** Navigation only. Callers must already have authorized access to the record. */
final class ScheduleStudioLink
{
    public function forRecord(User $user, VenueBooking|VenueRentalPreRequest|EventVenueInterest $record, bool $backoffice = false, ?Actor $actor = null): ?string
    {
        $user = $user->canonical();
        if (! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return null;
        }
        $venue = $record->venue;
        if (! $venue instanceof Venue || ! $venue->allowsOperationalChanges()) {
            return null;
        }
        $court = $record->venue_court_id === null ? null : $record->court;
        if ($record->venue_court_id !== null && ($court === null || (int) $court->venue_id !== (int) $venue->id)) {
            return null;
        }
        $bookingWorkspace = false;
        if ($backoffice) {
            if (! app(BackofficeScheduleAccess::class)->allows($user, $venue)) {
                return null;
            }
        } else {
            if (app(ThemeResolver::class)->active() !== 'mskba_app') {
                return null;
            }
            $access = app(VenueAccessResolver::class);
            $commercial = app(VenueCommercialAccess::class);
            $allowed = $court === null
                ? $access->canEditSchedule($user, $venue, $actor) || $commercial->allows($user, $venue, VenuePermissionEnum::MANAGE_BOOKING_POLICY)
                : $access->canEditCourtSchedule($user, $court, $actor) || $commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY);
            if (! $allowed || ! (app(AccountVenueEditorAccess::class)->capabilities($user, $venue)['schedule'] ?? false)) {
                if (! app(BookingScheduleAccess::class)->allows($user, $venue, $court)) {
                    return null;
                }
                $bookingWorkspace = true;
            }
        }
        if ($record->starts_at === null || $record->ends_at === null) {
            return null;
        }
        $timezone = $venue->schedule?->timezone ?: config('app.timezone', 'Europe/Moscow');
        $start = CarbonImmutable::instance($record->starts_at)->setTimezone($timezone);
        $end = CarbonImmutable::instance($record->ends_at)->setTimezone($timezone);
        $day = $start->startOfDay();
        if ($end->lte($start) || $end->gt($day->addDay())
            || $day->addDay()->getTimestamp() - $day->getTimestamp() !== 86400
            || $start->second || $end->second || $start->microsecond || $end->microsecond) {
            return null;
        }
        $params = ['focus_date' => $day->toDateString(),
            'focus_start' => $start->hour * 60 + $start->minute,
            'focus_end' => $end->isSameDay($start) ? $end->hour * 60 + $end->minute : 1440];
        if ($court !== null) {
            $params['court'] = $court->id;
        }
        if ($bookingWorkspace) {
            return route('account.venues.booking-schedule', ['venue' => $venue->id, ...$params], false).'#schedule-studio';
        }

        return $backoffice
            ? VenueResource::getUrl('schedule-studio', ['record' => $venue->id, ...$params, 'field' => 'occupancy'], panel: 'backoffice')
            : route('account.venues.edit', ['alias' => $venue->routeIdentifier(), 'tab' => 'schedule', ...$params], false).'#schedule-studio';
    }
}
