<?php

namespace App\Modules\Venue\Domain\Models;

use App\Modules\Media\Domain\Models\Media;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueMarkingConditionEnum;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'venue_id',
    'name',
    'alias',
    'sort_order',
    'is_primary',
    'supports_halves',
    'hoops_count',
    'surface_type',
    'length_meters',
    'width_meters',
    'ceiling_height_meters',
    'marking_condition',
    'visual_settings',
    'environment',
    'short_description',
    'full_description',
    'allows_whole',
    'allows_halves',
    'operational_status',
    'is_published',
    'requires_payment',
    'requires_booking',
    'requires_booking_approval',
    'rental_enabled',
    'whole_price_per_step_minor',
    'half_price_per_step_minor',
    'minimum_duration_minutes',
    'maximum_duration_minutes',
    'time_step_minutes',
    'minimum_lead_time_minutes',
    'maximum_advance_days',
    'auto_sync_enabled',
    'sync_include_prices_default',
    'sync_period_days',
])]
final class VenueCourt extends Model
{
    use SoftDeletes;

    /** Missing projection attributes cannot relax the new-court policy. */
    public function requiresOccupancyEvidence(): bool
    {
        return ! array_key_exists('occupancy_evidence_required', $this->getAttributes())
            || $this->occupancy_evidence_required !== false;
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class, 'venue_court_amenities')
            ->where('amenities.scope', 'court')
            ->withTimestamps();
    }

    /** Local publication flag; parent visibility remains a separate access boundary. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where(fn (Builder $q): Builder => $q
            ->whereNull('venue_courts.is_published')->orWhere('venue_courts.is_published', true));
    }

    public function isPublished(): bool
    {
        return $this->is_published !== false;
    }

    public function publicName(): string
    {
        if ($this->environment === \App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum::OUTDOOR
            && preg_match('/^Зал\s+(\d+)$/ui', $this->name, $matches) === 1) {
            return 'Корт '.$matches[1];
        }

        return $this->name;
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(VenueCourtSchedule::class, 'venue_court_id');
    }

    public function slotPrices(): HasMany
    {
        return $this->hasMany(VenueCourtSlotPrice::class);
    }

    public function commissionPolicy(): HasOne
    {
        return $this->hasOne(VenueCourtCommissionPolicy::class);
    }

    public function pricingRules(): HasMany
    {
        return $this->hasMany(VenuePricingRule::class);
    }

    public function pricingRuleOverrides(): HasMany
    {
        return $this->hasMany(VenueCourtPricingRuleOverride::class);
    }

    public function calendarSlotPrices(): HasMany
    {
        return $this->hasMany(VenueCourtCalendarSlotPrice::class);
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    public function routeIdentifier(): string
    {
        return $this->id.'-'.$this->alias;
    }

    /**
     * @param  Builder<VenueCourt>  $query
     * @return Builder<VenueCourt>
     */
    public function scopeWhereRouteIdentifier(Builder $query, string $identifier): Builder
    {
        if (ctype_digit($identifier)) {
            return $query->whereKey((int) $identifier);
        }

        if (preg_match('/^(\d+)-/', $identifier, $matches) === 1) {
            return $query->whereKey((int) $matches[1]);
        }

        return $query->where('alias', $identifier);
    }

    public function allowsScope(bool $whole): bool
    {
        return $whole ? $this->allows_whole : ($this->supports_halves && $this->allows_halves);
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_primary' => 'boolean',
            'supports_halves' => 'boolean',
            'hoops_count' => 'integer',
            'surface_type' => VenueSurfaceTypeEnum::class,
            'length_meters' => 'decimal:2',
            'width_meters' => 'decimal:2',
            'ceiling_height_meters' => 'decimal:2',
            'marking_condition' => VenueMarkingConditionEnum::class,
            'visual_settings' => 'array',
            'environment' => \App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum::class,
            'allows_whole' => 'boolean',
            'allows_halves' => 'boolean',
            'operational_status' => VenueOperationalStatusEnum::class,
            'is_published' => 'boolean',
            'requires_payment' => 'boolean',
            'requires_booking' => 'boolean',
            'requires_booking_approval' => 'boolean',
            'rental_enabled' => 'boolean',
            'occupancy_evidence_required' => 'boolean',
            'whole_price_per_step_minor' => 'integer',
            'half_price_per_step_minor' => 'integer',
            'minimum_duration_minutes' => 'integer',
            'maximum_duration_minutes' => 'integer',
            'time_step_minutes' => 'integer',
            'minimum_lead_time_minutes' => 'integer',
            'maximum_advance_days' => 'integer',
            'auto_sync_enabled' => 'boolean',
            'sync_include_prices_default' => 'boolean',
            'sync_period_days' => 'integer',
        ];
    }
}
