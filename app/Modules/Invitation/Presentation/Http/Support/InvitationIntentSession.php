<?php

namespace App\Modules\Invitation\Presentation\Http\Support;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\AccountInvitationManager;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Http\Request;

final class InvitationIntentSession
{
    private const KEY = 'account_invitation_intent';
    private const CONFIRMATION = 'account_invitation_confirmation';
    private const ATTENDANCE_REGISTRATION = 'attendance_invitation_registration';

    public function current(Request $request, AccountInvitation $invitation): ?string
    {
        $intent = $request->session()->get(self::KEY);
        if (! is_array($intent) || ($intent['revision'] ?? null) !== $this->formKey($invitation)) {
            return null;
        }

        return in_array($intent['action'] ?? null, $invitation->isEventParticipation() ? ['accept', 'decline', 'interested'] : ['accept', 'decline'], true) ? $intent['action'] : null;
    }

    public function remember(Request $request, AccountInvitation $invitation, string $action, ?string $declineReason = null): void
    {
        abort_unless(in_array($action, $invitation->isEventParticipation() ? ['accept', 'decline', 'interested'] : ['accept', 'decline'], true), 422);
        $request->session()->put(self::KEY, [
            'revision' => $this->formKey($invitation),
            'action' => $action,
            'decline_reason' => $action === 'decline' && $invitation->isEventParticipation() ? $declineReason : null,
        ]);
    }

    public function declineReason(Request $request, AccountInvitation $invitation): ?string
    {
        if ($this->current($request, $invitation) !== 'decline' || !$invitation->isEventParticipation()) {
            return null;
        }
        $reason = $request->session()->get(self::KEY.'.decline_reason');

        return is_string($reason) ? $reason : null;
    }

    public function clear(Request $request): void
    {
        $request->session()->forget([self::KEY, self::CONFIRMATION, self::ATTENDANCE_REGISTRATION]);
    }

    /** Explicit registration consent; not a claim on an unassigned link. */
    public function rememberAttendanceRegistration(Request $request, AccountInvitation $record, User $user, bool $trust): void
    {
        $request->session()->put(self::ATTENDANCE_REGISTRATION, [
            'revision' => $this->formKey($record),
            'user_id' => (int) $user->canonical()->id,
            'trust_policy' => $trust,
        ]);
    }

    public function canResumeAttendanceRegistration(Request $request, AccountInvitation $record, User $user): bool
    {
        $marker = $request->session()->get(self::ATTENDANCE_REGISTRATION);

        return is_array($marker) && ($marker['revision'] ?? null) === $this->formKey($record)
            && ($marker['user_id'] ?? null) === (int) $user->canonical()->id
            && ($marker['trust_policy'] ?? null) === (bool) config('features.invitations.event_trust_recording')
            && $this->current($request, $record) === 'accept';
    }

    public function forgetAttendanceRegistration(Request $request): void
    {
        $request->session()->forget(self::ATTENDANCE_REGISTRATION);
    }

    /** Set only on explicit continuation to account/contact confirmation. */
    public function rememberConfirmation(Request $request, AccountInvitation $invitation, User $user): void
    {
        $request->session()->put(self::CONFIRMATION, [
            'revision' => $this->formKey($invitation),
            'user_id' => $user->canonical()->id,
        ]);
    }

    /**
     * Resolve only a fixed internal destination and never advance the
     * invitation here. An unrelated account action cannot complete it.
     */
    public function confirmationReturn(Request $request, User $user): ?string
    {
        $marker = $request->session()->get(self::CONFIRMATION);
        if (! is_array($marker)) {
            return null;
        }
        $token = $request->session()->get('account_invitation_token');
        $user = $user->canonical();
        $invitation = is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? AccountInvitation::query()->where('token_hash', hash('sha256', $token))->first()
            : null;

        if ($invitation === null || (! $invitation->isVenueAdministration() && ! $invitation->isEventAttendance() && ! $invitation->isEventParticipation())
            || ($marker['revision'] ?? null) !== $this->formKey($invitation)
            || ($marker['user_id'] ?? null) !== $user->id
            || $user->isBlocked() || $user->trashed() || $user->isAnonymized()
            || $invitation->status !== 'pending'
            || ($invitation->accepted_user_id === null && $invitation->isExpired())) {
            $request->session()->forget(self::CONFIRMATION);

            return null;
        }

        if ($invitation->isEventParticipation()) {
            if (! config('features.invitations.event_participation') || ! $invitation->canManageLink()
                || ! $user->isConfirmed() || $this->current($request, $invitation) === null
                || ($invitation->recipient_user_id !== null && ! $user->isSameIdentity((int) $invitation->recipient_user_id))) {
                return null;
            }
            $request->session()->forget(self::CONFIRMATION);

            return route('event-invitations.continue');
        }

        if ($invitation->isEventAttendance()) {
            $ready = config('features.invitations.event_attendance')
                && $invitation->canManageLink() && $user->isConfirmed()
                && $this->current($request, $invitation) === 'accept'
                && ($invitation->recipient_user_id === null
                    || $user->isSameIdentity((int) $invitation->recipient_user_id));
            if (! $ready) {
                return null;
            }
            $request->session()->forget(self::CONFIRMATION);

            return route('attendance-invitations.continue');
        }

        $manager = app(AccountInvitationManager::class);
        $ready = $invitation->accepted_user_id !== null
            ? $user->isSameIdentity((int) $invitation->accepted_user_id) && $manager->canResume($invitation, $user)
            : $this->current($request, $invitation) === 'decline' && $manager->canRespondDecline($invitation, $user);

        if (! $ready) {
            return null;
        }

        $request->session()->forget(self::CONFIRMATION);

        return route('account-invitations.continue');
    }

    // A non-bearer form binding, including the link revision. A stale tab
    // must not act on another invitation installed in the browser session.
    public function formKey(AccountInvitation $invitation): string
    {
        return hash_hmac('sha256', (string) $invitation->public_id, $invitation->token_hash);
    }

    public function assertForm(Request $request, AccountInvitation $invitation): void
    {
        $key = $request->input('invitation_form_key');
        abort_unless(is_string($key) && hash_equals($this->formKey($invitation), $key), 409);
    }
}
