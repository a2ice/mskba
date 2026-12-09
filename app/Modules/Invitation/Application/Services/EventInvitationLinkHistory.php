<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use App\Modules\Invitation\Domain\Models\EventInvitationLinkVisit;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use Carbon\CarbonInterface;

final class EventInvitationLinkHistory
{
    public function __construct(
        private readonly EventManagementAccess $access,
        private readonly CurrentActorResolver $actors,
        private readonly EventIdentityParticipationService $participants,
        private readonly UserPrivacyAccessService $privacy,
        private readonly DirectMessageBlockService $blocks,
    ) {}

    public function canManage(Event $event, ?User $viewer): bool
    {
        $viewer = $viewer?->canonical();
        if (! $this->available($viewer)) {
            return false;
        }
        $actor = $this->actors->resolve($viewer, null);

        return $actor !== null && $this->access->allows($event, $actor, EventResponsibilityPermissionEnum::MANAGE_PARTICIPANTS);
    }

    public function canOpenWorkspace(Event $event, ?User $viewer): bool
    {
        $viewer = $viewer?->canonical();
        if (! config('features.invitations.event_participation') || ! $this->available($viewer)) {
            return false;
        }

        return $this->canManage($event, $viewer)
            || app(EventParticipationInvitationService::class)->canOpenInvitationWorkspace($event, $viewer)
            || EventInvitationLink::query()->where('event_id', $event->id)->whereIn('created_by_user_id', $viewer->identityIds())->exists()
            || AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)->whereIn('created_by_user_id', $viewer->identityIds())->exists();
    }

    /** Read authority is intentionally independent of closure and issuing capacity. */
    public function canRead(Event $event, EventInvitationLink $source, ?User $viewer): bool
    {
        $viewer = $viewer?->canonical();

        return config('features.invitations.event_participation') && $this->available($viewer)
            && (int) $source->event_id === (int) $event->id
            && ($viewer->isSameIdentity((int) $source->created_by_user_id) || $this->canManage($event, $viewer));
    }

    public function snapshot(Event $event, EventInvitationLink $source, User $viewer, string $filter, int $page): array
    {
        abort_unless($this->canRead($event, $source, $viewer), 403);
        $confirmed = $this->participants->confirmedIdentityIds($event);
        $visits = $source->visits()->whereNull('merged_into_id');
        $invitations = $source->invitations();
        $joined = $source->invitations()->where('status', 'completed')->whereIn('accepted_user_id', $confirmed);
        $counts = ['visits' => (clone $visits)->count(), 'invitations' => (clone $invitations)->count(), 'joined' => (clone $joined)->count()];

        if ($filter === 'visits') {
            $records = $visits->with('invitation')->orderBy('first_seen_at')->orderBy('id')->paginate(25, ['*'], 'page', $page);
            $rows = $records->getCollection()->map(fn (EventInvitationLinkVisit $visit): array =>
                $this->row($visit, $visit->invitation, $viewer, $confirmed));
        } else {
            $records = ($filter === 'joined' ? $joined : $invitations)->orderBy('id')->paginate(25, ['*'], 'page', $page);
            $history = $source->visits()->whereIn('account_invitation_id', $records->getCollection()->modelKeys())
                ->orderBy('first_seen_at')->orderBy('id')->get()->groupBy('account_invitation_id');
            $rows = $records->getCollection()->map(fn (AccountInvitation $record): array =>
                $this->row($history->get($record->id)?->first(), $record, $viewer, $confirmed));
        }

        return [
            'counts' => $counts, 'filter' => $filter, 'rows' => $rows->values(),
            'page' => $records->currentPage(), 'last_page' => $records->lastPage(), 'total' => $records->total(),
        ];
    }

    private function row(?EventInvitationLinkVisit $visit, ?AccountInvitation $record, User $viewer, array $confirmed): array
    {
        // A passive visit is not consent to identify the visitor to the sender.
        $userId = $record?->recipient_user_id ?? $record?->source_viewer_user_id
            ?? ($record !== null ? $visit?->viewer_user_id : null);
        $subject = $userId === null ? null : User::query()->find($userId)?->canonical();
        $username = $this->available($subject) && ! $this->blocks->blockedBetween($subject, $viewer)
            && $this->privacy->allows($subject, $viewer, UserPrivacySettingTypeEnum::PROFILE)
            ? $subject->username : null;
        $status = match (true) {
            $record?->status === 'completed' && in_array((int) $record->accepted_user_id, $confirmed, true) => 'joined',
            $record?->status === 'completed' => 'accepted',
            $record?->status === 'declined' => 'declined',
            $record?->status === 'revoked' => 'revoked',
            $record?->effectiveStatus() === 'expired' => 'expired',
            $record?->interested_at !== null => 'interested',
            $visit?->destination === 'event' => 'existing_participant',
            in_array($visit?->destination, ['existing','reconfirm','receipt'], true) => 'existing_invitation',
            $visit?->identified_at !== null => 'identified',
            $visit?->registered_at !== null => 'registered',
            $visit?->started_at !== null => 'onboarding',
            $record !== null => 'pending',
            default => 'viewed',
        };

        // public_id is an opaque non-bearer reference; never expose tokens or session hashes.
        return [
            'key' => $record?->public_id ?? $visit?->public_id,
            'visited_at' => $this->date($visit?->first_seen_at ?? $record?->viewed_at),
            'issued_at' => $this->date($record?->created_at),
            'username' => $username,
            'status' => $status,
            'responded_at' => $this->date($record?->accepted_at ?? $record?->declined_at ?? $record?->revoked_at),
            'started_at' => $this->date($visit?->started_at),
            'registered_at' => $this->date($visit?->registered_at),
            'identified_at' => $this->date($visit?->identified_at),
        ];
    }

    private function available(?User $user): bool
    {
        return $user !== null && $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized();
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->toIso8601String();
    }
}
