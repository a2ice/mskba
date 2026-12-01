<?php

namespace App\Modules\Venue\Domain\Models;

use App\Modules\Audit\Domain\Traits\Auditable;
use App\Modules\Media\Domain\Traits\HasEntityBanner;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum;
use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\VenueBooking;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Location\Domain\Models\Location;
use App\Modules\Media\Domain\Models\Media;
use App\Modules\Moderation\Domain\Enums\ModerationRequestStatusEnum;
use App\Modules\Moderation\Domain\Enums\ModerationTypeEnum;
use App\Modules\Moderation\Domain\Models\ModerationRequest;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Infrastructure\Database\Factories\VenueFactory;
use App\Modules\VenueBooking\Domain\Models\VenueScheduleSlotPrice;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegration;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationAuditEvent;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'created_by_actor_id',
    'location_id',
    'canonical_venue_id',
    'name',
    'alias',
    'type',
    'requires_payment',
    'requires_booking_approval',
    'occupancy_requires_confirmation',
    'requires_booking',
    'status',
    'operational_status',
    'status_info',
    'is_published',
    'short_description',
    'full_description',
    'raw_address',
    'content_version',
    'banner_display_mode',
    'banner_overlay_opacity',
    'banner_overlay_color',
])]
#[Hidden([])]
class Venue extends Model
{
    /** @use HasFactory<VenueFactory> */
    use Auditable, HasEntityBanner, HasFactory, SoftDeletes;

    /** @var array<string, mixed> */
    protected $attributes = [
        'requires_payment' => null,
        'requires_booking_approval' => false,
        'occupancy_requires_confirmation' => false,
        'content_version' => 0,
        'is_published' => true,
        'banner_display_mode' => 'top',
        'banner_overlay_opacity' => 50,
        'operational_status' => VenueOperationalStatusEnum::ACTIVE->value,
    ];

    protected static function newFactory(): VenueFactory
    {
        return VenueFactory::new();
    }

    protected static function booted(): void
    {
        static::created(function (self $venue): void {
            $venue->courts()->create([
                'name' => $venue->type === VenueTypeEnum::STREET_COURT ? 'Корт 1' : 'Зал 1',
                'alias' => $venue->type === VenueTypeEnum::STREET_COURT ? 'kort-1' : 'zal-1',
                'environment' => $venue->type === VenueTypeEnum::STREET_COURT
                    ? VenueCourtEnvironmentEnum::OUTDOOR->value
                    : VenueCourtEnvironmentEnum::INDOOR->value,
                'sort_order' => 10,
                'is_primary' => true,
                'supports_halves' => false,
                'hoops_count' => null,
                'surface_type' => null,
                'allows_whole' => true,
                'allows_halves' => false,
            ]);
        });
    }

    public function isPubliclyVisible(): bool
    {
        return $this->canonical_venue_id === null && $this->is_published && $this->status->isPubliclyVisible();
    }

    public function allowsDetailsEditing(): bool
    {
        return ! $this->trashed();
    }

    public function allowsOperationalChanges(): bool
    {
        return ! $this->trashed() && $this->status !== VenueStatusEnum::BLOCKED;
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(VenueIntegration::class);
    }

    public function integrationSources(): HasManyThrough
    {
        return $this->hasManyThrough(
            VenueIntegrationSource::class, VenueIntegration::class,
            'venue_id', 'venue_integration_id',
        );
    }

    public function integrationAuditEvents(): HasManyThrough
    {
        return $this->hasManyThrough(
            VenueIntegrationAuditEvent::class, VenueIntegration::class,
            'venue_id', 'venue_integration_id',
        );
    }

    public function bookingPolicyCurrency(): string
    {
        return \App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::query()
            ->where('venue_id', $this->id)->where('active_marker', true)
            ->value('currency') ?: 'RUB';
    }

    /** CSS overlay from backoffice, with legacy opacity preserved as fallback. */
    public function bannerOverlayCss(): string
    {
        return $this->banner_overlay_color ?? 'rgba(0,0,0,'.(((int) ($this->banner_overlay_opacity ?? 50)) / 100).')';
    }

    public function hasFreeAccess(): bool
    {
        return $this->requires_booking === null
            ? $this->requires_payment === false && ! $this->requires_booking_approval
            : ! $this->requires_booking;
    }

    public function routeIdentifier(): string
    {
        return $this->id.'-'.$this->alias;
    }

    /**
     * @param  Builder<Venue>  $query
     * @return Builder<Venue>
     */
    public function scopeWhereRouteIdentifier(Builder $query, string $identifier): Builder
    {
        if (preg_match('/^(\d+)-/', $identifier, $matches) === 1) {
            return $query->whereKey((int) $matches[1]);
        }

        return $query->where('alias', $identifier);
    }

    public function hasPendingModerationRequest(): bool
    {
        return $this->moderationRequests()
            ->where('status', ModerationRequestStatusEnum::PENDING->value)
            ->exists();
    }

    public function memberships(): HasMany
    {
        return $this
            ->hasMany(ContractMembership::class, 'scope_id')
            ->where('scope_type', ContractMembershipScopeTypeEnum::VENUE->value);
    }

    public function creatorActor(): BelongsTo
    {
        return $this->belongsTo(Actor::class, 'created_by_actor_id');
    }

    public function canonicalVenue(): BelongsTo
    {
        return $this->belongsTo(self::class, 'canonical_venue_id');
    }

    public function duplicateVenues(): HasMany
    {
        return $this->hasMany(self::class, 'canonical_venue_id');
    }

    public function duplicateCandidates(): HasMany
    {
        return $this->hasMany(VenueDuplicate::class);
    }

    public function duplicateOfCandidates(): HasMany
    {
        return $this->hasMany(VenueDuplicate::class, 'duplicate_venue_id');
    }

    public function moderationRequests(): HasMany
    {
        return $this
            ->hasMany(ModerationRequest::class, 'subject_id')
            ->where('type', ModerationTypeEnum::VENUE->value);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function contacts(): MorphMany
    {
        return $this->morphMany(Contact::class, 'contactable');
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    /**
     * One representative gallery photo for venue lists and map popups.
     * A venue photo always wins; otherwise use the first available court
     * photo in the stable court display order. No photo is copied or saved.
     */
    public function representativePhoto(): ?Media
    {
        $this->loadMissing('media');
        $venuePhoto = $this->firstOrderedGalleryPhoto($this->media);
        if ($venuePhoto !== null) {
            return $venuePhoto;
        }

        $this->loadMissing('courts.media');
        foreach ($this->courts->where('is_published', true) as $court) {
            $courtPhoto = $this->firstOrderedGalleryPhoto($court->media);
            if ($courtPhoto !== null) {
                return $courtPhoto;
            }
        }

        return null;
    }

    private function firstOrderedGalleryPhoto(\Illuminate\Support\Collection $media): ?Media
    {
        return $media->filter(fn (Media $item): bool => $item->collection === 'gallery')
            ->sort(fn (Media $a, Media $b): int =>
                ((int) $b->is_featured <=> (int) $a->is_featured)
                ?: ((int) $a->sort_order <=> (int) $b->sort_order)
                ?: ((int) $a->id <=> (int) $b->id))
            ->first();
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(VenueRevision::class);
    }

    public function draftRevision(): HasOne
    {
        return $this->hasOne(VenueRevision::class)->whereNull('applied_at')->latestOfMany();
    }

    public function amenities(): BelongsToMany
    {
        return $this
            ->belongsToMany(Amenity::class, 'venue_amenities')
            ->where('amenities.scope', 'venue')
            ->withPivot(['note', 'deleted_at'])
            ->wherePivotNull('deleted_at')
            ->withTimestamps();
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(VenueSchedule::class);
    }

    /** Venue-wide commercial role contracts; court-scoped delegates remain separate. */
    public function commercialMemberships(): HasMany
    {
        return $this->hasMany(\App\Modules\Contract\Domain\Models\ContractMembership::class, 'scope_id')
            ->where('scope_type', \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE->value)
            ->whereHas('contract', fn ($query) => $query
                ->where('status', \App\Modules\Contract\Domain\Enums\ContractStatusEnum::ACTIVE->value));
    }

    public function commissionPolicy(): HasOne
    {
        return $this->hasOne(VenueCommissionPolicy::class);
    }

    public function commissionAgents(): HasMany
    {
        return $this->hasMany(VenueCommissionAgent::class);
    }

    public function courtCommissionPolicies(): HasMany
    {
        return $this->hasMany(VenueCourtCommissionPolicy::class);
    }

    public function specialTerms(): HasMany
    {
        return $this->hasMany(\App\Modules\PlayInterest\Domain\Models\VenueGroupOffer::class)
            ->whereIn('audience', ['PUBLIC', 'USER_BOUND']);
    }

    public function pricingRules(): HasMany
    {
        return $this->hasMany(VenuePricingRule::class);
    }

    public function courtPricingRuleOverrides(): HasMany
    {
        return $this->hasMany(VenueCourtPricingRuleOverride::class);
    }

    public function calendarSlotPrices(): HasMany
    {
        return $this->hasMany(VenueCalendarSlotPrice::class);
    }

    public function scheduleSlotPrices(): HasMany
    {
        return $this->hasMany(VenueScheduleSlotPrice::class);
    }

    public function characteristics(): HasOne
    {
        return $this->hasOne(VenueCharacteristic::class);
    }

    public function courts(): HasMany
    {
        return $this->hasMany(VenueCourt::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Public projection only; operational and management relations remain unfiltered. */
    public function publishedCourts(): HasMany
    {
        return $this->courts()->published();
    }

    public function preferredPublishedCourt(): ?VenueCourt
    {
        return $this->publishedCourts()->reorder('is_primary', 'desc')->orderBy('sort_order')->orderBy('id')->first();
    }

    public function activeBookingPolicy(): HasOne
    {
        return $this->hasOne(\App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy::class)
            ->where('active_marker', true)
            ->where('is_enabled', true);
    }

    /**
     * Public discovery reads actual shared and court-specific facilities.
     *
     * @return array<int, int>
     */
    public function effectiveAmenityIds(): array
    {
        $shared = $this->amenities()->where('is_active', true)->pluck('amenities.id');
        $specific = $this->publishedCourts()->with('amenities')->get()->flatMap(
            fn (VenueCourt $court) => $court->amenities->where('is_active', true)->pluck('id'),
        );

        return $shared->merge($specific)->map(fn ($id): int => (int) $id)
            ->unique()->values()->all();
    }

    /** Filter the public catalog without changing the venue's stored type. */
    public function scopeWhereDiscoveryType(Builder $query, string $type): Builder
    {
        $environment = VenueTypeEnum::tryFrom($type)?->discoveryEnvironment();

        return $environment === null
            ? $query->where('type', $type)
            : $query->whereHas('publishedCourts', fn (Builder $courts): Builder =>
                $courts->where('environment', $environment->value));
    }

    public function primaryCourt(): HasOne
    {
        return $this->hasOne(VenueCourt::class)->where('is_primary', true);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(VenueReview::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(VenueBooking::class);
    }

    /** New rental-flow requests (the legacy Event booking relation is separate). */
    public function rentalBookings(): HasMany
    {
        return $this->hasMany(\App\Modules\VenueBooking\Domain\Models\VenueBooking::class);
    }

    public function venueInterests(): HasMany
    {
        return $this->hasMany(\App\Modules\Event\Domain\Models\EventVenueInterest::class);
    }

    public function rentalPreRequests(): HasMany
    {
        return $this->hasMany(\App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest::class);
    }

    public function ownershipClaims(): HasMany
    {
        return $this->hasMany(VenueOwnershipClaim::class);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(VenueTag::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => VenueTypeEnum::class,
            'requires_payment' => 'boolean',
            'requires_booking_approval' => 'boolean',
            'occupancy_requires_confirmation' => 'boolean',
            'requires_booking' => 'boolean',
            'status' => VenueStatusEnum::class,
            'operational_status' => VenueOperationalStatusEnum::class,
            'is_published' => 'boolean',
            'canonical_venue_id' => 'integer',
            'content_version' => 'integer',
            'banner_overlay_opacity' => 'integer',
        ];
    }
}
