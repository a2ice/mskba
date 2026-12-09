<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\ContextualActionIntents;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Support\Str;

/** Narrow grant for the prologue only; never grants participation or management. */
final class InvitationDiscussionAccess
{
    public function __construct(private readonly EventParticipationInvitationService $invitations) {}

    public function allows(Event $event, ?User $viewer, ?string $context, ?string $token = null): bool
    {
        if (! config('features.invitations.event_participation') || $context === null) {
            return false;
        }
        if ($context === 'external') {
            if ($token === null || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
                return false;
            }
            $record = AccountInvitation::query()->eventParticipation()->where('token_hash', hash('sha256', $token))->first();
            return $record !== null && (int) $record->scope_id === (int) $event->id
                && $this->invitations->externalDiscussionContext($record, $viewer)?->id === $event->id;
        }
        if ($viewer === null || ! Str::isUuid($context)) {
            return false;
        }
        $record = AccountInvitation::query()->eventParticipation()->where('public_id', $context)->first();
        return $record !== null && (int) $record->scope_id === (int) $event->id
            && $viewer->canonical()->isSameIdentity((int) $record->recipient_user_id)
            && $record->canManageLink() && ! $record->isExpired()
            && $this->invitations->preview($record, $viewer)?->id === $event->id;
    }

    public function canWrite(Event $event, ?User $viewer, ?string $context, ?string $token = null): bool
    {
        return $viewer !== null && $viewer->canonical()->isConfirmed() && ! $event->isClosed() && ! $event->hasEnded() && ($event->discussion_enabled ?? true)
            && app(ContextualActionIntents::class)->ready($viewer)
            && $this->allows($event, $viewer, $context, $token);
    }
}
