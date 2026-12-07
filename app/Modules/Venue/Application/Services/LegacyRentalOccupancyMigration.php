<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Enums\VenueRentalPreRequestStatus;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingPolicy;
use App\Modules\VenueBooking\Domain\Models\VenueBookingQuote;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** One-way, per-court rollout. No synthetic evidence or modifications to rentals. */
final readonly class LegacyRentalOccupancyMigration
{
    public function __construct(
        private ManagementScheduleProjection $projection,
        private VenueAccessResolver $access,
        private VenueCommercialAccess $commercial,
    ) {}

    public function can(User $user, VenueCourt $court, ?Actor $actor): bool
    {
        $user = $user->canonical();

        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && $this->access->canEditCourtSchedule($user, $court, $actor)
            && $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY);
    }

    /** No private booking/customer information is returned. */
    public function inspect(Venue $venue, VenueCourt $court, User $user, ?Actor $actor): array
    {
        abort_unless((int) $court->venue_id === (int) $venue->id && $this->can($user, $court, $actor), 403);
        $timezone = $venue->schedule?->timezone ?: config('app.timezone', 'Europe/Moscow');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $from = $today->toDateString();
        $to = $today->addDays(6)->toDateString();
        $policy = VenueBookingPolicy::query()->where('venue_id', $venue->id)->where('active_marker', true)->first();
        $alreadyStrict = $court->requiresOccupancyEvidence();
        // Historical imported exceptions and prices lack sufficient manual
        // provenance even when the integration flag is disabled.
        $hasImport = VenueCourtExternalScheduleImport::query()->where('venue_court_id', $court->id)->exists();

        $now = now();
        $matchingCourt = static fn (Builder $query) => $query->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id);
        $bookings = VenueBooking::query()->where('venue_id', $venue->id)->where($matchingCourt)
            ->where('ends_at', '>', $now)
            ->whereIn('status', [...VenueBookingStatusEnum::occupyingValues(), VenueBookingStatusEnum::REQUESTED->value])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $counts = [];
        foreach ([VenueBookingStatusEnum::PENDING, VenueBookingStatusEnum::REQUESTED, VenueBookingStatusEnum::HELD, VenueBookingStatusEnum::CONFIRMED] as $status) {
            $counts[$status->value] = (int) ($bookings[$status->value] ?? 0);
        }
        // Already consumed quotes are represented by their bookings.
        $quotes = VenueBookingQuote::query()->where('venue_id', $venue->id)->where($matchingCourt)
            ->where('ends_at', '>', $now)->where('valid_until', '>', $now)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('venue_bookings')
                ->whereColumn('venue_bookings.quote_id', 'venue_booking_quotes.id'))->count();
        $inquiries = VenueRentalPreRequest::query()->where('venue_id', $venue->id)->where('venue_court_id', $court->id)
            ->where('ends_at', '>', $now)->where('status', VenueRentalPreRequestStatus::ACTIVE->value)->count();

        $blockers = [];
        if ($alreadyStrict) $blockers[] = 'already_enabled';
        if ($hasImport) $blockers[] = 'integration_history';
        if (! $policy?->is_enabled || $court->rental_enabled === false) $blockers[] = 'rental_disabled';
        if (array_sum($counts) > 0) $blockers[] = 'active_bookings';
        if ($quotes > 0) $blockers[] = 'valid_quotes';

        $coverage = ['open' => 0, 'confirmed_free' => 0, 'manual_booked' => 0, 'will_be_unknown' => 0, 'other' => 0];
        $gridVersion = null;
        $step = null;
        // Don't attempt to reinterpret imported native schedules or unsupported
        // wall-clock geometry. The audit still reports all obligations.
        if (! $hasImport && $policy?->is_enabled && $court->rental_enabled !== false) {
            try {
                $grid = $this->projection->read($venue, $court, $from, $to, true, false);
                $gridVersion = $grid['version'];
                $step = $grid['step'];
                foreach ($grid['days'] as $day) {
                    foreach ($day['slots'] as $slot) {
                        if ($slot['hours_open'] !== true || $slot['status'] === 'unavailable') {
                            continue;
                        }
                        $coverage['open']++;
                        if ($slot['protected']) {
                            $coverage['other']++;
                        } elseif ($slot['occupancy_status'] === 'available') {
                            $coverage['confirmed_free']++;
                        } elseif ($slot['occupancy_status'] === 'booked') {
                            $coverage['manual_booked']++;
                        } else {
                            $coverage['will_be_unknown']++;
                        }
                    }
                }
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $blockers[] = 'unsupported_geometry';
            }
        }

        $result = ['venue_id' => $venue->id, 'court_id' => $court->id, 'already_enabled' => $alreadyStrict,
            'has_import_history' => $hasImport, 'policy_id' => $policy?->id, 'from' => $from, 'to' => $to,
            'step' => $step, 'coverage' => $coverage, 'bookings' => $counts, 'valid_quotes' => $quotes,
            'active_inquiries' => $inquiries, 'blockers' => $blockers, 'can_activate' => $blockers === []];

        return $result + ['version' => hash('sha256', json_encode([$result, $gridVersion], JSON_THROW_ON_ERROR))];
    }

    public function activate(Venue $venue, int $courtId, User $user, ?Actor $actor, string $version, string $reason): array
    {
        return DB::transaction(function () use ($venue, $courtId, $user, $actor, $version, $reason) {
            // Match the request/booking-policy path's venue -> court locks.
            // Other schedule commands may take the reverse order; retry
            // deadlocks and require a fresh audit if any state changed.
            $venue = Venue::query()->lockForUpdate()->findOrFail($venue->id);
            $court = $venue->courts()->whereKey($courtId)->lockForUpdate()->firstOrFail();
            $court->setRelation('venue', $venue);
            $user = $user->fresh();
            abort_unless($user !== null && $this->can($user, $court, $actor), 403);
            $current = $this->inspect($venue, $court, $user, $actor);
            abort_unless(hash_equals($current['version'], $version), 409, 'Данные изменились. Повторите проверку перехода.');
            abort_unless($current['can_activate'], 409, 'Переход пока недоступен. Проверьте незавершённые аренды, расчёты и источник расписания.');
            $reason = trim($reason);
            abort_unless($reason !== '' && mb_strlen($reason) <= 1000, 422, 'Укажите причину перехода.');
            $court->forceFill(['occupancy_evidence_required' => true])->save();
            AuditLog::query()->create([
                'actor_id' => $actor?->id, 'auditable_type' => VenueCourt::class, 'auditable_id' => $court->id,
                'event' => 'schedule_studio_occupancy_evidence_enabled',
                'old_values' => ['occupancy_evidence_required' => false],
                'new_values' => ['occupancy_evidence_required' => true],
                'metadata' => ['venue_id' => $venue->id, 'court_id' => $court->id,
                    'user_id' => $user->id, 'reason' => $reason, 'audit' => $current],
            ]);

            return ['activated' => true, 'court_id' => $court->id];
        }, 3);
    }
}
