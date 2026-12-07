<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\VenueTariffGrid;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Bounded, field-specific date edits through the existing tariff writer. */
final readonly class ManagementScheduleTariffCommand
{
    public function __construct(
        private ManagementScheduleProjection $projection,
        private VenueCommercialAccess $commercial,
        private VenueAccessResolver $access,
        private VenueTariffGrid $tariffs,
    ) {}

    public function apply(Venue $venue, ?int $courtId, User $user, ?\App\Modules\Identity\Domain\Models\Actor $actor, array $input, bool $backoffice = false): array
    {
        return DB::transaction(function () use ($venue, $courtId, $user, $actor, $input, $backoffice) {
            // Same order as the native importer. Booking creation serializes on
            // the venue row; imported/manual court tariffs serialize on the court.
            $court = $courtId === null ? null : VenueCourt::query()->where('venue_id', $venue->id)
                ->whereKey($courtId)->lockForUpdate()->firstOrFail();
            $lockedVenue = Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
            if ($backoffice) {
                $user = $user->fresh();
                abort_unless($user !== null && app(BackofficeScheduleAccess::class)->allows($user, $lockedVenue), 403);
            }
            if ($court !== null) {
                $court->setRelation('venue', $lockedVenue);
            }
            $permission = VenuePermissionEnum::MANAGE_BOOKING_POLICY;
            $canPrice = $backoffice || ($court === null ? $this->commercial->allows($user, $lockedVenue, $permission)
                : $this->commercial->allowsForCourt($user, $court, $permission));
            abort_unless($canPrice, 403);
            $canHours = $backoffice || ($court === null ? $this->access->canEditSchedule($user, $lockedVenue, $actor)
                : $this->access->canEditCourtSchedule($user, $court, $actor));
            $current = $this->projection->read($lockedVenue, $court, $input['from'], $input['to'], $canHours, true);
            abort_unless(hash_equals($current['version'], $input['version']), 409, 'Расписание изменилось. Обновите данные и повторите выбор.');
            $policy = VenueBookingPolicy::query()->where('venue_id', $lockedVenue->id)->where('active_marker', true)->first();
            if ($policy === null) {
                throw ValidationException::withMessages(['amount' => 'Сначала настройте базовые условия аренды.']);
            }
            $cells = [];
            foreach ($current['days'] as $day) {
                foreach ($day['slots'] as $slot) {
                    $cells[$day['date'].'|'.$slot['start']] = $slot;
                }
            }
            $eligible = [];
            $skipped = 0;
            $seen = [];
            foreach ($input['slots'] as $slot) {
                $key = $slot['date'].'|'.$slot['start'];
                if (! isset($cells[$key]) || isset($seen[$key])) {
                    throw ValidationException::withMessages(['slots' => 'Выделение содержит повторяющиеся или недоступные для этого периода интервалы.']);
                }
                $seen[$key] = true;
                if ($cells[$key]['protected']) {
                    $skipped++;
                    continue;
                }
                $eligible[] = ['date' => $slot['date'], 'start' => (int) $slot['start']];
            }
            if ($eligible === []) {
                throw ValidationException::withMessages(['slots' => 'Все выбранные интервалы защищены.']);
            }
            $count = $this->tariffs->applyCalendarField($lockedVenue, $policy, $court, $eligible,
                $input['scope'], $input['operation'] === 'clear' ? null : $input['amount'], $user->id);
            if ($count > 0) {
                AuditLog::query()->create([
                    'actor_id' => $actor?->id,
                    'auditable_type' => $court === null ? Venue::class : VenueCourt::class,
                    'auditable_id' => $court?->id ?? $lockedVenue->id,
                    'event' => 'schedule_studio_tariff_changed',
                    'old_values' => ['version' => $current['version']],
                    'new_values' => ['scope' => $input['scope'], 'operation' => $input['operation'],
                        'amount' => $input['operation'] === 'clear' ? null : $input['amount'], 'slots' => $eligible],
                    'metadata' => ['context' => $backoffice ? 'backoffice' : 'account', 'venue_id' => $lockedVenue->id, 'court_id' => $court?->id,
                        'changed' => $count, 'skipped' => $skipped, 'currency' => $policy->currency],
                ]);
            }
            return ['changed' => $count, 'skipped' => $skipped];
        }, 3);
    }
}
