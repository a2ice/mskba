<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ManagementScheduleOccupancyCommand
{
    public function __construct(
        private ManagementScheduleProjection $projection,
        private VenueAccessResolver $access,
        private VenueCommercialAccess $commercial,
        private ManualCourtOccupancy $occupancy,
    ) {}

    public function apply(Venue $venue, int $courtId, User $user, ?Actor $actor, array $input, bool $backoffice = false): array
    {
        return DB::transaction(function () use ($venue, $courtId, $user, $actor, $input, $backoffice) {
            $court = VenueCourt::query()->where('venue_id', $venue->id)->whereKey($courtId)->lockForUpdate()->firstOrFail();
            $lockedVenue = Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
            if ($backoffice) {
                $user = $user->fresh();
                abort_unless($user !== null && app(BackofficeScheduleAccess::class)->allows($user, $lockedVenue), 403);
            }
            $court->setRelation('venue', $lockedVenue);
            abort_unless($backoffice || $this->access->canEditCourtSchedule($user, $court, $actor), 403);
            $canPrice = $backoffice || $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY);
            $current = $this->projection->read($lockedVenue, $court, $input['from'], $input['to'], true, $canPrice);
            abort_unless(hash_equals($current['version'], $input['version']), 409, 'Расписание изменилось. Обновите данные и повторите выбор.');
            $cells = [];
            foreach ($current['days'] as $day) {
                foreach ($day['slots'] as $slot) {
                    $cells[$day['date'].'|'.$slot['start']] = $slot;
                }
            }
            $eligible = [];
            $oldFacts = [];
            $seen = [];
            $skipped = 0;
            foreach ($input['slots'] as $slot) {
                $key = $slot['date'].'|'.$slot['start'];
                if (! isset($cells[$key]) || isset($seen[$key])) {
                    throw ValidationException::withMessages(['slots' => 'Выделение содержит повторяющиеся или недоступные интервалы.']);
                }
                $seen[$key] = true;
                $cell = $cells[$key];
                if (! $cell['occupancy_editable'] || ($input['operation'] === 'available' && ! $cell['occupancy_free_allowed'])) {
                    $skipped++;
                    continue;
                }
                $eligible[] = ['date' => $slot['date'], 'start' => $cell['start'], 'end' => $cell['end']];
                $oldFacts[] = ['date' => $slot['date'], 'start' => $cell['start'], 'facts' => $cell['occupancy_facts']];
            }
            if ($eligible === []) {
                throw ValidationException::withMessages(['slots' => 'Нет доступных для изменения интервалов. Проверьте график, действующие заявки и источник данных.']);
            }
            $count = $this->occupancy->write($court, $eligible, $input['operation'], $user->id);
            if ($count > 0) {
                AuditLog::query()->create([
                    'actor_id' => $actor?->id, 'auditable_type' => VenueCourt::class, 'auditable_id' => $court->id,
                    'event' => 'schedule_studio_occupancy_changed',
                    'old_values' => ['version' => $current['version'], 'facts' => $oldFacts],
                    'new_values' => ['operation' => $input['operation'], 'slots' => $eligible],
                    'metadata' => ['context' => $backoffice ? 'backoffice' : 'account', 'venue_id' => $lockedVenue->id, 'court_id' => $court->id, 'changed' => $count, 'skipped' => $skipped],
                ]);
            }
            return ['changed' => $count, 'skipped' => $skipped];
        }, 3);
    }
}
