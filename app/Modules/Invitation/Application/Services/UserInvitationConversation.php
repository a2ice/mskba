<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Notification\Domain\Models\RequestThread;
use App\Modules\Notification\Domain\Models\UserNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A single private RequestThread per identified, addressed invitation. */
final class UserInvitationConversation
{
    private const TYPE = 'user_invitation';

    public function __construct(
        private readonly DirectMessageBlockService $blocks,
        private readonly UserPrivacyAccessService $privacy,
        private readonly PersonalDataDistributionConsentService $consents,
        private readonly CreateUserNotificationHandler $notifications,
    ) {}

    private function enabled(AccountInvitation $record): bool
    {
        if (! config('features.invitations.context_dialogs') || $record->recipient_user_id === null) {
            return false;
        }

        return match (true) {
            $record->isPersonalFriend() => (bool) config('features.invitations.personal_friends'),
            $record->isEventParticipation() => (bool) config('features.invitations.event_participation'),
            $record->isEventAttendance() => (bool) config('features.invitations.event_attendance'),
            $record->isSectionTrainee() => config('features.sports_sections.enabled') && config('features.invitations.section_trainee'),
            default => false,
        };
    }

    /** @return array{User,User}|null */
    private function pair(AccountInvitation $record): ?array
    {
        if (! $this->enabled($record)) {
            return null;
        }
        $issuer = User::query()->find($record->created_by_user_id)?->canonical();
        $recipient = User::query()->find($record->recipient_user_id)?->canonical();
        if ($issuer === null || $recipient === null || $issuer->id === $recipient->id
            || ! $this->ready($issuer) || ! $this->ready($recipient)
            || $this->blocks->blockedBetween($issuer, $recipient)) {
            return null;
        }

        return [$issuer, $recipient];
    }

    private function ready(User $user): bool
    {
        return $user->canonical_user_id === null && $user->isConfirmed() && ! $user->trashed()
            && ! $user->isBlocked() && ! $user->isAnonymized() && ! $this->consents->requiresSetup($user);
    }

    public function canRead(AccountInvitation $record, User $viewer): bool
    {
        $pair = $this->pair($record);
        $viewer = User::query()->find($viewer->id)?->canonical();

        return $pair !== null && $viewer !== null
            && in_array($viewer->id, [$pair[0]->id, $pair[1]->id], true);
    }

    private function thread(AccountInvitation $record): ?RequestThread
    {
        return RequestThread::query()->where('type', self::TYPE)->where('subject_id', $record->id)->first();
    }

    public function canSend(AccountInvitation $record, User $viewer): bool
    {
        $pair = $this->pair($record);
        $viewer = User::query()->find($viewer->id)?->canonical();
        if ($pair === null || $viewer === null || ! in_array($viewer->id, [$pair[0]->id, $pair[1]->id], true)) {
            return false;
        }
        $peer = $pair[0]->id === $viewer->id ? $pair[1] : $pair[0];

        return $this->mayWrite($record, $viewer, $peer, $this->thread($record));
    }

    private function mayWrite(AccountInvitation $record, User $viewer, User $peer, ?RequestThread $thread): bool
    {
        if (! $record->canManageLink() || $record->isExpired()) {
            return false;
        }

        // A pending invitation is NOT consent to unrestricted messaging.
        // Reply consent is isolated to actual messages in this exact thread.
        return $this->privacy->allows($peer, $viewer, UserPrivacySettingTypeEnum::MESSAGES)
            || ($thread !== null && $thread->messages()->whereIn('sender_user_id', $this->ids($peer))->exists());
    }

    public function messages(AccountInvitation $record, User $viewer): Collection
    {
        if (! $this->canRead($record, $viewer)) {
            return collect();
        }

        return $this->thread($record)?->messages()->latest('id')->limit(50)->get()->reverse()->values() ?? collect();
    }

    public function markRead(AccountInvitation $record, User $viewer): void
    {
        if (! $this->canRead($record, $viewer)) {
            return;
        }
        app(\App\Modules\Notification\Application\UseCases\MarkConversationNotificationsReadHandler::class)
            ->handle($viewer, userInvitationId: (int) $record->id);
    }

    public function send(AccountInvitation $record, User $viewer, string $body): void
    {
        $body = trim($body);
        abort_if($body === '' || mb_strlen($body) > 2000, 422);
        abort_unless($this->enabled($record), 404);
        DB::transaction(function () use ($record, $viewer, $body): void {
            $pair = $this->pair($record);
            abort_unless($pair !== null, 403);
            $sets = [$this->ids($pair[0]), $this->ids($pair[1])];
            User::withTrashed()->whereIn('id', array_unique(array_merge(...$sets)))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $fresh = AccountInvitation::query()->lockForUpdate()->findOrFail($record->id);
            $lockedPair = $this->pair($fresh);
            $viewer = User::query()->find($viewer->id)?->canonical();
            abort_unless($lockedPair !== null && $viewer !== null
                && $pair[0]->id === $lockedPair[0]->id && $pair[1]->id === $lockedPair[1]->id
                && $sets === [$this->ids($lockedPair[0]), $this->ids($lockedPair[1])]
                && in_array($viewer->id, [$lockedPair[0]->id, $lockedPair[1]->id], true), 403);
            $peer = $lockedPair[0]->id === $viewer->id ? $lockedPair[1] : $lockedPair[0];
            $thread = RequestThread::query()->where('type', self::TYPE)->where('subject_id', $fresh->id)
                ->lockForUpdate()->first();
            abort_unless($this->mayWrite($fresh, $viewer, $peer, $thread), 403);
            $thread ??= RequestThread::query()->create(['type' => self::TYPE, 'subject_id' => $fresh->id]);
            $message = $thread->messages()->create(['sender_user_id' => $viewer->id, 'body' => $body]);
            $thread->touch();
            $this->notifications->handle(new CreateUserNotificationDTO(
                userId: (int) $peer->id,
                type: UserNotificationTypeEnum::SYSTEM,
                title: 'Сообщение по приглашению',
                body: 'В обсуждении приглашения появилось новое сообщение.',
                actionUrl: route('account.invitations.show', $fresh->public_id, absolute: false),
                actionText: 'Открыть обсуждение',
                payload: ['source' => 'user.invitation.message', 'invitation_id' => $fresh->id,
                    'invitation_message_id' => $message->id, 'delivery_channels' => ['in_app']],
            ), true);
        }, 3);
    }

    /** Existing messages inbox card contract; no private message preview. */
    public function cards(User $viewer): Collection
    {
        if (! config('features.invitations.context_dialogs')) {
            return collect();
        }
        $viewer = $viewer->canonical();
        if (! $this->ready($viewer)) {
            return collect();
        }
        $ids = $this->ids($viewer);
        $records = AccountInvitation::query()->where('category', 'user')->whereNotNull('recipient_user_id')
            ->where(fn (Builder $q) => $q->whereIn('created_by_user_id', $ids)->orWhereIn('recipient_user_id', $ids))
            ->whereIn('id', RequestThread::query()->where('type', self::TYPE)->select('subject_id'))
            ->latest('id')->limit(100)->get()->filter(fn ($row) => $this->canRead($row, $viewer));
        $threads = RequestThread::query()->where('type', self::TYPE)->whereIn('subject_id', $records->modelKeys())
            ->get()->keyBy('subject_id');
        $unread = UserNotification::query()->whereIn('user_id', $ids)
            ->where('status', UserNotificationStatusEnum::NEW)
            ->where('payload->source', 'user.invitation.message')
            ->whereIn('payload->invitation_id', $records->modelKeys())
            ->get(['id', 'payload'])->groupBy(fn ($notice) => (int) $notice->payload['invitation_id']);

        return $records->map(fn (AccountInvitation $record): array => [
            'id' => 'user-invitation-'.$record->id,
            'name' => 'Обсуждение приглашения №'.$record->id,
            'preview' => 'Персональное обсуждение приглашения',
            'unread_count' => $unread->get($record->id, collect())->count(),
            'date' => $threads->get($record->id)?->updated_at ?? $record->updated_at,
            'status' => $record->invitationStatusLabel(),
            'url' => route('account.invitations.show', $record->public_id),
        ])->values();
    }

    private function ids(User $root): array
    {
        return User::withTrashed()->where(fn (Builder $q) => $q
            ->whereKey($root->id)->orWhere('canonical_user_id', $root->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
