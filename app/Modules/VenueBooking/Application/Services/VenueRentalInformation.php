<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Application\Services\ManualCourtOccupancy;
use App\Modules\Venue\Application\Services\VenueUserRestrictionService;
use App\Modules\Venue\Domain\Enums\VenueUserRestrictionTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\UseCases\QuoteVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Enums\VenueRentalPreRequestStatus;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueBookingMessage;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Modules\VenueIntegration\Application\Services\AppliedImportedCourtAvailability;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Immutable information, not an offer, hold or booking. */
final readonly class VenueRentalInformation
{
    public function __construct(
        private VenueRentalPreRequests $requests,
        private QuoteVenueBookingHandler $quotes,
        private ManualCourtOccupancy $occupancy,
        private AppliedImportedCourtAvailability $imports,
        private VenueUserRestrictionService $restrictions,
        private FeatureFlags $features,
    ) {}

    public function send(VenueRentalPreRequest $reference, Actor $actor, string $key,
        string $outcome, ?string $comment, array $alternatives): VenueBookingMessage
    {
        $this->features->ensureEnabled(VenueRentalFeature::RENTAL_FLOW);
        $this->features->ensureEnabled(VenueRentalFeature::CONVERSATIONS);
        abort_unless(in_array($outcome, ['available', 'booked', 'unknown'], true) && count($alternatives) <= 3, 422);
        abort_if($outcome === 'available' && $alternatives !== [], 422, 'Альтернативы нужны только при недоступности или неопределённости.');
        $this->requests->assertCan($actor, $reference, 'offer');
        $this->requests->assertCan($actor, $reference, 'write');
        abort_if($actor->user?->canonical()->id === $reference->requester_user_id, 403);
        $comment = trim((string) $comment);
        $timezone = $reference->venue->schedule()->value('timezone') ?: config('app.timezone');
        $starts = array_map(function ($value) use ($reference, $timezone): array {
            $courtId = is_array($value) ? (int) ($value['court_id'] ?? $reference->venue_court_id) : (int) $reference->venue_court_id;
            $date = is_array($value) ? $value['starts_at'] : $value;
            return ['court_id' => $courtId, 'starts_at' => CarbonImmutable::parse($date, $timezone)->utc()->toIso8601String()];
        }, $alternatives);
        $keys = array_map(fn ($row) => $row['court_id'].'|'.$row['starts_at'], $starts);
        abort_unless(count(array_unique($keys)) === count($keys), 422, 'Альтернативы повторяются.');
        // Keep the existing idempotency hash for historical same-court replies.
        $hashRows = array_map(fn ($row) => $row['court_id'] === (int) $reference->venue_court_id ? $row['starts_at'] : $row, $starts);
        $hash = hash('sha256', json_encode([$outcome, $comment, $hashRows], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($reference, $actor, $key, $outcome, $comment, $starts, $hash) {
            $venue = Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
            $court = VenueCourt::query()->where('venue_id', $venue->id)->lockForUpdate()->findOrFail($reference->venue_court_id);
            $pre = VenueRentalPreRequest::query()->lockForUpdate()->findOrFail($reference->id);
            $pre->setRelation('venue', $venue)->setRelation('court', $court);
            $this->requests->assertCan($actor, $pre, 'offer');
            $this->requests->assertCan($actor, $pre, 'write');
            abort_if($actor->user?->canonical()->id === $pre->requester_user_id, 403);
            $existing = $pre->conversation->messages()->where('author_actor_id', $actor->id)->where('client_id', $key)->first();
            if ($existing !== null) {
                abort_unless($existing->type === 'rental_info' && hash_equals((string) data_get($existing->rental_information, 'request_hash'), $hash),
                    409, 'Ключ уже использован для другого сообщения.');
                return $existing;
            }
            abort_unless($pre->status === VenueRentalPreRequestStatus::ACTIVE, 409, 'Уточнение аренды закрыто.');
            abort_unless($venue->isPubliclyVisible() && $court->isPublished(), 409, 'Зал больше недоступен.');
            $duration = (int) $pre->starts_at->diffInMinutes($pre->ends_at);
            $timezone = $venue->schedule()->value('timezone') ?: config('app.timezone');
            $original = $this->interval($pre, $pre->starts_at, $duration, $timezone);
            if ($outcome === 'available') {
                $original = $this->available($pre, $pre->starts_at, $duration, $timezone);
            } elseif ($outcome === 'booked') {
                abort_unless($this->knownBooked($pre), 409, 'Сначала отметьте фактическую занятость в расписании.');
            }
            $options = [];
            foreach ($starts as $start) {
                $target = (int) $court->id === $start['court_id'] ? $court
                    : $venue->courts()->published()->whereKey($start['court_id'])->lockForUpdate()->firstOrFail();
                $targetPre = clone $pre;
                $targetPre->forceFill(['venue_court_id' => $target->id])->setRelation('court', $target);
                $this->requests->assertCan($actor, $targetPre, 'offer');
                $this->requests->assertCan($actor, $targetPre, 'write');
                $date = CarbonImmutable::parse($start['starts_at']);
                abort_if((int) $target->id === (int) $court->id
                    && $date->lt($pre->ends_at) && $date->addMinutes($duration)->gt($pre->starts_at), 422,
                    'Альтернатива пересекается с исходным временем.');
                $options[] = $this->available($targetPre, $date, $duration, $timezone);
            }
            $information = [
                'version' => 1, 'request_hash' => $hash, 'outcome' => $outcome,
                'observed_at' => now()->utc()->toIso8601String(), 'venue_name' => $venue->name,
                'court_name' => $court->publicName(), 'timezone' => $timezone,
                'scope' => $pre->scope->value, 'original' => $original, 'alternatives' => $options,
            ];
            $body = match ($outcome) {
                'available' => 'Информация по аренде: время свободно.',
                'booked' => 'Информация по аренде: время занято.',
                default => 'Информация по аренде: требуется дополнительное уточнение.',
            };
            return $this->requests->message($pre, $actor, $body.($comment !== '' ? "\n".$comment : ''),
                'rental_info', $key, ['rental_information' => $information]);
        }, 3);
    }

    /** Only callers with existing thread-view ACL may project this message. */
    public function card(VenueBookingMessage $message, VenueRentalPreRequest $pre, Actor $actor): ?array
    {
        if ($message->type !== 'rental_info' || $message->conversation_id !== $pre->conversation->id
            || $actor->user === null || ! $this->requests->can($actor->user, $pre)) {
            return null;
        }
        $info = $message->rental_information;
        if (($info['version'] ?? null) !== 1) {
            return null;
        }
        $customer = $actor->user?->canonical()->id === $pre->requester_user_id;
        $canAct = $customer && $pre->status === VenueRentalPreRequestStatus::ACTIVE
            && $this->features->enabled(VenueRentalFeature::CONVERSATIONS);
        $make = function (array $row, string $choice) use ($message, $pre, $canAct, $info): array {
            $timezone = $info['timezone'];
            $start = CarbonImmutable::parse($row['starts_at'])->setTimezone($timezone);
            $end = CarbonImmutable::parse($row['ends_at'])->setTimezone($timezone);
            $ask = $choice === 'original' && $info['outcome'] === 'unknown';
            return ['interval' => $start->format('d.m.Y H:i').' — '.$end->format('d.m.Y H:i'),
                'court_name' => $row['court_name'] ?? $info['court_name'],
                'price' => $row['amount_minor'] === null ? null : app(MinorAmountParser::class)->format($row['amount_minor'], $row['currency']).' '.$row['currency'],
                'action_url' => $canAct && $start->isFuture()
                    ? ($ask ? route('account.venue-pre-requests.show', $pre, false).'#pre-request-compose'
                        : ($row['amount_minor'] !== null ? route('account.venue-pre-requests.information.review', [$pre, $message, $choice], false) : null)) : null,
                'action_label' => $ask ? 'Задать вопрос' : ($pre->venue->occupancy_requires_confirmation ? 'Согласовать аренду' : 'Арендовать')];
        };
        $alternatives = [];
        foreach ($info['alternatives'] as $index => $row) {
            $alternatives[] = $make($row, (string) $index);
        }
        return ['outcome' => $info['outcome'], 'venue_name' => $info['venue_name'], 'court_name' => $info['court_name'],
            'observed_at' => CarbonImmutable::parse($info['observed_at'])->setTimezone($info['timezone'])->format('d.m.Y H:i'),
            'original' => $make($info['original'], 'original'), 'alternatives' => $alternatives];
    }

    /** Recheck a historical card; never issue a quote or hold on GET. */
    public function review(VenueRentalPreRequest $pre, VenueBookingMessage $message, Actor $actor, string $choice): array
    {
        $this->requests->assertCan($actor, $pre);
        abort_unless($actor->user?->canonical()->id === $pre->requester_user_id, 403);
        abort_unless($message->conversation_id === $pre->conversation->id && $message->type === 'rental_info', 404);
        abort_unless($pre->status === VenueRentalPreRequestStatus::ACTIVE, 409, 'Уточнение закрыто.');
        abort_unless($pre->venue->isPubliclyVisible() && $pre->court->isPublished(), 409, 'Зал больше недоступен.');
        $info = $message->rental_information;
        abort_unless(($info['version'] ?? null) === 1, 404);
        $row = $choice === 'original' ? ($info['outcome'] === 'available' ? $info['original'] : null)
            : (preg_match('/^[0-2]$/D', $choice) ? ($info['alternatives'][(int) $choice] ?? null) : null);
        abort_unless($row !== null && $row['amount_minor'] !== null, 404);
        $target = $pre->venue->courts()->published()->findOrFail((int) ($row['court_id'] ?? $pre->venue_court_id));
        $targetPre = clone $pre;
        $targetPre->forceFill(['venue_court_id' => $target->id])->setRelation('court', $target);
        $fresh = $this->available($targetPre, CarbonImmutable::parse($row['starts_at']), $row['duration_minutes'],
            $pre->venue->schedule()->value('timezone') ?: config('app.timezone'));
        return ['historical' => $row, 'current' => $fresh, 'submitted' => ['venue_court_id' => $target->id,
            'starts_at' => $fresh['starts_at'], 'duration_minutes' => $row['duration_minutes'], 'scope' => $pre->scope->value]];
    }

    private function interval(VenueRentalPreRequest $pre, CarbonImmutable $start, int $duration, string $timezone): array
    {
        return ['starts_at' => $start->utc()->toIso8601String(), 'ends_at' => $start->addMinutes($duration)->utc()->toIso8601String(),
            'duration_minutes' => $duration, 'amount_minor' => null, 'currency' => null,
            'court_id' => $pre->venue_court_id, 'court_name' => $pre->court->publicName()];
    }

    private function available(VenueRentalPreRequest $pre, CarbonImmutable $start, int $duration, string $timezone): array
    {
        $local = $start->setTimezone($timezone);
        $end = $start->addMinutes($duration)->setTimezone($timezone);
        $from = $local->hour * 60 + $local->minute;
        $to = $local->isSameDay($end) ? $end->hour * 60 + $end->minute : 1440;
        abort_unless($local->isSameDay($end) || $end->equalTo($local->startOfDay()->addDay()), 422, 'Аренда не должна пересекать полночь.');
        // An ordinary native timetable is not itself a confirmed free fact.
        // Imported facts are verified by the strict canonical quote.
        if ($this->imports->activeFor($pre->court) === null) {
            abort_unless($this->occupancy->project($this->occupancy->rows($pre->court, $local->toDateString()), $from, $to)['status'] === 'available',
                409, 'Сначала подтвердите свободное время в расписании.');
        }
        $this->assertCustomerAllowed($pre);
        $price = $this->quotes->preview($pre->venue, $start, $duration, $pre->scope, $pre->requester, $pre->court);
        return [...$this->interval($pre, $start, $duration, $timezone), ...$price];
    }

    private function knownBooked(VenueRentalPreRequest $pre): bool
    {
        $timezone = $pre->venue->schedule()->value('timezone') ?: config('app.timezone');
        $local = $pre->starts_at->setTimezone($timezone);
        $end = $pre->ends_at->setTimezone($timezone);
        $from = $local->hour * 60 + $local->minute;
        $to = $local->isSameDay($end) ? $end->hour * 60 + $end->minute : 1440;
        if ($this->occupancy->project($this->occupancy->rows($pre->court, $local->toDateString()), $from, $to)['status'] === 'booked') {
            return true;
        }
        if (VenueBooking::query()->where('venue_id', $pre->venue_id)
            ->where(fn ($q) => $q->whereNull('venue_court_id')->orWhere('venue_court_id', $pre->venue_court_id))
            ->whereIn('status', VenueBookingStatusEnum::occupyingValues())
            ->where(fn ($q) => $q->whereNull('scope')->orWhereIn('scope', $pre->scope->conflictingValues()))
            ->where('starts_at', '<', $pre->ends_at)->where('ends_at', '>', $pre->starts_at)->exists()) {
            return true;
        }
        $import = $this->imports->activeFor($pre->court);
        return $import !== null && $this->imports->blockingSlots($import, $pre->starts_at, $pre->ends_at)
            ->contains(fn ($slot) => $slot->status === 'booked' && ! $import->snapshot->slotIsStale($slot));
    }

    private function assertCustomerAllowed(VenueRentalPreRequest $pre): void
    {
        abort_unless(app(RentalInquiryCustomerAccess::class)->allows($pre->requester), 403);
        abort_if($this->restrictions->active($pre->venue, $pre->requester, VenueUserRestrictionTypeEnum::RENTAL_REQUEST) !== null, 403);
    }
}
