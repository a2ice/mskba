<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Identity\Domain\Models\ContextualActionIntent;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Browser-bound intent, distinct from authentication. No arbitrary redirect or action URL is accepted. */
final class ContextualActionIntents
{
    private const SESSION_KEY = 'contextual_action.browser';

    public function stage(Request $request, string $kind, int $target, array $payload, ?string $requestId = null): ContextualActionIntent
    {
        $secret = $request->session()->get(self::SESSION_KEY);
        if (! is_string($secret)) {
            $secret = bin2hex(random_bytes(32));
            $request->session()->put(self::SESSION_KEY, $secret);
        }
        // Independent tabs retain independent drafts. A retry of the same
        // client request gets its existing intent, never a second execution.
        return DB::transaction(function () use ($request, $kind, $target, $payload, $secret, $requestId) {
            $hash = hash('sha256', $secret);
            $id = $requestId ?? (string) Str::uuid();
            $existing = ContextualActionIntent::query()->where('public_id', $id)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->browser_hash, $hash)
                    && $existing->kind === $kind && (int) $existing->target_id === $target, 409);
                abort_if($existing->cancelled_at !== null || $existing->expires_at->isPast(), 410);
                abort_unless($existing->user_id === null || $request->user()?->canonical()->isSameIdentity((int) $existing->user_id), 403);
                abort_unless($existing->completed_at !== null || $existing->payload == $payload, 409);
                return $existing;
            }
            return ContextualActionIntent::query()->create([
                'public_id' => $id, 'browser_hash' => $hash, 'kind' => $kind, 'target_id' => $target,
                'payload' => $payload, 'user_id' => $request->user()?->canonical()->id, 'expires_at' => now()->addHour(),
            ]);
        }, 3);
    }

    public function read(Request $request, string $token, bool $lock = false): ContextualActionIntent
    {
        $secret = $request->session()->get(self::SESSION_KEY);
        abort_unless(is_string($secret), 404);
        $query = ContextualActionIntent::query()->where('public_id', $token)
            ->where('browser_hash', hash('sha256', $secret));
        $row = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        abort_if($row->cancelled_at !== null || $row->expires_at->isPast(), 410);
        if ($row->user_id !== null) {
            abort_unless($request->user()?->canonical()->isSameIdentity((int) $row->user_id), 403);
        }
        return $row;
    }

    public function bind(ContextualActionIntent $row, User $user): void
    {
        $user = $user->canonical();
        abort_unless($row->user_id === null || $user->isSameIdentity((int) $row->user_id), 403);
        $row->forceFill(['user_id' => $user->id])->save();
    }

    public function ready(User $user): bool
    {
        $user = $user->canonical();
        return ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && app(VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)
            && ! app(PersonalDataDistributionConsentService::class)->requiresSetup($user);
    }

    /** The domain action and completion receipt commit together. */
    public function execute(Request $request, string $token, callable $action): ContextualActionIntent
    {
        return DB::transaction(function () use ($request, $token, $action) {
            $row = $this->read($request, $token, true);
            $user = $request->user()?->canonical();
            abort_unless($user !== null && $this->ready($user), 403);
            $this->bind($row, $user);
            if ($row->completed_at !== null) {
                return $row;
            }
            $action($row, $user);
            if ($row->created_account_at === null) {
                $this->discardTemporaryContact($row);
            }
            $row->forceFill(['completed_at' => now(), 'payload' => null, 'signup' => null])->save();
            return $row;
        }, 3);
    }

    public function cancel(Request $request, string $token): void
    {
        DB::transaction(function () use ($request, $token): void {
            $row = $this->read($request, $token, true);
            abort_if($row->completed_at !== null, 409);
            $this->cancelLocked($row);
        }, 3);
    }

    private function cancelLocked(ContextualActionIntent $row): void
    {
        $this->discardTemporaryContact($row);
        $row->forceFill(['cancelled_at' => now(), 'payload' => null, 'signup' => null])->save();
    }

    public function discardTemporaryContact(ContextualActionIntent $row): void
    {
        if ($row->contact_id !== null) {
            $contact = Contact::query()->where('contactable_type', 'contextual_action_intent')
                ->where('contactable_id', $row->id)->whereKey($row->contact_id)->first();
            $row->forceFill(['contact_id' => null])->save();
            $contact?->forceDelete();
        }
    }

    public function prune(): void
    {
        ContextualActionIntent::query()->where('expires_at', '<', now())->chunkById(100, function ($rows): void {
            foreach ($rows as $item) {
                DB::transaction(function () use ($item): void {
                    $row = ContextualActionIntent::query()->where('expires_at', '<', now())->lockForUpdate()->find($item->id);
                    if ($row !== null) {
                        $this->discardTemporaryContact($row);
                        $row->delete();
                    }
                }, 3);
            }
        });
    }
}
