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

final readonly class ManagementScheduleHoursCommand
{
    public function __construct(
        private ManagementScheduleProjection $projection,
        private VenueAccessResolver $access,
        private VenueCommercialAccess $commercial,
        private ManualVenueHours $manual,
    ) {}

    public function apply(Venue $venue, ?int $courtId, User $user, ?Actor $actor, array $input, bool $backoffice = false): array
    {
        return DB::transaction(function () use ($venue, $courtId, $user, $actor, $input, $backoffice) {
            $lockedVenue = Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
            $court = $courtId === null ? null : VenueCourt::query()->where('venue_id', $venue->id)
                ->whereKey($courtId)->lockForUpdate()->firstOrFail();
            if ($backoffice) {
                $user = $user->fresh();
                abort_unless($user !== null && app(BackofficeScheduleAccess::class)->allows($user, $lockedVenue), 403);
            }
            if ($court !== null) {
                $court->setRelation('venue', $lockedVenue);
            }
            $canHours = $backoffice || ($court === null ? $this->access->canEditSchedule($user, $lockedVenue, $actor)
                : $this->access->canEditCourtSchedule($user, $court, $actor));
            abort_unless($canHours, 403);
            $permission = VenuePermissionEnum::MANAGE_BOOKING_POLICY;
            $canPrice = $backoffice || ($court === null ? $this->commercial->allows($user, $lockedVenue, $permission)
                : $this->commercial->allowsForCourt($user, $court, $permission));
            $current = $this->projection->read($lockedVenue, $court, $input['from'], $input['to'], true, $canPrice);
            abort_unless(hash_equals($current['version'], $input['version']), 409, 'Расписание изменилось. Обновите данные и повторите выбор.');
            $cells = [];
            foreach ($current['days'] as $day) {
                foreach ($day['slots'] as $slot) {
                    $cells[$day['date'].'|'.$slot['start']] = $slot;
                }
            }
            $eligible = [];
            $seen = [];
            $skipped = 0;
            foreach ($input['slots'] as $slot) {
                $key = $slot['date'].'|'.$slot['start'];
                if (! isset($cells[$key]) || isset($seen[$key])) {
                    throw ValidationException::withMessages(['slots' => 'Выделение содержит повторяющиеся или недоступные для этого периода интервалы.']);
                }
                $seen[$key] = true;
                $cell = $cells[$key];
                if ($cell['protected'] || ! $cell['hours_editable']
                    || ($input['operation'] === 'open' && ! $cell['hours_open_allowed'])) {
                    $skipped++;
                    continue;
                }
                $eligible[] = ['date' => $slot['date'], 'start' => $cell['start'], 'end' => $cell['end']];
            }
            if ($eligible === []) {
                throw ValidationException::withMessages(['slots' => 'Нет доступных для изменения часов: проверьте исходный график, ограничения площадки, аренды и интеграцию.']);
            }
            $count = $this->manual->write($lockedVenue, $court, $eligible, $input['operation'], $user->id);
            if ($count > 0) {
                AuditLog::query()->create([
                    'actor_id' => $actor?->id,
                    'auditable_type' => $court === null ? Venue::class : VenueCourt::class,
                    'auditable_id' => $court?->id ?? $lockedVenue->id,
                    'event' => 'schedule_studio_hours_changed',
                    'old_values' => ['version' => $current['version']],
                    'new_values' => ['operation' => $input['operation'], 'slots' => $eligible],
                    'metadata' => ['context' => $backoffice ? 'backoffice' : 'account', 'venue_id' => $lockedVenue->id, 'court_id' => $court?->id,
                        'changed' => $count, 'skipped' => $skipped],
                ]);
            }
            return ['changed' => $count, 'skipped' => $skipped];
        }, 3);
    }
}
