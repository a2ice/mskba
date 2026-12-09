<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use App\Modules\Invitation\Domain\Models\EventInvitationLinkVisit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** First-party session telemetry; no IP, user-agent, bearer token or fingerprint is stored. */
final class EventInvitationVisitTracker
{
    public function visitorHash(Request $request): string
    {
        $visitor = $request->session()->get('event_shared_visitor');
        if (! is_string($visitor)) {
            $visitor = bin2hex(random_bytes(32));
            $request->session()->put('event_shared_visitor', $visitor);
        }

        return hash('sha256', 'guest:'.$visitor);
    }

    /** Caller has checked source context and current viewer access. No participation mutation. */
    public function record(Request $request, EventInvitationLink $source, ?User $viewer,
        ?AccountInvitation $child = null, ?string $stage = null): void
    {
        $sessionKey = 'event_shared_visit_keys.'.$source->id;
        $hash = $request->session()->get($sessionKey, $this->visitorHash($request));
        $viewer = $viewer?->canonical();
        if ($viewer !== null && ($viewer->isBlocked() || $viewer->trashed() || $viewer->isAnonymized())) {
            return;
        }
        // Unconfirmed identities remain anonymous; registration itself is a separate stage.
        $viewer = $viewer?->isConfirmed() ? $viewer : null;
        // Telemetry must not turn a successfully committed registration or invitation into an HTTP failure.
        try {
            $this->persist($request, $source, $hash, $sessionKey, $viewer, $child, $stage);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function persist(Request $request, EventInvitationLink $source, string $hash, string $sessionKey,
        ?User $viewer, ?AccountInvitation $child, ?string $stage): void
    {
        $nextHash = DB::transaction(function () use ($source, $hash, $viewer, $child, $stage): ?string {
            // Match the domain writer's identity-before-source lock order (including FK checks).
            if ($viewer !== null) {
                $viewer = User::query()->lockForUpdate()->find($viewer->id);
                if ($viewer === null || $viewer->canonical_user_id !== null || ! $viewer->isConfirmed()
                    || $viewer->isBlocked() || $viewer->isAnonymized()) {
                    return null;
                }
            }
            $source = EventInvitationLink::query()->lockForUpdate()->find($source->id);
            if ($source === null || ! $source->isActive()) {
                return null;
            }
            if ($child !== null && (int) $child->event_invitation_link_id !== (int) $source->id) {
                $child = null; // Existing addressed invitation is not a conversion of this source.
            }
            $guest = $source->visits()->where('visitor_hash', $hash)->first();
            if ($guest !== null && $guest->viewer_user_id !== null
                && ($viewer === null || ! $viewer->isSameIdentity((int) $guest->viewer_user_id))) {
                $guest = null;
            }
            $account = $viewer === null ? null : $source->visits()->whereNull('merged_into_id')
                ->whereIn('viewer_user_id', $viewer->identityIds())->oldest('id')->first();
            $visit = $account ?? $guest;
            if ($visit?->merged_into_id !== null) {
                $visit = $account; // Never follow a merged guest into a different signed-in identity.
            }
            if ($visit === null) {
                $key = $hash;
                // A shared browser can change accounts. Do not revive the previous visitor row.
                if ($source->visits()->where('visitor_hash', $key)->exists()) {
                    $key = hash('sha256', $key.':'.Str::uuid());
                }
                $hash = $key;
                $visit = $source->visits()->create([
                    'public_id' => (string) Str::uuid(), 'visitor_hash' => $key,
                    'viewer_user_id' => $viewer?->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
                    'identified_at' => $viewer === null ? null : now(),
                ]);
            }
            $merged = $account !== null && $guest !== null && $guest->id !== $account->id && $guest->merged_into_id === null;
            if ($merged) {
                $visit->first_seen_at = $visit->first_seen_at->min($guest->first_seen_at);
                $visit->started_at ??= $guest->started_at;
                $visit->registered_at ??= $guest->registered_at;
                $visit->account_invitation_id ??= $guest->account_invitation_id;
                $guest->forceFill(['merged_into_id' => $visit->id, 'viewer_user_id' => null])->save();
            }
            if ($viewer !== null) {
                $visit->viewer_user_id ??= $viewer->id;
                $visit->identified_at ??= now();
            }
            $visit->last_seen_at = now();
            if ($child !== null) {
                $visit->account_invitation_id = $child->id;
            }
            if ($stage === 'onboarding') {
                $visit->started_at ??= now();
            } elseif ($stage === 'registered') {
                $visit->started_at ??= now();
                $visit->registered_at ??= now();
            } elseif (in_array($stage, ['event', 'existing', 'reconfirm', 'receipt', 'draft_participant'], true)) {
                $visit->destination = $stage;
            }
            $changed = $merged || $visit->wasRecentlyCreated || $visit->isDirty(['account_invitation_id','identified_at','started_at','registered_at','destination','first_seen_at','viewer_user_id']);
            $visit->save();
            if ($changed) {
                app(EventInvitationHistoryInvalidator::class)->changed((int) $source->event_id, (int) $source->created_by_user_id);
            }

            return $hash;
        }, 3);
        if ($nextHash !== null) {
            $request->session()->put($sessionKey, $nextHash);
        }
    }

    /** Only the current scoped child may contribute onboarding progress. */
    public function child(Request $request, AccountInvitation $child, ?User $viewer, ?string $stage = null): void
    {
        if ($child->event_invitation_link_id === null || ! $child->matchesSourceViewer($viewer)
            || ($child->recipient_user_id !== null && ($viewer === null || ! $viewer->isSameIdentity((int) $child->recipient_user_id)))) {
            return;
        }
        $source = EventInvitationLink::query()->find($child->event_invitation_link_id);
        try {
            if ($source !== null && ($stage === 'registered'
                || app(EventParticipationInvitationService::class)->externalDiscussionContext($child, $viewer) !== null)) {
                $this->record($request, $source, $viewer, $child, $stage);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
