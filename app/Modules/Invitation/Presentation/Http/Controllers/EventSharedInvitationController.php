<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Enums\EventParticipantStatusEnum;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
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

    public function __construct(private readonly EventParticipationInvitationService $invitations) {}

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
        $event = $this->invitations->sharedViewerContext($source, $request->user());

        return response()->view('invitations.event-shared-link', ['event' => $event, 'sourceId' => $source->id])
            ->withHeaders(self::HEADERS);
    }

    public function begin(Request $request, EventIdentityParticipationService $participants, EventParticipationLinkController $individual): RedirectResponse
    {
        $source = $this->source($request);
        $data = $request->validate(['source_id' => ['required', 'integer']]);
        abort_unless((int) $data['source_id'] === (int) $source->id, 409);
        $event = $this->invitations->sharedViewerContext($source, $request->user());
        abort_unless($event !== null, 410);
        $user = $request->user()?->canonical();
        if ($user !== null) {
            abort_if($user->isBlocked() || $user->trashed() || $user->isAnonymized(), 403);
            $participant = $participants->effectiveParticipant($event, $user);
            if ($user->isSameIdentity((int) $source->organizer_user_id)
                || $user->isSameIdentity((int) $source->created_by_user_id)
                || ($participant?->status === EventParticipantStatusEnum::CONFIRMED
                    && $participant->confirmation_version === $event->participation_confirmation_version)) {
                return redirect()->route('events.show', $event->routeIdentifier())->withHeaders(self::HEADERS);
            }
            $existing = AccountInvitation::query()->eventParticipation()->where('scope_id', $event->id)
                ->whereIn('recipient_user_id', $user->identityIds())->where('status', 'pending')->unexpired()->latest('id')->first();
            if ($existing !== null && $this->invitations->preview($existing, $user) !== null) {
                return redirect()->route('account.invitations.show', $existing->public_id)->withHeaders(self::HEADERS);
            }
        }
        $visitor = $request->session()->get('event_shared_visitor');
        if (! is_string($visitor)) {
            $visitor = bin2hex(random_bytes(32));
            $request->session()->put('event_shared_visitor', $visitor);
        }
        $key = $user !== null ? 'user:'.$user->id : 'guest:'.$visitor;
        [$record, $token] = $this->invitations->openSharedLink($source, hash('sha256', $key));
        abort_unless($record->recipient_user_id === null || ($user !== null && $user->isSameIdentity((int) $record->recipient_user_id)), 410);
        $individual->installToken($request, $token);

        return redirect()->route('event-invitations.continue')->withHeaders(self::HEADERS);
    }

    private function source(Request $request): EventInvitationLink
    {
        abort_unless(config('features.invitations.event_participation'), 404);

        return EventInvitationLink::query()->findOrFail($request->session()->get('event_shared_invitation_id'));
    }
}
