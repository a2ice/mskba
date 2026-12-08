<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Models\ContextualActionIntent;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Presentation\Mail\ContextualWelcomeMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

final class ContextualWelcome
{
    /** A mail failure never undoes a completed event action. Retry on receipt. */
    public function deliver(ContextualActionIntent $intent, User $viewer): bool
    {
        try {
            return DB::transaction(function () use ($intent, $viewer): bool {
                $row = ContextualActionIntent::query()->lockForUpdate()->findOrFail($intent->id);
                abort_unless($viewer->canonical()->isSameIdentity((int) $row->user_id), 403);
                if ($row->created_account_at === null || $row->welcome_sent_at !== null) {
                    return true;
                }
                $user = $viewer->canonical()->fresh();
                $contact = $user->identityContactsQuery()->whereNotNull('verified_at')
                    ->where('type', 'email')->find($row->contact_id);
                if ($contact === null || $user->password !== null || $user->password_updated_at !== null) {
                    return false;
                }
                $url = URL::temporarySignedRoute('contextual.password.show', now()->addDay(), [
                    'user' => $user->id, 'contact' => $contact->id, 'address' => hash_hmac('sha256', $contact->value, (string) config('app.key')),
                ]);
                Mail::to($contact->value)->send(new ContextualWelcomeMail($user->username, $url));
                $row->forceFill(['welcome_sent_at' => now()])->save();
                return true;
            });
        } catch (Throwable $exception) {
            Log::warning('Contextual welcome delivery failed', ['exception' => $exception::class]);
            return false;
        }
    }
}
