<?php

namespace App\Modules\Event\Application\Services;

use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventParticipationInvoiceStatusEnum as Status;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\EventParticipationInvoice;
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

        return $user !== null && $user->isConfirmed() && ! $user->isAnonymized()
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

            $invoice = EventParticipationInvoice::query()->create([
                'public_id' => (string) Str::uuid(), 'event_id' => $event->id, 'payer_user_id' => $payer->id,
                'issued_by_actor_id' => $actor->id, 'status' => Status::ISSUED,
                'currency' => $terms['currency'], 'amount_minor' => $terms['amount_minor'],
                'event_title' => $event->title, 'terms_snapshot' => $terms, 'issued_at' => now(),
            ]);
            $this->notify($invoice, $payer->id, 'Выставлен счёт за участие',
                'Организатор выставил счёт за участие в мероприятии. Расчёт производится вне портала.');

            return $invoice;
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
