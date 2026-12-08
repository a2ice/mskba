<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Privacy;
use App\Modules\Identity\Domain\Enums\UserTrustGrantResult;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Context-free addressed friend invitation; no contracts or admin privileges. */
final class PersonalFriendInvitationService
{
    public function __construct(
        private readonly InvitationLifecycle $lifecycle,
        private readonly UserTrustConnectionLifecycle $trust,
        private readonly UserPrivacyAccessService $privacy,
        private readonly PersonalDataDistributionConsentService $consents,
        private readonly CreateUserNotificationHandler $notifications,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('features.invitations.personal_friends');
    }

    /** Read preview only; issue and response revalidate inside transaction. */
    public function canInvite(User $issuer, User $recipient): bool
    {
        if (! $this->enabled() || ! $this->ready($issuer) || ! $this->ready($recipient)
            || $issuer->isSameIdentity($recipient)) {
            return false;
        }
        $forward = $this->trust->inspect($issuer, $recipient);
        $reverse = $this->trust->inspect($recipient, $issuer);

        return $forward !== null && $reverse !== null && ! $forward->hasBlock && ! $reverse->hasBlock
            && ! $forward->hasRemoval && ! $reverse->hasRemoval
            && ! ($forward->hasRecordedConnection && $reverse->hasRecordedConnection)
            && $this->privacy->allows($recipient, $issuer, Privacy::GROUP_INVITATIONS)
            && $this->privacy->allows($recipient, $issuer, Privacy::DISCOVERABILITY)
            && $this->privacy->allows($issuer, $recipient, Privacy::DISCOVERABILITY);
    }

    public function issue(User $issuer, User $recipient): AccountInvitation
    {
        abort_unless($this->enabled(), 404);

        return DB::transaction(function () use ($issuer, $recipient): AccountInvitation {
            [$issuer, $recipient] = $this->lockUsers($issuer, $recipient);
            abort_unless($this->canInvite($issuer, $recipient), 403);
            // Both directions use the same physical identity locks. A second
            // pending offer in either direction cannot create another notice.
            $first = $issuer->identityIds();
            $second = $recipient->identityIds();
            abort_if(AccountInvitation::query()->personalFriend()->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->where(fn ($q) => $q
                    ->where(fn ($pair) => $pair->whereIn('created_by_user_id', $first)->whereIn('recipient_user_id', $second))
                    ->orWhere(fn ($pair) => $pair->whereIn('created_by_user_id', $second)->whereIn('recipient_user_id', $first)))
                ->exists(), 409);

            $record = AccountInvitation::query()->create([
                'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', random_bytes(32)),
                'category' => 'user', 'purpose' => 'personal_connection', 'scope_type' => 'personal',
                'scope_id' => null, 'recipient_mode' => 'canonical_user', 'recipient_user_id' => $recipient->id,
                'contact_type' => null, 'contact_value' => null, 'role' => null,
                'title' => 'Приглашение в друзья', 'status' => 'pending', 'progress' => 'created',
                'created_by_user_id' => $issuer->id, 'expires_at' => now()->addDays(7),
            ]);
            $this->lifecycle->event($record, 'created', ['issuer_id' => $issuer->id]);
            $notification = $this->notifications->handle(new CreateUserNotificationDTO(
                userId: (int) $recipient->id,
                type: UserNotificationTypeEnum::SYSTEM,
                title: 'Приглашение в друзья',
                body: 'Вам поступило персональное приглашение. Откройте его, чтобы принять решение.',
                actionUrl: route('account.invitations.show', $record->public_id, absolute: false),
                actionText: 'Открыть приглашение',
                payload: ['source' => 'personal.friend.invitation.created', 'invitation_id' => $record->id,
                    'delivery_channels' => ['in_app']],
            ), true);
            $record->forceFill(['sent_at' => now(), 'progress' => 'sent'])->save();
            $this->lifecycle->event($record, 'sent', ['channel' => 'in_app', 'notification_id' => $notification->id]);

            return $record;
        }, 3);
    }

    public function respond(AccountInvitation $invitation, User $recipient, string $decision): AccountInvitation
    {
        abort_unless($this->enabled() && $invitation->isPersonalFriend(), 404);
        abort_unless(in_array($decision, ['accept', 'decline', 'interested'], true), 422);
        abort_unless($recipient->canonical()->isSameIdentity((int) $invitation->recipient_user_id), 403);

        return DB::transaction(function () use ($invitation, $recipient, $decision): AccountInvitation {
            $issuer = User::query()->find($invitation->created_by_user_id);
            if ($decision === 'decline' || $invitation->status === 'completed') {
                [$recipient] = $this->lockUsers($recipient);
            } else {
                abort_unless($issuer !== null, 403);
                [$recipient, $issuer] = $this->lockUsers($recipient, $issuer);
            }
            $record = $this->locked($invitation);
            abort_unless($recipient->isSameIdentity((int) $record->recipient_user_id), 403);
            if ($record->status === 'completed' && $decision === 'accept') {
                abort_unless($recipient->isSameIdentity((int) $record->accepted_user_id), 403);

                return $record;
            }
            if ($record->status === 'declined' && $decision === 'decline') {
                return $record;
            }
            abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
            if ($decision === 'decline') {
                $record->forceFill(['status' => 'declined', 'declined_at' => now(),
                    'declined_by_user_id' => $recipient->id])->save();
                $this->lifecycle->event($record, 'declined', ['recipient_user_id' => $recipient->id]);

                return $record;
            }
            abort_unless($issuer !== null && $this->canInvite($issuer, $recipient), 403);
            if ($decision === 'interested') {
                abort_unless($this->lifecycle->markInterested($record), 409);

                return $record->refresh();
            }
            abort_unless($recipient->isSameIdentity((int) $record->recipient_user_id)
                && $issuer->isSameIdentity((int) $record->created_by_user_id), 403);

            $result = $this->trust->recordValidatedPersonalAcceptance($issuer, $recipient, (int) $record->id);
            abort_unless(in_array($result, [UserTrustGrantResult::Recorded, UserTrustGrantResult::AlreadyRecorded], true), 409);
            $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
            $this->lifecycle->event($record, 'accepted', ['recipient_user_id' => $recipient->id,
                'trust_recording_result' => $result->value]);

            return $this->lifecycle->complete($record);
        }, 3);
    }

    public function revoke(AccountInvitation $invitation, User $issuer): void
    {
        abort_unless($this->enabled() && $invitation->isPersonalFriend(), 404);
        DB::transaction(function () use ($invitation, $issuer): void {
            [$issuer] = $this->lockUsers($issuer);
            $record = $this->locked($invitation);
            abort_unless($issuer->isSameIdentity((int) $record->created_by_user_id), 403);
            if ($record->status === 'revoked') {
                return;
            }
            abort_unless($record->canRevokeLink(), 409);
            $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($record, 'revoked', ['issuer_id' => $issuer->id]);
        }, 3);
    }

    public function peerLabel(AccountInvitation $record, User $viewer): ?string
    {
        $id = $viewer->isSameIdentity((int) $record->created_by_user_id)
            ? $record->recipient_user_id : $record->created_by_user_id;
        $peer = User::query()->find($id)?->canonical();
        if ($peer === null || ! $this->ready($peer) || $viewer->isSameIdentity($peer)
            || ! $this->privacy->allows($peer, $viewer, Privacy::DISCOVERABILITY)) {
            return null;
        }
        $pair = $this->trust->inspect($viewer, $peer);

        return $pair !== null && ! $pair->hasBlock ? ($peer->nickname ?: $peer->username) : null;
    }

    private function locked(AccountInvitation $invitation): AccountInvitation
    {
        $record = AccountInvitation::query()->personalFriend()->lockForUpdate()->findOrFail($invitation->id);
        abort_unless(hash_equals($record->token_hash, $invitation->token_hash), 410);

        return $record;
    }

    private function ready(User $user): bool
    {
        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && ! $this->consents->requiresSetup($user);
    }

    private function lockUsers(User ...$users): array
    {
        $roots = array_map(fn (User $user) => $user->canonical(), $users);
        $sets = array_map(fn (User $user) => $this->identityRows($user), $roots);
        $ids = array_values(array_unique(array_merge(...$sets)));
        User::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);

        return array_map(function (User $root, array $ids): User {
            $fresh = User::query()->find($root->id);
            abort_unless($fresh !== null && $fresh->canonical_user_id === null
                && $this->identityRows($fresh) === $ids && $this->ready($fresh), 403);

            return $fresh;
        }, $roots, $sets);
    }

    private function identityRows(User $user): array
    {
        return User::withTrashed()->where(fn ($query) => $query->whereKey($user->id)->orWhere('canonical_user_id', $user->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
