<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\UseCases\SetUserPasswordHandler;
use App\Modules\Identity\Domain\Exceptions\InvalidIdentityValueException;
use App\Modules\Identity\Domain\Models\User;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ContextualPasswordController
{
    private function eligible(Request $request, int $user, int $contact, bool $lock = false): User
    {
        $query = User::query()->whereNull('canonical_user_id');
        $account = ($lock ? $query->lockForUpdate() : $query)->findOrFail($user);
        abort_unless(! $account->isBlocked() && ! $account->trashed() && ! $account->isAnonymized()
            && $account->password === null && $account->password_updated_at === null && $account->registration_channel?->value === 'site_contact_first'
            && $account->consents()->where('source', 'contextual_onboarding')->whereNull('revoked_at')->exists(), 410);
        $email = $account->identityContactsQuery()->where('type', 'email')->whereNotNull('verified_at')->whereKey($contact)->firstOrFail();
        abort_unless(hash_equals(hash_hmac('sha256', $email->value, (string) config('app.key')), (string) $request->query('address')), 410);
        abort_if($request->user() !== null && ! $request->user()->canonical()->isSameIdentity($account), 403);
        return $account;
    }

    public function show(Request $request, int $user, int $contact): Response
    {
        $account = $this->eligible($request, $user, $contact);
        return ThemeResolver::page('auth.contextual-password', ['login' => $account->username, 'formUrl' => $request->fullUrl()])
            ->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function store(Request $request, int $user, int $contact, SetUserPasswordHandler $passwords): RedirectResponse
    {
        $data = $request->validate(['password' => ['required','string','confirmed','max:255']]);
        try {
            DB::transaction(function () use ($request, $user, $contact, $passwords, $data): void {
                $account = $this->eligible($request, $user, $contact, true);
                $passwords->handle($account, null, $data['password']);
            }, 3);
        } catch (InvalidIdentityValueException $exception) {
            return redirect()->to($request->fullUrl())->withErrors(['password' => $exception->getMessage()]);
        }
        return redirect()->route($request->user() === null ? 'login' : 'account')->with('status', 'Пароль установлен. Ссылка больше не действует.');
    }
}
