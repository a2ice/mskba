<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Event\Application\Services\EventVenueInterestService;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\SearchDiscoverableUsers;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\EffectiveCourtPolicy;
use App\Modules\Venue\Application\Services\ManagementScheduleProjection;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Application\Services\VenueCommercialAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Enums\VenueBookingPaymentState;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingConflictException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord;
use App\Modules\VenueBooking\Domain\Services\VenueBookingLifecycle;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An operator records an already agreed external rental. Occupancy belongs to
 * VenueBooking; private descriptive metadata is not an MSKBA customer request.
 */
final readonly class VenueExternalRentalRecords
{
    public const FLOW = 'external';

    public function __construct(
        private ManagementScheduleProjection $projection,
        private VenueAccessResolver $access,
        private VenueCommercialAccess $commercial,
        private EffectiveCourtPolicy $policies,
        private VenueBookingConflictService $conflicts,
        private VenueBookingLifecycle $lifecycle,
        private SearchDiscoverableUsers $directory,
    ) {}

    public function record(Venue $venue, int $courtId, Actor $actor, array $input, bool $backoffice = false): array
    {
        $data = Validator::make($input, [
            ...$this->metadataRules(),
            'record_key' => ['required', 'uuid'],
            'record_confirmed' => ['accepted'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:to'],
            'start' => ['required', 'integer', 'between:0,1439'],
            'end' => ['required', 'integer', 'between:1,1440', 'gt:start'],
            'scope' => ['required', Rule::enum(VenueBookingScopeEnum::class)],
            'version' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ])->validate();

        try {
            return DB::transaction(function () use ($venue, $courtId, $actor, $data, $backoffice) {
                // Same initial venue lock as the ordinary booking lifecycle.
                [$lockedVenue, $court] = $this->lockTarget($venue, $courtId);
                $user = $this->viewer($actor, $court, $backoffice);
                $this->assertManage($user, $court, $actor, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS, $backoffice);
                $financial = $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_PAYMENTS);
                $metadata = $this->metadata($data, $user, $financial);
                $scope = VenueBookingScopeEnum::from($data['scope']);
                $key = strtolower($data['record_key']);
                $hash = hash_hmac('sha256', json_encode([
                    $lockedVenue->id, $court->id, $user->id, $data['date'],
                    (int) $data['start'], (int) $data['end'], $scope->value, $metadata,
                ], JSON_THROW_ON_ERROR), (string) config('app.key'));

                $existing = VenueExternalRentalRecord::query()->where('record_key', $key)->lockForUpdate()->first();
                if ($existing !== null) {
                    $booking = $existing->booking()->lockForUpdate()->firstOrFail();
                    abort_unless($booking->flow === self::FLOW && (int) $booking->venue_id === (int) $lockedVenue->id
                        && (int) $booking->venue_court_id === (int) $court->id
                        && hash_equals($existing->creation_hash, $hash), 409, 'Идентификатор записи уже использован.');
                    return $this->describe($existing, $booking, $user, $financial);
                }

                abort_unless($court->allowsScope($scope === VenueBookingScopeEnum::WHOLE)
                    && $this->policies->resolve($lockedVenue, $court)['is_open'], 422, 'Зал или вариант аренды недоступен.');
                // Do not infer identity between an imported occupied slot and a
                // manually recorded external rental. Reconciliation is separate.
                abort_if(VenueCourtExternalScheduleImport::query()->where('venue_court_id', $court->id)->exists(),
                    422, 'Для интегрированного зала сначала требуется сверка с источником.');

                $prices = $backoffice || $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::MANAGE_BOOKING_POLICY);
                $current = $this->projection->read($lockedVenue, $court, $data['from'], $data['to'], true, $prices);
                abort_unless(hash_equals($current['version'], $data['version']), 409, 'Расписание изменилось. Обновите данные.');
                $start = (int) $data['start'];
                $end = (int) $data['end'];
                $step = $current['step'];
                abort_if($start % $step !== 0 || $end % $step !== 0, 422, 'Интервал не совпадает с шагом расписания.');
                $day = collect($current['days'])->firstWhere('date', $data['date']);
                abort_unless($day !== null, 422);
                foreach ($day['slots'] as $cell) {
                    if ($cell['start'] < $end && $cell['end'] > $start && $cell['hours_open'] === false) {
                        throw ValidationException::withMessages(['start' => 'Интервал включает закрытые часы.']);
                    }
                }
                // Unknown occupancy is permitted: this operation itself records
                // a fact, rather than requesting or quoting a free interval.
                $local = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], $current['timezone']);
                $storage = config('app.timezone', 'UTC');
                $startsAt = $local->addMinutes($start)->setTimezone($storage);
                $endsAt = $local->addMinutes($end)->setTimezone($storage);
                $booking = new VenueBooking([
                    'flow' => self::FLOW, 'venue_id' => $lockedVenue->id, 'venue_court_id' => $court->id,
                    'created_by_actor_id' => $actor->id, 'status' => VenueBookingStatusEnum::CONFIRMED,
                    'scope' => $scope, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
                    'payment_state' => VenueBookingPaymentState::NOT_REQUIRED,
                    'optimistic_version' => 1, 'confirmed_at' => now(),
                    // No public rental route, requester, policy or quote.
                    'public_id' => null, 'requester_user_id' => null,
                ]);
                try {
                    $this->conflicts->lockAndAssertAvailable($lockedVenue, $booking);
                } catch (VenueBookingConflictException) {
                    abort(409, 'Выбранный интервал уже занят.');
                }
                $requested = VenueBooking::query()->where('venue_id', $lockedVenue->id)
                    ->where(fn ($q) => $q->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id))
                    ->where('status', VenueBookingStatusEnum::REQUESTED->value)
                    ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)
                    ->where(fn ($q) => $q->whereNull('scope')->orWhereIn('scope', $scope->conflictingValues()))
                    ->orderBy('id')->lockForUpdate()->first(['id']);
                abort_if($requested !== null, 409, 'В интервале есть действующая заявка. Сначала рассмотрите её.');

                $booking->save();
                $this->lifecycle->recordExternalConfirmation($booking, $actor);
                $record = VenueExternalRentalRecord::query()->create([
                    ...$metadata, 'venue_booking_id' => $booking->id,
                    'record_key' => $key, 'creation_hash' => $hash,
                ]);
                $this->audit($actor, $booking, 'external_rental_recorded');
                return $this->describe($record, $booking, $user, $financial);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Конфликт идентификатора записи. Обновите данные.');
        }
    }

    /**
     * Reconcile a reviewed claim with the existing external-rental registry.
     * The caller holds the claim and venue locks; this method rechecks exact
     * occupied coverage, rather than bypassing the integrated-court guard of record().
     * No provider booking, payment or quote is issued.
     */
    public function recordFromClaim(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim $claim, Actor $actor, array $refresh): VenueExternalRentalRecord
    {
        abort_unless(DB::transactionLevel() > 0
            && $claim->status === \App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus::PENDING, 409);
        // Same private edge ACL as review, including live permission revocation.
        abort_unless(app(VenueExternalRentalClaims::class)->side($claim, $actor) === 'to', 403);
        [$venue, $court] = $this->lockTarget($claim->venue, $claim->venue_court_id);
        $customer = User::query()->findOrFail($claim->requester_user_id);
        abort_unless($customer->canonical_user_id === null && $customer->isConfirmed()
            && ! $customer->isBlocked() && ! $customer->isAnonymized()
            && $venue->isPubliclyVisible() && $venue->allowsOperationalChanges()
            && $court->isPublished() && $court->allowsScope($claim->scope === VenueBookingScopeEnum::WHOLE), 409);
        $start = $claim->starts_at->setTimezone(config('app.timezone'));
        $end = $claim->ends_at->setTimezone(config('app.timezone'));
        abort_unless($start->isFuture(), 409, 'Время уже прошло.');
        // An existing exact record for this same renter can be adopted,
        // but a different or unidentified renter is never reassigned here.
        $existing = VenueExternalRentalRecord::query()->where('renter_kind', 'user')
            ->where('renter_user_id', $customer->id)
            ->whereHas('booking', fn ($query) => $query->where('flow', self::FLOW)
                ->where('venue_id', $venue->id)->where('venue_court_id', $court->id)
                ->where('status', VenueBookingStatusEnum::CONFIRMED->value)->where('scope', $claim->scope->value)
                ->where('starts_at', $claim->starts_at)->where('ends_at', $claim->ends_at))
            ->lockForUpdate()->first();
        if ($existing !== null) {
            abort_if(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()
                ->where('external_rental_record_id', $existing->id)->exists(), 409, 'Аренда уже связана с заявкой.');
            return $existing;
        }

        try {
            $day = app(\App\Modules\Venue\Application\Services\PublicVenueDaySchedule::class)->forDate(
                $venue, $court, $start->toDateString(), viewer: $customer, scope: $claim->scope, refreshContext: $refresh);
        } catch (\InvalidArgumentException $exception) {
            abort(409, 'Не удалось сверить занятость.');
        }
        $from = $start->hour * 60 + $start->minute;
        abort_unless(ExternalRentalClaimEvidence::accepts($day, $from, $from + (int) $start->diffInMinutes($end)),
            409, 'Занятость изменилась. Требуется дополнительная сверка.');
        $booking = new VenueBooking([
            'flow' => self::FLOW, 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
            'created_by_actor_id' => $actor->id, 'status' => VenueBookingStatusEnum::CONFIRMED,
            'scope' => $claim->scope, 'starts_at' => $claim->starts_at, 'ends_at' => $claim->ends_at,
            'payment_state' => VenueBookingPaymentState::NOT_REQUIRED, 'optimistic_version' => 1,
            'confirmed_at' => now(), 'public_id' => null, 'requester_user_id' => null,
        ]);
        try {
            $this->conflicts->lockAndAssertAvailable($venue, $booking);
        } catch (VenueBookingConflictException) {
            abort(409, 'Интервал уже связан с другой арендой.');
        }
        $requested = VenueBooking::query()->where('venue_id', $venue->id)
            ->where(fn ($query) => $query->whereNull('venue_court_id')->orWhere('venue_court_id', $court->id))
            ->where('status', VenueBookingStatusEnum::REQUESTED->value)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->where(fn ($query) => $query->whereNull('scope')->orWhereIn('scope', $claim->scope->conflictingValues()))
            ->orderBy('id')->lockForUpdate()->first(['id']);
        abort_if($requested !== null, 409, 'В интервале есть действующая заявка MSKBA.');
        $booking->save();
        $this->lifecycle->recordExternalConfirmation($booking, $actor);
        $record = VenueExternalRentalRecord::query()->create([
            'venue_booking_id' => $booking->id, 'record_key' => (string) \Illuminate\Support\Str::uuid(),
            'creation_hash' => hash_hmac('sha256', 'claim:'.$claim->public_id, (string) config('app.key')),
            'renter_kind' => 'user', 'renter_user_id' => $customer->id,
        ]);
        $this->audit($actor, $booking, 'external_rental_recorded_from_claim');
        return $record;
    }

    public function list(Venue $venue, int $courtId, Actor $actor, string $date, int $start, int $end, bool $backoffice = false): array
    {
        Validator::make(compact('date', 'start', 'end'), [
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['integer', 'between:0,1439'],
            'end' => ['integer', 'between:1,1440', 'gt:start'],
        ])->validate();
        $court = $venue->courts()->findOrFail($courtId);
        $user = $this->viewer($actor, $court, $backoffice);
        $timezone = config('app.timezone');
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        abort_unless($day->addDay()->getTimestamp() - $day->getTimestamp() === 86400, 422);
        $storage = config('app.timezone', 'UTC');
        $from = $day->addMinutes($start)->setTimezone($storage);
        $until = $day->addMinutes($end)->setTimezone($storage);
        $financial = $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_PAYMENTS);
        $rows = VenueExternalRentalRecord::query()->whereHas('booking', fn ($q) => $q
            ->where('flow', self::FLOW)->where('venue_id', $venue->id)->where('venue_court_id', $court->id)
            ->where('status', VenueBookingStatusEnum::CONFIRMED->value)
            ->where('starts_at', '<', $until)->where('ends_at', '>', $from))
            ->with('booking')->orderBy('id')->limit(101)->get();
        abort_if($rows->count() > 100, 422, 'Сократите выбранный интервал.');
        $manage = $this->canManage($user, $court, $actor, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS, $backoffice);
        $representative = $this->canManage($user, $court, $actor, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS, false);
        return [
            'venue_id' => $venue->id, 'court_id' => $court->id, 'date' => $date, 'start' => $start, 'end' => $end,
            'timezone' => $timezone,
            'records' => $rows->map(fn ($row) => $this->describe($row, $row->booking, $user, $financial) + [
                'link_url' => $representative && config('features.venue_rental.booking_events') && $row->booking->event_id === null
                    && $row->booking->starts_at->isFuture()
                    ? route('account.venues.schedule-studio.external-rentals.link', [
                        'venue' => $venue->id, 'record' => $row->record_key, 'court_id' => $courtId,
                        'version' => $row->booking->optimistic_version,
                    ], false) : null,
            ])->values()->all(),
            'can_create' => $manage && $this->policies->resolve($venue, $court)['is_open']
                && ! VenueCourtExternalScheduleImport::query()->where('venue_court_id', $courtId)->exists(),
            'can_edit' => $manage,
            'can_cancel' => $this->canManage($user, $court, $actor, VenuePermissionEnum::REJECT_BOOKING_REQUESTS, $backoffice),
            'can_view_payments' => $financial,
            'scopes' => array_values(array_filter(array_map(fn ($scope) => $court->allowsScope($scope === VenueBookingScopeEnum::WHOLE) ? $scope->value : null, VenueBookingScopeEnum::cases()))),
            'self' => ['id' => $user->id, 'username' => $user->username],
        ];
    }

    public function update(Venue $venue, int $courtId, Actor $actor, string $recordKey, int $version, array $input, bool $backoffice = false): array
    {
        $data = Validator::make($input, $this->metadataRules(patch: true))->validate();
        return DB::transaction(function () use ($venue, $courtId, $actor, $recordKey, $version, $data, $backoffice) {
            [$lockedVenue, $court] = $this->lockTarget($venue, $courtId);
            $user = $this->viewer($actor, $court, $backoffice);
            $this->assertManage($user, $court, $actor, VenuePermissionEnum::CONFIRM_BOOKING_REQUESTS, $backoffice);
            [$record, $booking] = $this->lockedRecord($lockedVenue, $court, $recordKey, $version);
            $financial = $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_PAYMENTS);
            $metadata = $this->metadata($data, $user, $financial);
            if (! array_key_exists('renter_kind', $data)) {
                unset($metadata['renter_kind'], $metadata['renter_user_id'], $metadata['renter_label']);
            }
            if (! array_key_exists('internal_note', $data)) {
                unset($metadata['internal_note']);
            }
            if (! array_key_exists('agreed_amount_minor', $data) && ! array_key_exists('currency', $data)) {
                unset($metadata['agreed_amount_minor'], $metadata['currency']);
            }
            if ($booking->event_id !== null && array_key_exists('renter_kind', $metadata)
                && ($metadata['renter_kind'] !== $record->renter_kind || $metadata['renter_user_id'] !== $record->renter_user_id
                    || $metadata['renter_label'] !== $record->renter_label)) {
                abort(409, 'Нельзя менять арендатора связанного мероприятия.');
            }
            $record->fill($metadata);
            abort_if($record->isDirty(['renter_kind', 'renter_user_id', 'renter_label'])
                && \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()
                    ->where('external_rental_record_id', $record->id)->exists(),
                409, 'Нельзя менять арендатора подтверждённой заявки.');
            if ($record->isDirty()) {
                $changed = array_keys($record->getDirty());
                $record->save();
                $booking->forceFill(['optimistic_version' => $booking->optimistic_version + 1])->save();
                // Do not copy private notes or financial amounts into shared audit payloads.
                $this->audit($actor, $booking, 'external_rental_metadata_updated', ['changed_fields' => $changed]);
            }
            return $this->describe($record, $booking, $user, $financial);
        }, 3);
    }

    public function cancel(Venue $venue, int $courtId, Actor $actor, string $recordKey, int $version, string $reason, bool $detachEvent = false, bool $backoffice = false): array
    {
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate();
        return DB::transaction(function () use ($venue, $courtId, $actor, $recordKey, $version, $reason, $detachEvent, $backoffice) {
            [$lockedVenue, $court] = $this->lockTarget($venue, $courtId);
            $user = $this->viewer($actor, $court, $backoffice);
            $this->assertManage($user, $court, $actor, VenuePermissionEnum::REJECT_BOOKING_REQUESTS, $backoffice);
            [$record, $booking] = $this->lockedRecord($lockedVenue, $court, $recordKey, $version);
            abort_if($booking->quote_id !== null || $booking->quote_snapshot !== null
                || $booking->paymentAttempt()->exists() || $booking->invoices()->exists()
                || $booking->externalHold()->exists() || $booking->contributionCommitments()->exists(),
                409, 'Связанную аренду необходимо отменить в соответствующем процессе.');
            $linked = Event::withTrashed()->where('booking_id', $booking->id)->lockForUpdate()->first();
            abort_unless(($booking->event_id !== null || $linked !== null) === $detachEvent,
                409, 'Связь с мероприятием изменилась или её снятие не подтверждено.');
            if ($detachEvent) {
                // Both link directions must agree. Keep the event and games unchanged.
                abort_unless($linked !== null && (int) $linked->id === (int) $booking->event_id
                    && (int) $linked->venue_id === (int) $booking->venue_id
                    && data_get($linked->booking_snapshot, 'external_record')
                    && data_get($linked->booking_snapshot, 'independent_link')
                    && ! $linked->trainingSession()->exists() && $booking->starts_at->isFuture()
                    && in_array($linked->status, [EventStatusEnum::DRAFT, EventStatusEnum::PUBLISHED, EventStatusEnum::CANCELLED], true),
                    409, 'Связанное мероприятие требует отдельной обработки.');
                app(EventVenueInterestService::class)->releaseLinkedBooking($booking);
            }
            $this->lifecycle->recordExternalCancellation($booking, $actor, CarbonImmutable::now(), $reason, $version);
            app(VenueExternalRentalClaims::class)->recordCancellation($record, $actor);
            $this->audit($actor, $booking, 'external_rental_cancellation_recorded',
                $linked === null ? [] : ['detached_event_id' => $linked->id]);
            if ($linked !== null && ! $linked->trashed()) {
                $organizer = $linked->organizerActor?->user?->canonical();
                if ($organizer !== null && ! $organizer->trashed() && ! $organizer->isAnonymized() && ! $organizer->isBlocked()) {
                    app(CreateUserNotificationHandler::class)->handle(new CreateUserNotificationDTO(
                        userId: $organizer->id, type: UserNotificationTypeEnum::SYSTEM,
                        title: 'Внешняя аренда отменена',
                        body: 'Площадка зафиксировала отмену внешней аренды. Мероприятие не отменено автоматически; проверьте его расписание.',
                        actionUrl: route('events.show', $linked->routeIdentifier()), actionText: 'К мероприятию',
                        payload: ['source' => 'external_rental.cancelled', 'event_id' => $linked->id, 'delivery_channels' => ['in_app']],
                    ), deferEventUntilCommit: true);
                }
            }
            return $this->describe($record, $booking, $user,
                $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_PAYMENTS));
        }, 3);
    }

    private function lockTarget(Venue $venue, int $courtId): array
    {
        $locked = Venue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();
        $court = $locked->courts()->whereKey($courtId)->lockForUpdate()->firstOrFail();
        $court->setRelation('venue', $locked);
        return [$locked, $court];
    }

    public function canView(User $user, VenueCourt $court, bool $backoffice = false): bool
    {
        $user = $user->canonical();
        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed()
            && ! $user->isAnonymized()
            && ($backoffice
                ? app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows($user, $court->venue)
                    && app(VenueBookingBackofficeAccess::class)->canView($user)
                : $this->commercial->allowsForCourt($user, $court, VenuePermissionEnum::VIEW_BOOKING_REQUESTS));
    }

    private function viewer(Actor $actor, VenueCourt $court, bool $backoffice): User
    {
        $user = $actor->user_id === null ? null : User::query()->find($actor->user_id)?->canonical();
        abort_unless($user !== null && $this->canView($user, $court, $backoffice), 403);
        return $user;
    }

    private function canManage(User $user, VenueCourt $court, Actor $actor, VenuePermissionEnum $permission, bool $backoffice): bool
    {
        return $backoffice
            ? $this->canView($user, $court, true) && app(VenueBookingBackofficeAccess::class)->canManage($user)
            : $this->access->canEditCourtSchedule($user, $court, $actor)
                && $this->commercial->allowsForCourt($user, $court, $permission);
    }

    private function assertManage(User $user, VenueCourt $court, Actor $actor, VenuePermissionEnum $permission, bool $backoffice): void
    {
        abort_unless($this->canManage($user, $court, $actor, $permission, $backoffice), 403);
    }

    private function lockedRecord(Venue $venue, VenueCourt $court, string $key, int $version): array
    {
        Validator::make(['key' => $key, 'version' => $version], [
            'key' => ['required', 'uuid'], 'version' => ['integer', 'min:1'],
        ])->validate();
        $record = VenueExternalRentalRecord::query()->where('record_key', strtolower($key))
            ->whereHas('booking', fn ($q) => $q->where('flow', self::FLOW)
                ->where('venue_id', $venue->id)->where('venue_court_id', $court->id))
            ->lockForUpdate()->firstOrFail();
        $booking = $record->booking()->lockForUpdate()->firstOrFail();
        abort_unless($booking->optimistic_version === $version && $booking->status === VenueBookingStatusEnum::CONFIRMED,
            409, 'Запись изменилась или отменена. Обновите данные.');
        return [$record, $booking];
    }

    private function metadataRules(bool $patch = false): array
    {
        return [
            'renter_kind' => [...($patch ? ['sometimes'] : []), 'required', Rule::in(['user', 'label', 'unknown'])],
            'renter_user_id' => ['required_if:renter_kind,user', 'prohibited_unless:renter_kind,user', 'nullable', 'integer', 'min:1'],
            'renter_label' => ['required_if:renter_kind,label', 'prohibited_unless:renter_kind,label', 'nullable', 'string', 'max:150'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'agreed_amount_minor' => ['nullable', 'integer', 'between:0,999999999999'],
            'currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
        ];
    }

    private function metadata(array $data, User $viewer, bool $financial): array
    {
        $renter = null;
        $kind = $data['renter_kind'] ?? 'unknown';
        if ($kind === 'user') {
            $renter = $this->visibleRenter($viewer, (int) $data['renter_user_id']);
            if ($renter === null || ! $renter->isConfirmed() || $renter->isBlocked() || $renter->trashed() || $renter->isAnonymized()) {
                throw ValidationException::withMessages(['renter_user_id' => 'Пользователь недоступен.']);
            }
        }
        $label = $kind === 'label' ? trim($data['renter_label']) : null;
        if ($label === '') {
            throw ValidationException::withMessages(['renter_label' => 'Укажите обозначение арендатора.']);
        }
        $amount = isset($data['agreed_amount_minor']) ? (int) $data['agreed_amount_minor'] : null;
        $currency = $data['currency'] ?? null;
        abort_if(! $financial && (array_key_exists('agreed_amount_minor', $data) || array_key_exists('currency', $data)), 403);
        if (($amount === null) !== ($currency === null)) {
            throw ValidationException::withMessages(['currency' => 'Сумму и валюту нужно указать вместе.']);
        }
        return [
            'renter_kind' => $kind, 'renter_user_id' => $renter?->id, 'renter_label' => $label,
            'internal_note' => $data['internal_note'] ?? null,
            'agreed_amount_minor' => $amount, 'currency' => $currency,
        ];
    }

    private function visibleRenter(User $viewer, int $id): ?User
    {
        $candidate = in_array($id, $viewer->identityIds(), true)
            ? $viewer
            : $this->directory->findVisibleById($viewer, $id, requiredStatus: UserStatusEnum::CONFIRMED);
        return $candidate !== null && $candidate->isConfirmed() && ! $candidate->isBlocked()
            && ! $candidate->trashed() && ! $candidate->isAnonymized() ? $candidate : null;
    }

    private function describe(VenueExternalRentalRecord $record, VenueBooking $booking, User $viewer, bool $financial): array
    {
        $renter = $record->renter_user_id === null ? null : $this->visibleRenter($viewer, $record->renter_user_id);
        $valid = $renter !== null;
        return [
            'record_key' => $record->record_key, 'version' => $booking->optimistic_version,
            'status' => $booking->status->value, 'channel' => 'external', 'source' => 'manual',
            'event_linked' => $booking->event_id !== null,
            'court_id' => $booking->venue_court_id, 'scope' => $booking->scope->value,
            'starts_at' => $booking->starts_at->utc()->toIso8601String(), 'ends_at' => $booking->ends_at->utc()->toIso8601String(),
            'renter_kind' => $record->renter_kind,
            'renter_hidden' => $record->renter_kind === 'user' && ! $valid,
            'renter_user_id' => $valid ? $renter->id : null, 'renter_label' => $record->renter_label,
            'renter_username' => $valid ? $renter->username : null, 'internal_note' => $record->internal_note,
            'financial' => $financial ? ['agreed_amount_minor' => $record->agreed_amount_minor, 'currency' => $record->currency] : null,
        ];
    }

    private function audit(Actor $actor, VenueBooking $booking, string $event, array $metadata = []): void
    {
        AuditLog::query()->create([
            'actor_id' => $actor->id, 'auditable_type' => VenueBooking::class, 'auditable_id' => $booking->id,
            'event' => $event, 'old_values' => [], 'new_values' => ['version' => $booking->optimistic_version],
            'metadata' => [...$metadata, 'venue_id' => $booking->venue_id, 'court_id' => $booking->venue_court_id],
        ]);
    }
}
