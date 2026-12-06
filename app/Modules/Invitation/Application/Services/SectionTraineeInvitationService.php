<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\SportsSection\Application\Services\SportsSectionAccess;
use App\Modules\SportsSection\Application\Services\SportsSectionRules;
use App\Modules\SportsSection\Application\UseCases\ManageSectionTraineeHandler;
use App\Modules\SportsSection\Domain\Enums\SportsSectionPermissionEnum;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Enums\TraineeMembershipStatusEnum;
use App\Modules\SportsSection\Domain\Exceptions\SportsSectionException;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Addressed invitation; the existing trainee handler remains the membership writer. */
final class SectionTraineeInvitationService
{
    public function __construct(
        private readonly InvitationLifecycle $lifecycle,
        private readonly SportsSectionAccess $access,
        private readonly SportsSectionRules $rules,
        private readonly ManageSectionTraineeHandler $trainees,
        private readonly UserPrivacyAccessService $privacy,
        private readonly UserTrustConnectionLifecycle $trust,
        private readonly PersonalDataDistributionConsentService $consents,
        private readonly CreateUserNotificationHandler $notifications,
    ) {}

    public function enabled(): bool
    {
        return config('features.sports_sections.enabled')
            && config('features.invitations.section_trainee');
    }

    public function canIssue(SportsSection $section, ?User $issuer): bool
    {
        $issuer = $issuer?->canonical();

        return $this->enabled() && $section->status === SportsSectionStatusEnum::ACTIVE
            && $issuer !== null && $this->available($issuer)
            && $this->access->allows($issuer, $section, SportsSectionPermissionEnum::MANAGE_TRAINEES);
    }

    public function issue(SportsSection $section, User $issuer, User $recipient, int $days = 7): AccountInvitation
    {
        abort_unless($this->enabled(), 404);
        if ($days < 1 || $days > 30) {
            throw ValidationException::withMessages(['days' => 'Срок приглашения от 1 до 30 дней.']);
        }

        return DB::transaction(function () use ($section, $issuer, $recipient, $days): AccountInvitation {
            $section = SportsSection::query()->lockForUpdate()->findOrFail($section->id);
            [$issuer, $recipient] = $this->lockUsers($issuer, $recipient);
            abort_unless($this->canIssue($section, $issuer), 403);
            $this->assertCandidate($section, $issuer, $recipient, true);
            abort_if(AccountInvitation::query()->sectionTrainee()->where('scope_id', $section->id)
                ->whereIn('recipient_user_id', $recipient->identityIds())->where('status', 'pending')
                ->where('expires_at', '>', now())->exists(), 409);

            $record = AccountInvitation::query()->create([
                'public_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', random_bytes(32)),
                'category' => 'user', 'purpose' => 'group_membership', 'scope_type' => 'section',
                'scope_id' => $section->id, 'recipient_mode' => 'canonical_user', 'recipient_user_id' => $recipient->id,
                'contact_type' => null, 'contact_value' => null, 'role' => null,
                'title' => 'Приглашение в секцию', 'status' => 'pending', 'progress' => 'created',
                'created_by_user_id' => $issuer->id, 'expires_at' => now()->addDays($days),
            ]);
            $this->lifecycle->event($record, 'created', ['issuer_id' => $issuer->id]);
            $notification = $this->notifications->handle(new CreateUserNotificationDTO(
                userId: (int) $recipient->id,
                type: UserNotificationTypeEnum::SYSTEM,
                title: 'Приглашение в секцию',
                body: 'Вам поступило приглашение в постоянный состав секции. Откройте его, чтобы принять решение.',
                actionUrl: route('account.invitations.show', $record->public_id, absolute: false),
                actionText: 'Открыть приглашение',
                payload: ['source' => 'section.trainee.invitation.created', 'invitation_id' => $record->id,
                    'delivery_channels' => ['in_app']],
            ), true);
            $record->forceFill(['sent_at' => now(), 'progress' => 'sent'])->save();
            $this->lifecycle->event($record, 'sent', ['channel' => 'in_app', 'notification_id' => $notification->id]);

            return $record;
        }, 3);
    }

    public function respond(AccountInvitation $invitation, User $recipient, string $decision): AccountInvitation
    {
        abort_unless($this->enabled() && $invitation->isSectionTrainee(), 404);
        abort_unless(in_array($decision, ['accept', 'decline', 'interested'], true), 422);
        abort_unless($recipient->canonical()->isSameIdentity((int) $invitation->recipient_user_id), 403);

        return DB::transaction(function () use ($invitation, $recipient, $decision): AccountInvitation {
            // Terminal receipts and decline do not depend on continued issuer
            // authority; they cannot create or reactivate any membership.
            $section = SportsSection::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            $record = $this->locked($invitation, $section);
            $issuer = User::query()->find($record->created_by_user_id);
            if ($decision === 'decline' || in_array($record->status, ['completed', 'declined'], true)) {
                [$recipient] = $this->lockUsers($recipient);
            } else {
                abort_unless($issuer !== null, 403);
                [$recipient, $issuer] = $this->lockUsers($recipient, $issuer);
            }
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

            abort_unless($this->canIssue($section, $issuer), 403);
            $this->assertCandidate($section, $issuer, $recipient, false);
            if ($decision === 'interested') {
                abort_unless($this->lifecycle->markInterested($record), 409);

                return $record->refresh();
            }

            abort_if($this->consents->requiresSetup($recipient), 409);
            // Capacity is measured by distinct live canonical identities,
            // not by physical rows or invitation count.
            if ($section->trainee_capacity !== null) {
                $ids = $section->traineeMemberships()->where('status', TraineeMembershipStatusEnum::ACTIVE->value)
                    ->pluck('user_id')->all();
                $count = User::query()->whereIn('id', $ids)->get()
                    ->map(fn (User $user): int => (int) $user->canonical()->id)->unique()->count();
                abort_if($count >= $section->trainee_capacity, 409);
            }
            // No session snapshots, invoice, tariff purchase or trust grant.
            $membership = $this->trainees->activate($section, $recipient, $issuer);
            abort_unless($membership->status === TraineeMembershipStatusEnum::ACTIVE
                && (int) $membership->sports_section_id === (int) $section->id
                && $recipient->isSameIdentity((int) $membership->user_id), 409);
            $record->forceFill(['accepted_user_id' => $recipient->id, 'accepted_at' => now()])->save();
            $this->lifecycle->event($record, 'accepted', ['recipient_user_id' => $recipient->id,
                'section_trainee_membership_id' => $membership->id]);

            return $this->lifecycle->complete($record);
        }, 3);
    }

    public function revoke(AccountInvitation $invitation, User $issuer): void
    {
        abort_unless($this->enabled() && $invitation->isSectionTrainee(), 404);
        DB::transaction(function () use ($invitation, $issuer): void {
            $section = SportsSection::query()->lockForUpdate()->findOrFail($invitation->scope_id);
            [$issuer] = $this->lockUsers($issuer);
            $record = $this->locked($invitation, $section);
            abort_unless($issuer->isSameIdentity((int) $record->created_by_user_id)
                && $this->access->allows($issuer, $section, SportsSectionPermissionEnum::MANAGE_TRAINEES), 403);
            if ($record->status === 'revoked') {
                return;
            }
            abort_unless($record->canRevokeLink(), 409);
            $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
            $this->lifecycle->event($record, 'revoked', ['issuer_id' => $issuer->id]);
        }, 3);
    }

    private function locked(AccountInvitation $invitation, SportsSection $section): AccountInvitation
    {
        $record = AccountInvitation::query()->sectionTrainee()->where('scope_id', $section->id)
            ->lockForUpdate()->findOrFail($invitation->id);
        abort_unless(hash_equals($record->token_hash, $invitation->token_hash), 410);

        return $record;
    }

    private function assertCandidate(SportsSection $section, User $issuer, User $recipient, bool $search): void
    {
        abort_if($issuer->isSameIdentity($recipient), 403);
        try {
            $this->rules->assertPlayer($recipient);
        } catch (SportsSectionException $exception) {
            throw ValidationException::withMessages(['user_id' => $exception->getMessage()]);
        }
        $pair = $this->trust->inspect($issuer, $recipient);
        abort_unless($pair !== null && ! $pair->hasBlock
            && $this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::GROUP_INVITATIONS)
            && (! $search || $this->privacy->allows($recipient, $issuer, UserPrivacySettingTypeEnum::DISCOVERABILITY)), 403);
        abort_if($this->access->allows($recipient, $section, SportsSectionPermissionEnum::MANAGE), 409);
        abort_if($section->traineeMemberships()->whereIn('user_id', $recipient->identityIds())
            ->where('status', TraineeMembershipStatusEnum::ACTIVE->value)->exists(), 409);
        // A pending independently submitted application is a separate
        // workflow, not an invitation-derived acceptance.
        abort_if($section->joinRequests()->whereIn('user_id', $recipient->identityIds())
            ->where('status', 'pending')->exists(), 409);
    }

    private function available(User $user): bool
    {
        return $user->isConfirmed() && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized();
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
                && $this->identityRows($fresh) === $ids && $this->available($fresh), 403);

            return $fresh;
        }, $roots, $sets);
    }

    private function identityRows(User $user): array
    {
        return User::withTrashed()->where(fn ($query) => $query->whereKey($user->id)->orWhere('canonical_user_id', $user->id))
            ->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
