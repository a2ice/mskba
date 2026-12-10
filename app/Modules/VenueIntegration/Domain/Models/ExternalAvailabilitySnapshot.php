<?php

namespace App\Modules\VenueIntegration\Domain\Models;

use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Carbon\CarbonInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

#[Fillable([
    'venue_integration_source_id', 'venue_id', 'venue_court_id', 'created_by_user_id',
    'external_court_id', 'provider', 'timezone', 'parser_version',
    'checksum', 'snapshot_key', 'currency', 'step_minutes', 'minimum_minutes',
    'freshness_ttl_seconds', 'complete', 'observed_at', 'coverage_start_at',
    'coverage_end_at', 'diagnostic',
])]
final class ExternalAvailabilitySnapshot extends Model
{
    public const SCOPED_PARSER_VERSIONS = ['findsport-scoped-v1', 'campus-scoped-v1'];

    public $timestamps = false;

    // PostgreSQL timestamptz must receive an explicit UTC offset. Laravel's
    // default Y-m-d H:i:s silently loses it; on a Europe/Moscow DB session
    // every fresh observation gets stored three hours in the past and
    // immediately fails the safety freshness gate.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('External availability snapshots are immutable.');
        });
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(VenueIntegrationSource::class, 'venue_integration_source_id');
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(VenueCourt::class, 'venue_court_id');
    }

    public function slots(): HasMany
    {
        return $this->hasMany(ExternalAvailabilitySlot::class);
    }

    public function isScoped(): bool
    {
        return in_array($this->parser_version, self::SCOPED_PARSER_VERSIONS, true);
    }

    public function isStale(?CarbonInterface $asOf = null): bool
    {
        return $this->observed_at->addSeconds($this->freshness_ttl_seconds)
            ->lessThan($asOf ?? now());
    }

    /** Global isStale remains the full-refresh clock. Booking decisions use
     * the oldest observation of every raw interval in the selection. */
    public function slotObservedAt(ExternalAvailabilitySlot $slot): CarbonImmutable
    {
        $key = $slot->starts_at->utc()->toIso8601String();
        return CarbonImmutable::parse($this->diagnostic['scoped_observations'][$key] ?? $this->observed_at);
    }

    public function slotIsStale(ExternalAvailabilitySlot $slot, ?CarbonInterface $asOf = null): bool
    {
        $ttl = min($this->freshness_ttl_seconds, config('venue_integrations.public_schedule_refresh_enabled', false)
            ? \App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh::REFRESH_AFTER_SECONDS : PHP_INT_MAX);
        return $this->slotObservedAt($slot)->addSeconds($ttl)->lt($asOf ?? now());
    }

    protected function casts(): array
    {
        return [
            'step_minutes' => 'integer',
            'minimum_minutes' => 'integer',
            'freshness_ttl_seconds' => 'integer',
            'complete' => 'boolean',
            'observed_at' => 'immutable_datetime',
            'coverage_start_at' => 'immutable_datetime',
            'coverage_end_at' => 'immutable_datetime',
            'diagnostic' => 'array',
        ];
    }
}
