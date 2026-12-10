<?php

namespace App\Modules\VenueIntegration\Application\Services;

use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\ManagementScheduleProjection;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegration;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Bounded, read-only comparison. Never calls the native importer. */
final readonly class ScheduleStudioIntegrationPreview
{
    public function __construct(
        private AppliedImportedCourtAvailability $applied,
        private ScheduleProvider $adapter,
        private ExternalAvailabilitySnapshotRecorder $recorder,
        private ManagementScheduleProjection $projection,
        private VenueAccessResolver $access,
        private VenueCommercialAccess $commercial,
        private VenueIntegrationManager $integrations,
        private ScopedFindSportReconciliation $reconciliation,
    ) {}

    public function can(User $user, VenueCourt $court, ?Actor $actor, bool $backoffice = false): bool
    {
        return $this->integrations->can($user, Permission::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE)
            && ($backoffice
                ? app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows($user, $court->venue)
                : ($this->access->canEditCourtSchedule($user, $court, $actor)
                    && $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY)));
    }

    private function source(VenueCourt $court): VenueCourtExternalScheduleImport
    {
        $current = $this->applied->activeFor($court);
        $source = $current?->source;
        abort_unless($source !== null && ScheduleProvider::previewEnabled($source)
            && ScheduleProvider::nativeEnabled($source) && $source->integration?->mode === 'test'
            && in_array($source->permission_status, ['testing_only', 'mskba_allowed'], true)
            && (! app()->isProduction() || $source->permission_status === 'mskba_allowed')
            && filled($source->permission_reference) && $source->access_reviewed_at
            && $source->courtMappings()->count() === 1
            && (int) $source->courtMappings()->value('venue_court_id') === (int) $court->id
            && in_array('availability', $source->capabilities ?? [], true)
            && in_array('pricing', $source->capabilities ?? [], true), 409, 'Проверенный источник для этого зала недоступен.');
        return $current;
    }

    public function read(Venue $venue, VenueCourt $court, User $user, ?Actor $actor, array $input, bool $backoffice = false): array
    {
        abort_unless((int) $court->venue_id === (int) $venue->id && $this->can($user, $court, $actor, $backoffice), 403);
        $current = $this->source($court);
        $source = $current->source;
        $version = $source->version;
        $configurationVersion = $source->integration->version;
        $snapshotId = $current->external_availability_snapshot_id;
        $lock = Cache::lock(ScheduleProvider::refreshKey($source, 'lock'), 45);
        abort_unless($lock->get(), 409, 'Источник уже обновляется. Повторите запрос позже.');
        try {
            try {
                $report = $this->adapter->preview($source, $user);
                $candidate = $this->recorder->inspect($source, $user, $report);
            } catch (RuntimeException $exception) {
                report($exception);
                abort(503, 'Не удалось получить данные. Повторите запрос.');
            }
            // Recheck identity and rights after slow network I/O; no stale
            // source mapping or pre-fetch permission can authorize the result.
            $court = $venue->courts()->findOrFail($court->id);
            $user = $user->fresh();
            abort_unless($user !== null && $this->can($user, $court, $actor, $backoffice), 403);
            $latest = $this->source($court);
            abort_unless((int) $latest->venue_integration_source_id === (int) $source->id
                && $latest->source->version === $version
                && $latest->source->integration->version === $configurationVersion
                && (int) $latest->external_availability_snapshot_id === (int) $snapshotId, 409,
                'Источник или сохранённый снимок изменился. Повторите проверку.');
            $venue = $venue->fresh();
            abort_unless((config('app.timezone')) === 'Europe/Moscow', 409, 'Часовой пояс портала не совпадает с источником.');
            $scope = $input['scope'];
            $from = $scope === 'coverage' ? $candidate['first_date'] : $input['date'];
            $to = $scope === 'coverage' ? $candidate['last_date'] : $from;
            $model = $this->projection->read($venue, $court, $from, $to, true, true);
            $step = $model['step'];
            $start = $scope === 'cell' ? (int) $input['start'] : 0;
            $end = $scope === 'cell' ? $start + $step : 1440;
            abort_unless($start % $step === 0 && $end <= 1440, 422, 'Интервал не совпадает с шагом расписания.');
            $oldRows = $latest->snapshot->slots()->whereBetween('local_date', [$from, $to])->orderBy('starts_at')->get()->groupBy(fn ($row) => $row->starts_at->setTimezone('Europe/Moscow')->toDateString());
            $newRows = collect($candidate['rows'])->map(fn ($row) => (object) [
                ...$row, 'starts_at' => CarbonImmutable::parse($row['starts_at']), 'ends_at' => CarbonImmutable::parse($row['ends_at']),
            ])->groupBy('local_date');
            $rows = [];
            foreach ($model['days'] as $day) {
                $date = $day['date'];
                $midnight = CarbonImmutable::parse($date, 'Europe/Moscow')->startOfDay();
                foreach ($day['slots'] as $slot) {
                    if ($slot['start'] < $start || $slot['end'] > $end) {
                        continue;
                    }
                    $a = $midnight->addMinutes($slot['start']);
                    $b = $midnight->addMinutes($slot['end']);
                    $previous = FindSportGrid::project($oldRows->get($date, collect()), $a, $b);
                    $incoming = FindSportGrid::project($newRows->get($date, collect()), $a, $b);
                    $protected = $slot['protection'] === 'booking' || $slot['hours_rules'] !== []
                        || $slot['parent_hours_rules'] !== [] || $slot['occupancy_facts'] !== []
                        || collect($slot['tariffs'])->contains(fn ($tariff) => $tariff['source'] === 'manual');
                    $rows[] = ['date' => $date, 'start' => $slot['start'], 'end' => $slot['end'],
                        'current' => ['status' => $slot['status'], 'price_minor' => $slot['tariffs']['whole']['minor'] ?? null],
                        'previous_source' => $previous, 'incoming' => $incoming,
                        'changed' => $previous !== $incoming,
                        'refresh_needed' => $slot['external_stale'] && $incoming['status'] !== 'unknown',
                        'protected' => $protected,
                        'protection' => $slot['protection'] === 'booking' ? 'booking' : ($protected ? 'manual' : null)];
                }
            }
            $plan = $this->reconciliation->plan($latest, $court, $candidate, $model, $rows);
            $eligible = array_fill_keys(array_map(fn ($cell) => $cell['date'].'|'.$cell['start'], $plan), true);
            foreach ($rows as &$row) {
                $row['eligible'] = isset($eligible[$row['date'].'|'.$row['start']]);
            }
            unset($row);
            $token = null;
            if ($plan !== []) {
                $token = (string) Str::uuid();
                $candidate['observed_at'] = $candidate['observed_at']->utc()->toIso8601String();
                Cache::put('schedule-studio:integration-preview:'.$token, [
                    'backoffice' => $backoffice, 'user_id' => $user->id, 'venue_id' => $venue->id, 'court_id' => $court->id,
                    'source_id' => $source->id, 'source_version' => $version, 'snapshot_id' => $snapshotId,
                    'provider' => $latest->snapshot->provider,
                    'integration_id' => $source->venue_integration_id, 'integration_version' => $configurationVersion,
                    'from' => $from, 'to' => $to, 'version' => $model['version'], 'candidate' => $candidate,
                    'rows' => $rows, 'plan' => $plan,
                ], now()->addMinutes(2));
            }
            return ['venue_id' => $venue->id, 'court_id' => $court->id, 'scope' => $scope,
                'from' => $from, 'to' => $to, 'start' => $start, 'end' => $end, 'step' => $step,
                'currency' => 'RUB', 'current_currency' => $model['currency'],
                'provider' => $latest->snapshot->provider, 'previous_observed_at' => $latest->snapshot->observed_at->toIso8601String(),
                'observed_at' => CarbonImmutable::parse($candidate['observed_at'])->toIso8601String(), 'complete' => $candidate['complete'],
                'coverage_from' => $candidate['first_date'], 'coverage_to' => $candidate['last_date'],
                'rows' => $rows, 'apply_supported' => $token !== null, 'preview_token' => $token, 'eligible_count' => count($plan)];
        } finally {
            $lock->release();
        }
    }

    public function apply(Venue $venue, VenueCourt $court, User $user, ?Actor $actor, string $token, bool $backoffice = false): array
    {
        abort_unless((int) $court->venue_id === (int) $venue->id && $this->can($user, $court, $actor, $backoffice), 403);
        $key = 'schedule-studio:integration-preview:'.$token;
        $preview = Cache::get($key);
        abort_unless(is_array($preview), 409, 'Предпросмотр истёк. Запросите данные заново.');
        abort_unless((int) $preview['user_id'] === (int) $user->id && (int) $preview['venue_id'] === (int) $venue->id
            && (int) $preview['court_id'] === (int) $court->id && ($preview['backoffice'] ?? false) === $backoffice, 403);
        $source = VenueIntegrationSource::query()->find($preview['source_id']);
        abort_unless($source !== null && ScheduleProvider::name($source) === ($preview['provider'] ?? 'FindSport'), 409, 'Источник изменился.');
        $lock = Cache::lock(ScheduleProvider::refreshKey($source, 'lock'), 45);
        abort_unless($lock->get(), 409, 'Источник уже обновляется. Повторите запрос.');
        try {
            $result = DB::transaction(function () use ($venue, $court, $user, $actor, $preview, $key, $backoffice) {
                abort_unless(Cache::has($key), 409, 'Предпросмотр истёк.');
                $venue = Venue::query()->lockForUpdate()->findOrFail($venue->id);
                $court = $venue->courts()->whereKey($court->id)->lockForUpdate()->firstOrFail();
                $user = $user->fresh();
                abort_unless($user !== null && $this->can($user, $court, $actor, $backoffice), 403);
                $import = VenueCourtExternalScheduleImport::query()->where('venue_court_id', $court->id)->lockForUpdate()->firstOrFail();
                // Match configuration -> source lock order used by saveSource.
                $config = VenueIntegration::query()->lockForUpdate()->findOrFail($preview['integration_id']);
                $lockedSource = VenueIntegrationSource::query()->lockForUpdate()->findOrFail($preview['source_id']);
                abort_unless($config->version === $preview['integration_version']
                    && (int) $lockedSource->venue_integration_id === (int) $config->id
                    && $lockedSource->version === $preview['source_version'], 409, 'Настройки источника изменились.');
                $current = $this->source($court);
                abort_unless((int) $import->external_availability_snapshot_id === (int) $preview['snapshot_id']
                    && (int) $current->venue_integration_source_id === (int) $preview['source_id']
                    && $current->source->version === $preview['source_version'], 409, 'Источник изменился. Запросите данные заново.');
                $model = $this->projection->read($venue, $court, $preview['from'], $preview['to'], true, true);
                abort_unless(hash_equals($preview['version'], $model['version']), 409, 'Расписание изменилось. Запросите данные заново.');
                $plan = $this->reconciliation->plan($current, $court, $preview['candidate'], $model, $preview['rows']);
                abort_unless($plan !== [] && $plan === $preview['plan'], 409, 'Условия применения изменились. Запросите данные заново.');
                $snapshot = $this->reconciliation->apply($import, $court, $user, $preview['candidate'], $plan);
                return ['changed' => count($plan), 'snapshot_id' => $snapshot->id];
            }, 3);
            Cache::forget($key);
            return $result;
        } finally {
            $lock->release();
        }
    }

}
