<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum as Status;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipationInvoice;
use App\Modules\Event\Domain\Models\EventParticipationInvoiceTemplate;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Organizer's accounts receivable, deliberately independent of venue rental,
 * wallet balances and verified payment-provider transactions.
 */
final class EventParticipationInvoiceService
{
    public function __construct(
        private readonly EventManagementAccess $access,
        private readonly EventIdentityParticipationService $participants,
        private readonly EventParticipationInvitationService $invitations,
        private readonly CreateUserNotificationHandler $notifications,
    ) {}

    public function canManage(Event $event, Actor $actor): bool
    {
        $user = $actor->user?->canonical();

        return $user !== null && $user->isConfirmed() && ! $user->isAnonymized() && ! $user->isBlocked() && ! $user->trashed()
            && $this->access->allows($event, $actor, EventResponsibilityPermissionEnum::MANAGE_FUNDS);
    }

    public function issue(Event $event, Actor $actor, User $payer): EventParticipationInvoice
    {
        return DB::transaction(function () use ($event, $actor, $payer): EventParticipationInvoice {
            // Lock the payer's canonical identity before the event, matching RSVP.
            $payer = $payer->canonical();
            User::withTrashed()->whereIn('id', $payer->identityIds())->orderBy('id')->lockForUpdate()->get(['id']);
            $payer = User::query()->findOrFail($payer->id);
            abort_unless($payer->canonical_user_id === null && $payer->isConfirmed()
                && ! $payer->isBlocked() && ! $payer->isAnonymized(), 409);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($this->canManage($event, $actor), 403);
            abort_unless(in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true)
                && $event->starts_at !== null && $event->venue_id !== null, 409);
            $participant = $this->participants->effectiveParticipant($event, $payer);
            abort_unless($participant?->status === EventParticipantStatusEnum::CONFIRMED
                && $participant->confirmation_version === $event->participation_confirmation_version
                && $participant->hasPlayerRole(), 409);
            // The locked event serializes invoice issuance and void/reissue.
            $existing = EventParticipationInvoice::query()->where('event_id', $event->id)
                ->whereIn('payer_user_id', $payer->identityIds())->whereIn('status', [Status::ISSUED->value, Status::PAID->value])
                ->first();
            if ($existing !== null) {
                return $existing;
            }
            $terms = $this->termsFor($event, $payer);
            return $this->createInvoice($event, $actor, $payer, $terms, EventParticipationInvoiceComposer::defaults());
        }, 3);
    }

    public function termsFor(Event $event, User $payer): array
    {
        $participant = $this->participants->effectiveParticipant($event, $payer);
        abort_unless($event->is_paid && $participant?->status === EventParticipantStatusEnum::CONFIRMED
            && $participant->confirmation_version === $event->participation_confirmation_version
            && $participant->hasPlayerRole(), 409);
        $terms = $this->invitations->participationTerms($event);
        abort_unless($terms !== null, 409);
        // An invitation-derived RSVP records the explicitly accepted price.
        // Never replace an agreed amount with a subsequently edited estimate.
        $record = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->whereIn('accepted_user_id', $payer->identityIds())->where('status', 'completed')->latest('accepted_at')->first();
        $accepted = $record?->events()->whereIn('event', ['accepted', 'participation_reconfirmed'])->latest('id')->first()?->details['participation_terms'] ?? null;
        if (is_array($accepted) && ($accepted['confirmation_version'] ?? null) === $participant->confirmation_version) {
            $terms = $accepted;
        }
        abort_unless(($terms['currency'] ?? null) === 'RUB' && is_int($terms['amount_minor'] ?? null)
            && $terms['amount_minor'] > 0 && $terms['amount_minor'] <= 9999999999, 409);

        return $terms;
    }

    private function createInvoice(Event $event, Actor $actor, User $payer, array $terms, array $template, ?int $replaces = null, ?array $document = null): EventParticipationInvoice
    {
        $snapshot = $document ?? app(EventParticipationInvoiceComposer::class)->render($event, $payer, $terms, $template);
        $invoice = EventParticipationInvoice::query()->create([
            'public_id' => (string) Str::uuid(), 'event_id' => $event->id, 'payer_user_id' => $payer->id,
            'issued_by_actor_id' => $actor->id, 'status' => Status::ISSUED,
            'currency' => $terms['currency'], 'amount_minor' => $terms['amount_minor'],
            'event_title' => $event->title, 'terms_snapshot' => [...$terms, 'document' => $snapshot,
                'replaces_invoice_id' => $replaces], 'issued_at' => now(),
        ]);
        $this->notify($invoice, $payer->id, 'Выставлен счёт за участие',
            'Организатор выставил счёт за участие в мероприятии. Расчёт производится вне портала.');

        return $invoice;
    }

    public function canIssue(Event $event): bool
    {
        return $event->is_paid && (int) $event->participant_cost_minor > 0
            && $event->starts_at !== null && $event->venue_id !== null
            && in_array($event->status, [EventStatusEnum::PUBLISHED, EventStatusEnum::COMPLETED], true);
    }

    /** Only current confirmed canonical players can receive new accounts receivable. */
    public function recipients(Event $event): \Illuminate\Support\Collection
    {
        if (! $this->canIssue($event)) {
            return collect();
        }
        return $event->participants()->occupiesPlayerSpot()
            ->where('confirmation_version', $event->participation_confirmation_version)
            ->with('user')->get()->map(fn ($participant) => $participant->user?->canonical())
            ->filter(fn (?User $user) => $user !== null && $user->isConfirmed() && ! $user->isBlocked()
                && ! $user->trashed() && ! $user->isAnonymized())
            ->unique('id')->sortBy('id')->values();
    }

    public function overview(Event $event): array
    {
        $rows = EventParticipationInvoice::query()->where('event_id', $event->id)->with('payer')->latest('id')->get();
        $active = $rows->whereIn('status', [Status::ISSUED, Status::PAID]);
        return [
            'invoices' => $rows,
            'count' => $active->count(),
            'paid_count' => $rows->where('status', Status::PAID)->count(),
            'outstanding_count' => $rows->where('status', Status::ISSUED)->count(),
            'void_count' => $rows->where('status', Status::VOID)->count(),
            'paid' => $rows->where('status', Status::PAID)->sum('amount_minor'),
            'outstanding' => $rows->where('status', Status::ISSUED)->sum('amount_minor'),
        ];
    }

    public function previewBatch(Event $event, Actor $actor, array $payerIds, array $template, string $mode, bool $cancelPrevious, ?string $saveName): array
    {
        abort_unless($this->canManage($event, $actor), 403);
        abort_unless($this->canIssue($event) && in_array($mode, ['issue', 'reissue'], true), 409);
        $composer = app(EventParticipationInvoiceComposer::class);
        $template = $composer->validateTemplate($template);
        $payerIds = array_values(array_unique(array_map('intval', $payerIds)));
        sort($payerIds);
        abort_unless($payerIds !== [] && count($payerIds) <= 500, 422);
        $recipients = $this->recipients($event)->keyBy('id');
        $rows = [];
        foreach ($payerIds as $id) {
            $payer = $recipients->get($id);
            abort_unless($payer !== null, 409, 'Список участников изменился. Обновите список.');
            $existing = EventParticipationInvoice::query()->where('event_id', $event->id)
                ->whereIn('payer_user_id', $payer->identityIds())->whereIn('status', [Status::ISSUED->value, Status::PAID->value])
                ->orderBy('id')->get();
            // The one-active-invoice invariant also protects against legacy
            // duplicates after identity merging. Never choose one silently.
            $action = match (true) {
                $existing->contains('status', Status::PAID) => 'skip_paid',
                $existing->count() > 1 => 'skip_conflict',
                $existing->isNotEmpty() && ($mode !== 'reissue' || ! $cancelPrevious) => 'skip_existing',
                $existing->isNotEmpty() => 'replace',
                $mode === 'reissue' => 'skip_missing',
                default => 'issue',
            };
            $terms = $this->termsFor($event, $payer);
            $rows[] = [
                'payer_id' => $id,
                'payer_name' => $payer->nickname ?: $payer->username ?: 'Участник',
                'action' => $action,
                'previous' => $existing->map(fn ($invoice) => ['id' => $invoice->id, 'status' => $invoice->status->value])->all(),
                'terms' => $terms,
                'document' => $composer->render($event, $payer, $terms, $template),
            ];
        }
        return [
            'event_id' => $event->id, 'event_version' => (int) $event->participation_confirmation_version,
            'actor_user_id' => $actor->user->canonical()->id,
            'payer_ids' => $payerIds, 'template' => $template, 'mode' => $mode,
            'cancel_previous' => $cancelPrevious, 'save_name' => $saveName, 'rows' => $rows,
        ];
    }

    /** Apply exactly the reviewed batch, atomically, after checking every participant and prior invoice. */
    public function applyBatch(Event $event, Actor $actor, array $preview): array
    {
        abort_unless($this->canManage($event, $actor), 403);
        abort_unless($preview['event_id'] === $event->id
            && $preview['actor_user_id'] === $actor->user->canonical()->id, 403);
        return DB::transaction(function () use ($event, $actor, $preview): array {
            $ids = $actor->user->canonical()->identityIds();
            foreach (User::query()->whereIn('id', $preview['payer_ids'])->get() as $user) {
                $ids = array_merge($ids, $user->canonical()->identityIds());
            }
            User::withTrashed()->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get(['id']);
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $fresh = $this->previewBatch($event, $actor, $preview['payer_ids'], $preview['template'],
                $preview['mode'], $preview['cancel_previous'], $preview['save_name']);
            abort_unless(hash_equals(hash('sha256', serialize($preview)), hash('sha256', serialize($fresh))), 409,
                'Данные изменились после предпросмотра. Сформируйте счёта заново.');
            $result = ['issued' => 0, 'replaced' => 0, 'skipped' => 0];
            foreach ($fresh['rows'] as $row) {
                if (! in_array($row['action'], ['issue', 'replace'], true)) {
                    $result['skipped']++;
                    continue;
                }
                $payer = User::query()->findOrFail($row['payer_id']);
                $previous = null;
                if ($row['action'] === 'replace') {
                    $previous = EventParticipationInvoice::query()->where('event_id', $event->id)
                        ->whereKey($row['previous'][0]['id'])->lockForUpdate()->firstOrFail();
                    abort_unless($previous->status === Status::ISSUED, 409);
                    $previous->update(['status' => Status::VOID, 'settled_by_actor_id' => $actor->id,
                        'settlement_basis' => 'replacement', 'settlement_note' => 'Заменён новым счётом.',
                        'settled_at' => now()]);
                }
                $this->createInvoice($event, $actor, $payer, $row['terms'], $fresh['template'], $previous?->id, $row['document']);
                $result[$previous === null ? 'issued' : 'replaced']++;
            }
            if ($fresh['save_name'] !== null) {
                EventParticipationInvoiceTemplate::query()->updateOrCreate([
                    'owner_user_id' => $fresh['actor_user_id'], 'name' => $fresh['save_name'],
                ], $fresh['template']);
            }
            return $result;
        }, 3);
    }

    public function settle(Event $event, Actor $actor, string $publicId, Status $decision, ?string $note = null): EventParticipationInvoice
    {
        abort_unless(in_array($decision, [Status::PAID, Status::VOID], true), 422);
        $note = trim((string) $note);
        abort_if(mb_strlen($note) > 500 || ($decision === Status::VOID && $note === ''), 422);

        return DB::transaction(function () use ($event, $actor, $publicId, $decision, $note): EventParticipationInvoice {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($this->canManage($event, $actor), 403);
            $invoice = EventParticipationInvoice::query()->where('event_id', $event->id)
                ->where('public_id', $publicId)->lockForUpdate()->firstOrFail();
            if ($invoice->status === $decision) {
                return $invoice;
            }
            // Paid invoices are historical facts, never silently voided or rewritten.
            abort_unless($invoice->status === Status::ISSUED, 409);
            $invoice->update([
                'status' => $decision, 'settled_by_actor_id' => $actor->id,
                'settlement_basis' => $decision === Status::PAID ? 'external_manual' : 'void',
                'settlement_note' => $note !== '' ? $note : null, 'settled_at' => now(),
            ]);
            $payer = $invoice->payer?->canonical();
            if ($payer !== null && ! $payer->trashed() && ! $payer->isBlocked() && ! $payer->isAnonymized()) {
                $this->notify($invoice, $payer->id, $decision === Status::PAID ? 'Оплата участия подтверждена' : 'Счёт аннулирован',
                    $decision === Status::PAID ? 'Организатор подтвердил получение оплаты вне портала.' : 'Организатор аннулировал счёт за участие.');
            }

            return $invoice;
        }, 3);
    }

    private function notify(EventParticipationInvoice $invoice, int $userId, string $title, string $body): void
    {
        $event = Event::query()->findOrFail($invoice->event_id);
        $this->notifications->handle(new CreateUserNotificationDTO(
            userId: $userId, type: UserNotificationTypeEnum::SYSTEM, title: $title, body: $body,
            actionUrl: route('events.participation-invoices.index', $event->routeIdentifier(), absolute: false),
            actionText: 'Открыть счёт',
            payload: ['source' => 'event.participation.invoice', 'invoice_id' => $invoice->id, 'delivery_channels' => ['in_app']],
        ), true);
    }
}
