<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Event\Domain\Enums\VenueBookingScopeEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\PublicVenueDaySchedule;
use App\Modules\Venue\Application\Services\VenueUserRestrictionService;
use App\Modules\Venue\Domain\Enums\VenueUserRestrictionTypeEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus as Status;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim as Claim;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaimFile;
use App\Modules\VenueBooking\Infrastructure\Jobs\PublishRentalConversationChange;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** A non-occupying claim; no quote, hold, invoice, or external booking command. */
final readonly class VenueExternalRentalClaims
{
    // Provisional channel keys shared with the UI Studio. The product channel
    // dictionary is not yet wired; null represents "Не определено".
    public const CHANNELS = ['venue_site', 'phone', 'other'];
    public const CHANNEL_LABELS = ['venue_site' => 'Сайт площадки', 'phone' => 'По телефону', 'other' => 'Другой канал'];
    private const MIMES = ['image/jpeg', 'image/png', 'application/pdf', 'text/plain'];

    public function __construct(
        private PublicVenueDaySchedule $schedule,
        private RentalConversationChains $chains,
        private RentalConversationAccess $access,
    ) {}

    public function available(): bool
    {
        return (bool) config('features.venue_rental.rental_flow')
            && (bool) config('features.venue_rental.conversations')
            && (bool) config('features.venue_rental.private_conversations');
    }

    private function enabled(): void
    {
        abort_unless($this->available(), 404);
    }

    /** Private, explicitly requested projection; never part of public calendar caching. */
    public function calendarDetails(?Actor $actor, Venue $venue, VenueCourt $court, CarbonImmutable $first, CarbonImmutable $last, VenueBookingScopeEnum $scope): array
    {
        $user = $actor?->user?->canonical();
        if (! $this->available() || $user === null || ! $user->isConfirmed() || $user->isBlocked()
            || $user->trashed() || $user->isAnonymized()) {
            return [];
        }
        $query = Claim::query()->where('venue_id', $venue->id)->where('venue_court_id', $court->id)
            ->whereIn('scope', $scope->conflictingValues())
            ->where('starts_at', '<', $last->addDay()->startOfDay())
            ->where('ends_at', '>', $first->startOfDay());
        if (! app(VenueBookingBackofficeAccess::class)->canManage($user)) {
            $query->whereIn('requester_user_id', $user->identityIds());
        }
        $result = [];
        foreach ($query->with('chain.edges')->orderByDesc('id')->limit(200)->get() as $claim) {
            $edge = $claim->chain?->edges->first();
            if ($edge === null || $this->access->side($edge, $user) === null) {
                continue;
            }
            $start = $claim->starts_at->setTimezone(config('app.timezone'));
            $end = $claim->ends_at->setTimezone(config('app.timezone'));
            $result[$start->toDateString()][] = [
                'starts_at' => $start->format('H:i'), 'ends_at' => $end->isStartOfDay() && $end->toDateString() !== $start->toDateString() ? '24:00' : $end->format('H:i'),
                'status' => $claim->status->value, 'label' => $claim->status->label().($claim->source_check_state && $claim->source_check_state !== ExternalClaimSourceReconciliation::BOOKED && $claim->status === Status::CONFIRMED ? ' · Требуется сверка с источником' : ''),
                'mine' => in_array($claim->requester_user_id, $user->identityIds(), true),
                'conversation_url' => route('account.rental-conversations.show', $edge),
            ];
        }
        return $result;
    }

    /** Keep external rows separate from ordinary payment/booking commands. */
    public function ownedPage(Actor $actor, int $page = 1): array
    {
        if (! $this->available()) {
            return ['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1]];
        }
        $user = $actor->user?->canonical();
        if ($user === null || ! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized()) {
            return ['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1]];
        }
        $paginator = Claim::query()->whereIn('requester_user_id', $user->identityIds())
            ->with(['venue', 'court', 'chain.edges', 'record.booking.event', 'plannedEvent'])
            ->latest('updated_at')->paginate(15, ['*'], 'external_page', max(1, $page));
        $rows = [];
        foreach ($paginator->items() as $claim) {
            $edge = $claim->chain?->edges->first();
            if ($edge === null || $this->access->side($edge, $user) !== 'from') continue;
            $booking = $claim->record?->booking;
            $event = $booking?->event;
            $planned = $claim->plannedEvent;
            $rows[] = [
                'id' => $claim->public_id, 'venue' => $claim->venue?->name, 'court' => $claim->court?->publicName(),
                'starts_at' => $claim->starts_at->toIso8601String(), 'ends_at' => $claim->ends_at->toIso8601String(),
                'status' => $claim->status->value, 'status_label' => $claim->status->label(),
                'source_check_label' => $claim->status === Status::CONFIRMED ? ExternalClaimSourceReconciliation::label($claim->source_check_state) : null,
                'conversation_url' => route('account.rental-conversations.show', $edge),
                'event_url' => $event !== null && $event->organizerActor()->whereIn('user_id', $user->identityIds())->exists() ? route('events.show', $event->routeIdentifier()) : null,
                'planned_event_url' => $planned && $planned->isPreparationDraft() && $planned->organizerActor()->whereIn('user_id', $user->identityIds())->exists() ? route('events.show', $planned->routeIdentifier()) : null,
                'link_url' => app(ExternalRentalClaimEvents::class)->eligible($claim) ? route('account.external-rental-claims.link', $claim) : null,
            ];
        }
        return ['data' => $rows, 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage()]];
    }

    private function user(Actor $actor): User
    {
        $user = $actor->user?->canonical();
        abort_unless($user !== null && $user->isConfirmed() && ! $user->isBlocked()
            && ! $user->trashed() && ! $user->isAnonymized(), 403);
        return $user;
    }

    private function metadataRules(): array
    {
        return [
            'channel' => ['nullable', Rule::in(self::CHANNELS)],
            'comment' => ['nullable', 'string', 'max:4000'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimetypes:'.implode(',', self::MIMES)],
        ];
    }

    public function create(Actor $actor, Venue $reference, array $input, ?\App\Modules\Event\Domain\Models\Event $plannedEvent = null, ?int $eventVersion = null, bool $adoptSchedule = false): Claim
    {
        $this->enabled();
        $user = $this->user($actor);
        $data = Validator::make($input, [
            ...$this->metadataRules(),
            'venue_court_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'scope' => ['required', Rule::enum(VenueBookingScopeEnum::class)],
            'idempotency_key' => ['required', 'uuid'],
        ])->validate();
        $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['starts_at'], config('app.timezone'));
        $minutes = (int) $data['duration_minutes'];
        $scope = VenueBookingScopeEnum::from($data['scope']);
        $from = $start->hour * 60 + $start->minute;
        abort_unless($start->format('Y-m-d\TH:i') === $data['starts_at']
            && $from + $minutes <= 1440
            && $start->startOfDay()->addDay()->getTimestamp() - $start->startOfDay()->getTimestamp() === 86400, 422, 'Некорректный интервал.');
        $end = $start->addMinutes($minutes);
        $channel = $data['channel'] ?? null;
        $comment = trim((string) ($data['comment'] ?? '')) ?: null;
        $file = $data['attachment'] ?? null;
        $hash = hash_hmac('sha256', json_encode([$reference->id, (int) $data['venue_court_id'],
            $start->utc()->toIso8601String(), $minutes, $scope->value, $channel, $comment,
            $file ? hash_file('sha256', $file->getRealPath()) : null, ...($plannedEvent === null ? [] : [$plannedEvent->id, $eventVersion, $adoptSchedule])], JSON_THROW_ON_ERROR), (string) config('app.key'));
        $path = null;
        $key = strtolower($data['idempotency_key']);
        // Check a retry before refreshing external sources. Re-check under lock.
        $existing = Claim::query()->where('requester_user_id', $user->id)->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Ключ заявки уже использован.');
            return $existing;
        }
        abort_unless($reference->isPubliclyVisible(), 404);
        $court = $reference->courts()->published()->findOrFail($data['venue_court_id']);
        $refresh = $this->schedule->refreshForCourt($reference, $court);
        try {
            $claim = DB::transaction(function () use ($actor, $reference, $court, $user, $data, $start, $end, $from, $minutes, $scope, $channel, $comment, $file, $hash, $key, $refresh, $plannedEvent, $eventVersion, $adoptSchedule, &$path): Claim {
                $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                abort_unless($user->canonical_user_id === null && $user->isConfirmed() && ! $user->isBlocked()
                    && ! $user->isAnonymized(), 403);
                $existing = Claim::query()->where('requester_user_id', $user->id)->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Ключ заявки уже использован.');
                    return $existing;
                }
                $venue = Venue::query()->lockForUpdate()->findOrFail($reference->id);
                abort_unless($venue->isPubliclyVisible() && $venue->allowsOperationalChanges(), 404);
                $court = VenueCourt::query()->where('venue_id', $venue->id)->lockForUpdate()->findOrFail($court->id);
                abort_unless($court->isPublished() && $court->allowsScope($scope === VenueBookingScopeEnum::WHOLE), 422);
                abort_if(app(VenueUserRestrictionService::class)->active($venue, $user, VenueUserRestrictionTypeEnum::RENTAL_REQUEST) !== null, 403);
                abort_unless($start->isFuture(), 422, 'Время уже прошло.');
                try {
                    $day = $this->schedule->forDate($venue, $court, $start->toDateString(),
                        viewer: $user, viewerActor: $actor, scope: $scope, refreshContext: $refresh);
                } catch (\InvalidArgumentException $exception) {
                    abort(422, 'Расписание недоступно для выбранной даты.');
                }
                abort_unless(ExternalRentalClaimEvidence::accepts($day, $from, $from + $minutes), 409, 'Занятость изменилась. Обновите расписание.');
                // Competing claims from other people may be reviewed; an unverified
                // request must not lock inventory or prevent the real renter applying.
                $duplicate = Claim::query()->where('requester_user_id', $user->id)
                    ->where('venue_court_id', $court->id)->where('starts_at', '<', $end)->where('ends_at', '>', $start)
                    ->whereIn('scope', $scope->conflictingValues())
                    ->whereIn('status', [Status::PENDING->value, Status::CONFIRMED->value, Status::BLOCKED->value])->exists();
                abort_if($duplicate, 409, 'На этот интервал уже есть ваша заявка.');
                $eventContext = null;
                if ($plannedEvent !== null) {
                    $lockedEvent = \App\Modules\Event\Domain\Models\Event::query()->lockForUpdate()->findOrFail($plannedEvent->id);
                    $eventContext = app(ExternalRentalClaimEvents::class)->contextForEvent($lockedEvent, $actor, $venue->id,
                        (int) $eventVersion, $court->id, $start, $end, $scope, $adoptSchedule);
                }
                $claim = Claim::query()->create([
                    'planned_event_id' => $plannedEvent?->id, 'planned_event_context' => $eventContext,
                    'public_id' => (string) Str::uuid(), 'venue_id' => $venue->id, 'venue_court_id' => $court->id,
                    'requester_user_id' => $user->id, 'created_by_actor_id' => $actor->id,
                    'idempotency_key' => $key, 'payload_hash' => $hash, 'scope' => $scope,
                    'starts_at' => $start, 'ends_at' => $end, 'channel' => $channel, 'comment' => $comment,
                    'status' => Status::PENDING, 'version' => 1,
                ]);
                $this->chains->recordExternalClaim($claim, $venue, $court, $user);
                if ($file !== null) {
                    $this->attach($claim, $actor, $file, $path);
                }
                $this->revision($claim, $actor);
                $this->audit($claim, $actor, 'external_claim_created', [], ['status' => Status::PENDING->value, 'has_file' => $file !== null]);
                $this->notify($claim, 'to', 'Новая заявка на подтверждение внешней аренды', 'Пользователь ожидает рассмотрения заявки.');
                return $claim;
            });
        } catch (\Throwable $exception) {
            if ($path !== null) Storage::disk('local')->delete($path);
            throw $exception;
        }
        $this->publish($claim);
        return $claim;
    }

    public function side(Claim $claim, Actor $actor): string
    {
        $this->enabled();
        $user = $this->user($actor);
        $edge = $claim->chain?->edges()->first();
        abort_unless($edge !== null, 404);
        $side = $this->access->side($edge, $user);
        abort_unless($side !== null, 403);
        return $side;
    }

    public function describe(Claim $claim, Actor $actor): array
    {
        $side = $this->side($claim, $actor);
        return [
            'event_link_url' => $side === 'from' && app(ExternalRentalClaimEvents::class)->eligible($claim) ? route('account.external-rental-claims.link', $claim) : null,
            'preliminary_event_linked' => $claim->planned_event_id !== null,
            'id' => $claim->public_id, 'venue_id' => $claim->venue_id, 'court_id' => $claim->venue_court_id,
            'starts_at' => $claim->starts_at->toIso8601String(), 'ends_at' => $claim->ends_at->toIso8601String(),
            'scope' => $claim->scope->value, 'status' => $claim->status->value, 'status_label' => $claim->status->label(),
            'source_check_state' => $claim->status === Status::CONFIRMED ? $claim->source_check_state : null,
            'source_check_label' => $claim->status === Status::CONFIRMED ? ExternalClaimSourceReconciliation::label($claim->source_check_state) : null,
            'channel' => $claim->channel, 'comment' => $claim->comment, 'review_reason' => $claim->review_reason,
            'can_upload' => $claim->status === Status::PENDING,
            'version' => $claim->version, 'can_review' => $side === 'to' && $claim->status === Status::PENDING,
            'conversation_url' => route('account.rental-conversations.show', $claim->chain->edges()->firstOrFail()),
            'history' => DB::table('venue_external_rental_claim_revisions')->where('claim_id', $claim->id)->orderBy('version')->get(['version', 'status', 'channel', 'comment', 'review_reason', 'created_at'])->all(),
            'files' => $claim->files()->orderBy('id')->get()->map(fn ($file) => [
                'id' => $file->public_id, 'name' => $file->name, 'mime' => $file->mime, 'size' => $file->size,
                'evidence' => $file->evidence_at !== null, 'from_chat' => $file->message_id !== null,
                'url' => route('account.external-rental-claims.files', [$claim, $file->public_id]),
            ])->all(),
        ];
    }

    public function review(Claim $reference, Actor $actor, array $input): Claim
    {
        $this->enabled();
        $data = Validator::make($input, [
            ...$this->metadataRules(),
            'version' => ['required', 'integer', 'min:1'],
            'evidence_file_id' => ['nullable', 'uuid'],
            'decision' => ['nullable', Rule::in(['confirm', 'reject', 'block'])],
            'verified' => ['required_if:decision,confirm', 'accepted_if:decision,confirm'],
            'reason' => ['nullable', 'required_with:decision', 'string', 'max:4000'],
        ])->validate();
        abort_unless($this->side($reference, $actor) === 'to', 403);
        $refresh = ($data['decision'] ?? null) === 'confirm'
            ? $this->schedule->refreshForCourt($reference->venue, $reference->court) : [];
        $path = null;
        try {
            $claim = DB::transaction(function () use ($reference, $actor, $data, $refresh, &$path): Claim {
                User::query()->whereKey($reference->requester_user_id)->lockForUpdate()->firstOrFail();
                Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
                $claim = Claim::query()->lockForUpdate()->findOrFail($reference->id);
                abort_unless($this->side($claim, $actor) === 'to', 403);
                abort_unless($claim->status === Status::PENDING && $claim->version === (int) $data['version'], 409, 'Заявка изменилась. Обновите данные.');
                $old = ['status' => $claim->status->value, 'version' => $claim->version];
                // Preserve previous evidence; a new file never replaces an old one.
                if (array_key_exists('channel', $data)) $claim->channel = $data['channel'];
                if (array_key_exists('comment', $data)) $claim->comment = trim((string) $data['comment']) ?: null;
                if (! empty($data['attachment'])) $this->attach($claim, $actor, $data['attachment'], $path);
                if (! empty($data['evidence_file_id'])) {
                    $document = $claim->files()->where('public_id', $data['evidence_file_id'])->whereNotNull('message_id')->lockForUpdate()->firstOrFail();
                    if ($document->evidence_at === null) {
                        $document->update(['evidence_by_actor_id' => $actor->id, 'evidence_at' => now()]);
                        $this->audit($claim, $actor, 'external_claim_chat_evidence_selected', [], ['file_id' => $document->public_id]);
                    }
                }
                $preliminaryEvent = $claim->planned_event_id;
                $directEventContext = $claim->planned_event_context !== null;
                $linkedPreliminaryEvent = false;
                if (! empty($data['decision'])) {
                    if ($data['decision'] === 'confirm') {
                        $record = app(VenueExternalRentalRecords::class)->recordFromClaim($claim, $actor, $refresh);
                        $claim->external_rental_record_id = $record->id;
                        $claim->status = Status::CONFIRMED;
                        app(ExternalClaimSourceReconciliation::class)->initialize($claim, $claim->court);
                        $linkedPreliminaryEvent = app(ExternalRentalClaimEvents::class)->complete($claim, $record->booking);
                    } else {
                        $claim->status = $data['decision'] === 'block' ? Status::BLOCKED : Status::REJECTED;
                        $claim->planned_event_id = null;
                        $claim->planned_event_context = null;
                    }
                    $claim->review_reason = trim($data['reason']);
                    abort_if($claim->review_reason === '', 422, 'Укажите причину.');
                    $claim->reviewed_by_actor_id = $actor->id;
                    $claim->reviewed_at = now();
                }
                $changed = array_keys($claim->getDirty());
                $claim->version++;
                $claim->save();
                $this->revision($claim, $actor);
                $this->audit($claim, $actor, 'external_claim_reviewed', $old, [
                    'status' => $claim->status->value, 'version' => $claim->version,
                    'changed_fields' => $changed, 'file_added' => $path !== null,
                ]);
                if (! empty($data['decision'])) {
                    $message = $claim->status->label();
                    if ($preliminaryEvent !== null) {
                        $message .= $directEventContext
                            ? ($linkedPreliminaryEvent ? '. Мероприятие связано с подтверждённой арендой.' : '. Предварительная связь снята. Проверьте мероприятие и условия аренды.')
                            : ($linkedPreliminaryEvent ? '. Черновик связан с подтверждённой арендой.'
                                : '. Предварительная связь снята. Проверьте черновик и условия аренды.');
                    }
                    $this->notify($claim, 'from', 'Решение по внешней аренде', $message);
                }
                return $claim;
            });
        } catch (\Throwable $exception) {
            if ($path !== null) Storage::disk('local')->delete($path);
            throw $exception;
        }
        $this->publish($claim);
        return $claim;
    }

    public function recordSourceCheck(Claim $claim, ?string $previous): void
    {
        AuditLog::query()->create([
            'actor_id' => null, 'auditable_type' => Claim::class, 'auditable_id' => $claim->id,
            'event' => 'external_claim_source_check_changed', 'old_values' => ['state' => $previous],
            'new_values' => ['state' => $claim->source_check_state], 'metadata' => ['snapshot_id' => $claim->source_snapshot_id],
        ]);
        if ($this->available()) {
            $label = ExternalClaimSourceReconciliation::label($claim->source_check_state);
            $this->notify($claim, 'from', 'Сверка внешней аренды', $label);
            $this->notify($claim, 'to', 'Сверка внешней аренды', $label);
            $this->publish($claim);
        }
    }

    public function recordModeratorChange(Claim $claim, Actor $actor): void
    {
        $this->revision($claim, $actor);
        $this->notify($claim, 'to', 'Вам передана заявка на внешнюю аренду', 'Откройте заявку для рассмотрения.');
        $this->publish($claim);
    }

    public function recordEventChange(Claim $claim, Actor $actor, ?int $previous): void
    {
        $this->revision($claim, $actor);
        $this->audit($claim, $actor, 'external_claim_event_link_changed', ['planned_event_id' => $previous], ['planned_event_id' => $claim->planned_event_id, 'version' => $claim->version]);
        $this->publish($claim);
    }

    /** Existing external-rental cancellation holds the venue lock. */
    public function recordCancellation(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord $record, Actor $actor): void
    {
        abort_unless(DB::transactionLevel() > 0
            && $record->booking()->firstOrFail()->status === \App\Modules\Event\Domain\Enums\VenueBookingStatusEnum::CANCELLED, 409);
        $claim = Claim::query()->where('external_rental_record_id', $record->id)->lockForUpdate()->first();
        if ($claim === null || $claim->status !== Status::CONFIRMED) {
            return;
        }
        $old = ['status' => $claim->status->value, 'version' => $claim->version];
        $claim->status = Status::CANCELLED;
        $claim->version++;
        $claim->save();
        $this->revision($claim, $actor);
        $this->audit($claim, $actor, 'external_claim_rental_cancelled', $old, [
            'status' => $claim->status->value, 'version' => $claim->version,
        ]);
        $this->publish($claim);
    }

    /** Upload into the existing private chat; moderator can select it as evidence later. */
    public function uploadChatFile(Claim $reference, Actor $actor, array $input): Claim
    {
        $this->enabled();
        $this->side($reference, $actor);
        $data = Validator::make($input, [
            'attachment' => ['required', 'file', 'max:10240', 'mimetypes:'.implode(',', self::MIMES)],
            'client_id' => ['required', 'uuid'],
        ])->validate();
        $file = $data['attachment'];
        $hash = hash_file('sha256', $file->getRealPath());
        $path = null;
        try {
            $claim = DB::transaction(function () use ($reference, $actor, $data, $file, $hash, &$path): Claim {
                Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
                $claim = Claim::query()->lockForUpdate()->findOrFail($reference->id);
                $this->side($claim, $actor);
                $existing = $claim->files()->where('uploaded_by_actor_id', $actor->id)->where('client_id', $data['client_id'])->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->content_hash, $hash), 409, 'Ключ документа уже использован.');
                    return $claim;
                }
                abort_unless($claim->status === Status::PENDING, 409, 'Заявка уже рассмотрена.');
                $edge = $claim->chain->edges()->firstOrFail();
                // Use the ordinary private message path and its recipient/ACL checks.
                abort_if(\App\Modules\VenueBooking\Domain\Models\RentalConversationMessage::query()
                    ->where('edge_id', $edge->id)->where('author_actor_id', $actor->id)->where('client_id', $data['client_id'])->exists(), 409);
                $message = app(RentalConversationMessages::class)->send($edge, $actor, $data['client_id'], 'Прикреплён документ');
                $document = $this->attach($claim, $actor, $file, $path, [
                    'message_id' => $message->id, 'client_id' => $data['client_id'], 'content_hash' => $hash,
                    'evidence_by_actor_id' => null, 'evidence_at' => null,
                ]);
                $this->audit($claim, $actor, 'external_claim_chat_file_uploaded', [], ['file_id' => $document->public_id]);
                return $claim;
            });
        } catch (\Throwable $exception) {
            if ($path !== null) Storage::disk('local')->delete($path);
            throw $exception;
        }
        return $claim;
    }

    public function file(Claim $claim, Actor $actor, string $fileId): VenueExternalRentalClaimFile
    {
        $this->side($claim, $actor);
        return $claim->files()->where('public_id', $fileId)->firstOrFail();
    }

    private function attach(Claim $claim, Actor $actor, UploadedFile $file, ?string &$path, array $metadata = []): VenueExternalRentalClaimFile
    {
        abort_unless($file->isValid() && $file->getSize() > 0 && $file->getSize() <= 10 * 1024 * 1024
            && in_array($file->getMimeType(), self::MIMES, true), 422);
        abort_if($claim->files()->count() >= 20, 422, 'Превышено количество документов.');
        // Every proof belongs to the claim subject, even when uploaded by staff.
        // Match the identity cleanup allowlist; never use a client-supplied path.
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf', 'text/plain' => 'txt',
        };
        $stored = $file->storeAs('venue-external-rental-claims/'.$claim->requester_user_id, Str::uuid().'.'.$extension, 'local');
        abort_unless(is_string($stored) && $stored !== '', 503, 'Не удалось сохранить документ.');
        $path = $stored;
        return $claim->files()->create([
            'evidence_by_actor_id' => $actor->id, 'evidence_at' => now(), ...$metadata,
            'public_id' => (string) Str::uuid(), 'uploaded_by_actor_id' => $actor->id, 'path' => $path,
            'name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'mime' => $file->getMimeType(), 'size' => $file->getSize(),
        ]);
    }

    // Private revisions retain the initial comment and every moderator edit;
    // shared audit events never carry raw comments, documents or reasons.
    private function revision(Claim $claim, Actor $actor): void
    {
        DB::table('venue_external_rental_claim_revisions')->insert([
            'claim_id' => $claim->id, 'actor_id' => $actor->id, 'version' => $claim->version,
            'status' => $claim->status->value, 'channel' => $claim->channel, 'comment' => $claim->comment,
            'review_reason' => $claim->review_reason, 'created_at' => now(),
        ]);
    }

    private function audit(Claim $claim, Actor $actor, string $event, array $old, array $new): void
    {
        AuditLog::query()->create([
            'actor_id' => $actor->id, 'auditable_type' => Claim::class, 'auditable_id' => $claim->id,
            'event' => $event, 'old_values' => $old, 'new_values' => $new, 'metadata' => ['venue_id' => $claim->venue_id],
        ]);
    }

    // Persist only a generic in-app notice; private details are read through
    // the same conversation ACL when the recipient opens the link.
    private function notify(Claim $claim, string $side, string $title, string $body): void
    {
        $edge = $claim->chain?->edges()->first();
        if ($edge === null) return;
        $handler = app(\App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler::class);
        foreach ($this->access->currentParticipants($edge)[$side] as $userId) {
            $handler->handle(new \App\Modules\Notification\Application\DTO\CreateUserNotificationDTO(
                (int) $userId, \App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum::SYSTEM,
                $title, $body, route('account.rental-conversations.show', $edge), 'Открыть заявку',
                ['delivery_channels' => ['in_app'], 'source' => 'external_rental_claim'],
            ), deferEventUntilCommit: true);
        }
    }

    private function publish(Claim $claim): void
    {
        $edge = $claim->chain?->edges()->first();
        if ($edge !== null) rescue(fn () => PublishRentalConversationChange::dispatch($edge->id)->afterCommit());
    }
}
