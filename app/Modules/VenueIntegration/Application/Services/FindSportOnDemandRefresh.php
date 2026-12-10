<?php

namespace App\Modules\VenueIntegration\Application\Services;

use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Public day-modal refresh. At most one new source read per five minutes
 * per source, shared across visitors. Only an ALREADY APPLIED, verified
 * FindSport source can be refreshed; arbitrary public URLs are forbidden.
 */
final class FindSportOnDemandRefresh
{
    public const REFRESH_AFTER_SECONDS = 300;

    public function __construct(
        private readonly AppliedImportedCourtAvailability $applied,
        private readonly ScheduleProvider $adapter,
        private readonly ExternalAvailabilitySnapshotRecorder $recorder,
        private readonly ApplyFindSportSnapshotToNativeSchedule $importer,
    ) {}

    /** @return array{state:string, message:string|null} */
    public function forCourt(VenueCourt $court, ?CarbonInterface $asOf = null, ?int $visitSourceId = null): array
    {
        $reference = $asOf ?? now();
        $result = static fn (string $state, ?string $message = null): array => compact('state', 'message');

        if (! config('venue_integrations.public_schedule_refresh_enabled', false)
            || ! ScheduleProvider::anyRefreshEnabled()) {
            return $result('disabled');
        }

        $current = $this->applied->activeFor($court);
        if ($current === null) {
            return $result('not_configured');
        }

        $source = $current->source;
        if ($visitSourceId !== null && ((int) $current->venue_integration_source_id !== $visitSourceId
                || ! app(VisitScheduleRefresh::class)->eligible($current))) {
            return $result('disabled');
        }
        if ($source === null || ! ScheduleProvider::nativeEnabled($source)
            || ! ScheduleProvider::previewEnabled($source)
            || (ScheduleProvider::name($source) === 'Campus' && (! $source->enabled || ! $source->integration?->enabled))
            || $source->integration?->mode !== 'test'
            || ! in_array($source->permission_status, ['testing_only', 'mskba_allowed'], true)
            || (app()->isProduction() && $source->permission_status !== 'mskba_allowed')
            || blank($source->permission_reference)
            || ! $source->access_reviewed_at
            || $source->courtMappings()->count() !== 1
            || (int) $source->courtMappings()->value('venue_court_id') !== (int) $court->id) {
            return $result('not_configured');
        }

        $lastSuccessful = $current->snapshot?->observed_at;
        if ($lastSuccessful !== null
            && $lastSuccessful->greaterThan($reference->copy()->subSeconds(self::REFRESH_AFTER_SECONDS))) {
            return $result('cached');
        }

        $sourceId = $source->id;
        $provider = ScheduleProvider::name($source);
        $retryKey = ScheduleProvider::refreshKey($source, 'error');
        if (Cache::has($retryKey)) {
            return $result('failed', 'Обновление пока недоступно, показаны последние сохранённые данные.');
        }

        // Atomic lock prevents concurrent visitors from flooding FindSport.
        $lock = Cache::lock(ScheduleProvider::refreshKey($source, 'lock'), 45);
        if (! $lock->get()) {
            return $result('updating', 'Расписание уже обновляется другим посетителем.');
        }

        try {
            // Re-read inside the lock to avoid a duplicate request after the
            // first visitor has already completed the refresh.
            $fresh = $this->applied->activeFor($court);
            if ($fresh?->snapshot?->observed_at?->greaterThan(
                $reference->copy()->subSeconds(self::REFRESH_AFTER_SECONDS),
            )) {
                return $result('cached');
            }

            if ($fresh === null || (int) $fresh->venue_integration_source_id !== (int) $sourceId
                || $fresh->source?->version !== $source->version
                || $fresh->source?->integration?->version !== $source->integration?->version
                || ($visitSourceId !== null && ! app(VisitScheduleRefresh::class)->eligible($fresh))) {
                return $result('disabled');
            }

            $report = $this->adapter->readFromPublicSchedule($source);
            // Always recheck, including explicit day-modal refreshes.
            $latest = $this->applied->activeFor($court);
            if ($latest === null || (int) $latest->venue_integration_source_id !== (int) $sourceId
                || $latest->source?->version !== $source->version
                || $latest->source?->integration?->version !== $source->integration?->version
                || ($visitSourceId !== null && (! app(VisitScheduleRefresh::class)->eligible($latest)
                    || ! $latest->court?->venue?->isPubliclyVisible()))) {
                return $result('disabled');
            }
            $source = $latest->source;
            $snapshot = $this->recorder->recordFromPublicSchedule($source, $report);
            if (! $snapshot->complete) {
                Cache::put($retryKey, true, now()->addSeconds(self::REFRESH_AFTER_SECONDS));
                return $result('failed', "{$provider} вернул неполное расписание. Бронирование непроверенных слотов недоступно.");
            }

            $this->importer->applyFromPublicSchedule($source, $snapshot);
            return $result('updated');
        } catch (Throwable $exception) {
            report($exception);
            Cache::put($retryKey, true, now()->addSeconds(self::REFRESH_AFTER_SECONDS));
            return $result('failed', "Не удалось обновить {$provider}. Показаны последние сохранённые данные.");
        } finally {
            $lock->release();
        }
    }
}
