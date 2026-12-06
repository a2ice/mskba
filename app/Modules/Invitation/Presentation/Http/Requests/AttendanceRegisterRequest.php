<?php

namespace App\Modules\Invitation\Presentation\Http\Requests;

use App\Modules\Identity\Presentation\Http\Requests\RegisterRequest;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;

final class AttendanceRegisterRequest extends RegisterRequest
{
    protected $redirectRoute = 'attendance-invitations.continue';

    protected function prepareForValidation(): void
    {
        abort_unless(config('features.invitations.event_attendance'), 404);
        abort_if($this->user() !== null, 409);
        $record = app(EventAttendanceInvitationService::class)
            ->findByToken((string) $this->session()->get('account_invitation_token', ''));
        $intents = app(InvitationIntentSession::class);
        $intents->assertForm($this, $record);
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        abort_unless($record->recipient_user_id === null && $intents->current($this, $record) === 'accept', 409);

        parent::prepareForValidation();
    }

    public function rules(): array
    {
        // Keep the normal domain username/password rules. Never trust a
        // client-supplied participation/system role or contact verification.
        $rules = array_intersect_key(parent::rules(), array_flip([
            'username', 'password', 'first_name', 'privacy_consent',
        ]));
        $rules['first_name'] = ['required', 'string', 'max:255'];
        $rules['accept_invitation'] = ['accepted'];
        if (config('features.invitations.event_trust_recording')) {
            $rules['trust_acknowledged'] = ['accepted'];
        }

        return $rules;
    }
}
