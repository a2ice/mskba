<?php

namespace App\Modules\Invitation\Presentation\Http\Support;

use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Http\Request;

final class InvitationIntentSession
{
    private const KEY = 'account_invitation_intent';

    public function current(Request $request, AccountInvitation $invitation): ?string
    {
        $intent = $request->session()->get(self::KEY);
        if (! is_array($intent) || ($intent['revision'] ?? null) !== $this->formKey($invitation)) {
            return null;
        }

        return in_array($intent['action'] ?? null, ['accept', 'decline'], true) ? $intent['action'] : null;
    }

    public function remember(Request $request, AccountInvitation $invitation, string $action): void
    {
        abort_unless(in_array($action, ['accept', 'decline'], true), 422);
        $request->session()->put(self::KEY, [
            'revision' => $this->formKey($invitation),
            'action' => $action,
        ]);
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::KEY);
    }

    // A non-bearer form binding, including the link revision. A stale tab
    // must not act on another invitation installed in the browser session.
    public function formKey(AccountInvitation $invitation): string
    {
        return hash_hmac('sha256', (string) $invitation->public_id, $invitation->token_hash);
    }

    public function assertForm(Request $request, AccountInvitation $invitation, bool $required = true): void
    {
        if (! $required && ! $request->has('invitation_form_key')) {
            return;
        }

        $key = $request->input('invitation_form_key');
        abort_unless(is_string($key) && hash_equals($this->formKey($invitation), $key), 409);
    }
}
