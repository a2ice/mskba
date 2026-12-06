<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\User;

final class UserOperationalPermissionChecker
{
    public function allows(User $user, UserOperationalPermissionEnum $permission): bool
    {
        $user = $user->canonical();

        if (in_array($permission, [UserOperationalPermissionEnum::EDIT_VENUES, UserOperationalPermissionEnum::EDIT_VENUE_BANNERS], true)
            && (! $user->isConfirmed() || $user->isBlocked() || $user->trashed() || $user->isAnonymized())) {
            return false;
        }

        $profiles = app(StaffPermissionProfiles::class);
        if ($user->system_role === UserSystemRoleEnum::SYSTEM) {
            if ($user->isBlocked() || $user->trashed()) {
                return false;
            }

            return $profiles->allowedForRole($user->system_role, $permission)
                && (bool) $user->operationalPermissions()
                    ->where('permission', $permission->value)
                    ->value('is_allowed');
        }

        if (! $profiles->allowedForRole($user->system_role, $permission)) {
            return false;
        }

        // Sensitive review cannot be delegated to a lower system role.
        if ($permission === UserOperationalPermissionEnum::REVIEW_PROFILE_CHANGES
            && (! $user->isConfirmed() || ! $user->system_role->atLeast(UserSystemRoleEnum::ADMIN))) {
            return false;
        }

        if (in_array($permission, [
            UserOperationalPermissionEnum::OPERATOR_PRESENCE_VIEW,
            UserOperationalPermissionEnum::OPERATOR_SESSION_HISTORY_VIEW,
            UserOperationalPermissionEnum::OPERATOR_CONVERSATION_HANDLE,
            UserOperationalPermissionEnum::OPERATOR_MARKETING_SEND,
        ], true) && ! $user->isConfirmed()) {
            return false;
        }

        if ($permission === UserOperationalPermissionEnum::HANDLE_SUPPORT_TICKETS && ! $user->isConfirmed()) {
            return false;
        }

        if ($user->isBlocked() || $user->trashed()) {
            return false;
        }

        // The superadmin role has a non-revocable full permission set, not
        // merely the Filament access subset. Account state checks above still apply.
        if ($user->system_role === UserSystemRoleEnum::SUPERADMIN && $user->isConfirmed()) {
            return true;
        }

        // Financial delegation is a dangerous privilege: for non-superadmins
        // it is opt-in ONLY via an explicit individual permission row, never
        // inherited from a role or mutable staff template.
        if ($permission === UserOperationalPermissionEnum::WALLET_USER_BALANCE_CREDIT) {
            return (bool) $user->operationalPermissions()
                ->where('permission', $permission->value)
                ->value('is_allowed');
        }

        if ($permission->isBackoffice()) {
            if (! $user->isConfirmed()) {
                return false;
            }
            // Recovery invariant: a superadmin cannot revoke their own
            // ability to administer the backoffice.
            if ($user->system_role === UserSystemRoleEnum::SUPERADMIN) {
                return true;
            }
        }

        // An explicit individual decision overrides ordinary role and specialization defaults.
        // Hard security checks above (role ceiling, confirmed status, superadmin recovery) remain authoritative.
        $snapshot = $user->operationalPermissions()
            ->where('permission', $permission->value)
            ->first();

        if ($snapshot !== null) {
            return (bool) $snapshot->is_allowed;
        }
        if ($profiles->inherited($user, $permission)) {
            return true;
        }

        // When a managed role profile exists, it is authoritative. Legacy
        // roles without a profile retain their historical behavior.
        return in_array($user->system_role, [UserSystemRoleEnum::MODERATOR, UserSystemRoleEnum::EDITOR], true)
            && $permission->defaultAllowedFor($user->system_role);
    }
}
