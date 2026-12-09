<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Application\Services\EventInvitationVisitTracker;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EventSharedInvitationController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly EventParticipationInvitationService $invitations,
        private readonly EventIdentityParticipationService $participants,
    ) {}

    public function entry(Request $request, string $token): RedirectResponse
    {
        abort_unless(config('features.invitations.event_participation'), 404);
        $source = EventInvitationLink::query()->where('token_hash', hash('sha256', $token))->firstOrFail();
        $request->session()->put('event_shared_invitation_id', $source->id);

        return redirect()->route('event-shared-invitations.continue')->withHeaders(self::HEADERS);
    }

    public function show(Request $request): Response
    {
        $source = $this->source($request);
        $user = $request->user()?->canonical();
        $event = $this->invitations->sharedViewerContext($source, $user);
        $destination = $event === null ? ['state' => 'unavailable'] : $this->destination($event, $source, $user);
        if ($event !== null) {
            app(EventInvitationVisitTracker::class)->record($request, $source, $user);
        }
        $full = $event !== null && ! $event->hasEnded() && $event->max_participants !== null
            && $this->participants->confirmedIdentityCount($event) >= $event->max_participants;
        $event?->loadMissing(['venue', 'court']);

        return response()->view('invitations.event-shared-link', [
            'event' => $event, 'sourceId' => $source->id, 'state' => $destination['state'],
            'full' => $full, 'currentUser' => $user,
        ])->withHeaders(self::HEADERS);
    }

    public function begin(Request $request, EventParticipationLinkController $individual): RedirectResponse
    {
        $source = $this->source($request);
        $data = $request->validate(['source_id' => ['required', 'integer']]);
        abort_unless((int) $data['source_id'] === (int) $source->id, 409);
        $user = $request->user()?->canonical();
        $event = $this->invitations->sharedViewerContext($source, $user);
        abort_unless($event !== null, 410);
        $destination = $this->destination($event, $source, $user);
        if ($destination['state'] === 'event') {
            app(EventInvitationVisitTracker::class)->record($request, $source, $user, stage: 'event');
            return redirect()->route('events.show', $event->routeIdentifier())->withHeaders(self::HEADERS);
        }
        if (isset($destination['invitation'])) {
            app(EventInvitationVisitTracker::class)->record($request, $source, $user, $destination['invitation'], $destination['state']);
            return redirect()->route('account.invitations.show', $destination['invitation']->public_id)->withHeaders(self::HEADERS);
        }
        if ($destination['state'] === 'draft_participant') {
            abort(409, 'Предварительное участие уже подтверждено.');
        }
        $visitor = $request->session()->get('event_shared_visitor');
        if (! is_string($visitor)) {
            $visitor = bin2hex(random_bytes(32));
            $request->session()->put('event_shared_visitor', $visitor);
        }
        $guestHash = hash('sha256', 'guest:'.$visitor);
        // An authenticated but not yet confirmed account continues the ordinary
        // onboarding path; association is postponed until confirmation.
        $viewer = $user?->isConfirmed() ? $user : null;
        $key = $viewer !== null ? hash('sha256', 'user:'.$viewer->id) : $guestHash;
        [$record, $token] = $this->invitations->openSharedLink($source, $key, $viewer, $guestHash);
        abort_unless($record->matchesSourceViewer($user)
            && ($record->recipient_user_id === null || ($user !== null && $user->isSameIdentity((int) $record->recipient_user_id))), 403);
        if ($record->recipient_user_id !== null) {
            return redirect()->route('account.invitations.show', $record->public_id)->withHeaders(self::HEADERS);
        }
        abort_unless($record->canManageLink() && ! $record->isExpired(), 410);
        app(EventInvitationVisitTracker::class)->record($request, $source, $user, $record);
        $individual->installToken($request, $token);

        return redirect()->route('event-invitations.continue')->withHeaders(self::HEADERS);
    }

    /** @return array{state:string,invitation?:AccountInvitation} */
    private function destination(Event $event, EventInvitationLink $source, ?User $user): array
    {
        if ($user === null) {
            return ['state' => 'guest'];
        }
        if ($user->isSameIdentity((int) $source->organizer_user_id)) {
            return ['state' => 'event'];
        }
        if ($reconfirmation = $this->invitations->pendingReconfirmationInvitation($event, $user)) {
            return ['state' => 'reconfirm', 'invitation' => $reconfirmation];
        }
        $participant = $this->participants->effectiveParticipant($event, $user);
        if ($participant?->status === EventParticipantStatusEnum::CONFIRMED
            && $participant->confirmation_version === $event->participation_confirmation_version) {
            if ($event->status !== EventStatusEnum::DRAFT) {
                return ['state' => 'event'];
            }
            $receipt = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
                ->whereIn('accepted_user_id', $user->identityIds())->where('status', 'completed')->latest('id')->first();

            return $receipt === null ? ['state' => 'draft_participant'] : ['state' => 'receipt', 'invitation' => $receipt];
        }
        $existing = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->whereIn('recipient_user_id', $user->identityIds())->where('status', 'pending')->unexpired()->latest('id')->first();
        if ($existing !== null && $this->invitations->preview($existing, $user) !== null) {
            return ['state' => 'existing', 'invitation' => $existing];
        }
        $child = $this->invitations->sharedAccountChild($source, $user);
        if ($child !== null) {
            if ($child->recipient_user_id !== null && $user->isSameIdentity((int) $child->recipient_user_id)) {
                return ['state' => 'receipt', 'invitation' => $child];
            }

            return ['state' => $child->canManageLink() && ! $child->isExpired() ? 'resume' : 'child_unavailable'];
        }
        $completed = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
            ->whereIn('accepted_user_id', $user->identityIds())->where('status', 'completed')->latest('id')->first();
        if ($completed !== null && ($this->invitations->gameResult($completed, $user)['admission_active'] ?? false)) {
            return ['state' => 'receipt', 'invitation' => $completed];
        }

        return ['state' => 'new'];
    }

    private function source(Request $request): EventInvitationLink
    {
        abort_unless(config('features.invitations.event_participation'), 404);

        return EventInvitationLink::query()->findOrFail($request->session()->get('event_shared_invitation_id'));
    }
}
