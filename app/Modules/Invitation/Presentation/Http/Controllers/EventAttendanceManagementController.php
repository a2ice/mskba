<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\SearchDiscoverableUsers;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\Process\Process;
use Throwable;

final class EventAttendanceManagementController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(private readonly EventAttendanceInvitationService $attendance) {}

    public function index(Request $request, string $event, SearchDiscoverableUsers $search,
        EventIdentityParticipationService $participants): Response
    {
        [$record, $issuer] = $this->context($request, $event);
        $canIssue = $this->attendance->canIssue($record, $issuer);
        $query = trim((string) ($request->validate(['query' => ['nullable', 'string', 'max:100']])['query'] ?? ''));
        $candidates = $canIssue && mb_strlen($query) >= 2
            ? $search->handle($issuer, $query, $participants->confirmedIdentityIds($record), 15,
                UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED)
            : collect();
        $invitations = $this->invitations($record)->latest('id')->paginate(20)->withQueryString();

        // The raw token lives only in the issuing browser's flash session. It
        // is not recoverable from the invitation table and never appears in
        // the management URL. Verify ownership and current revision again.
        $issued = $request->session()->get('attendance_invitation_issued');
        $link = null;
        $qr = null;
        if ($canIssue && is_array($issued) && ($issued['event_id'] ?? null) === $record->id
            && ($issued['issuer_id'] ?? null) === $issuer->id && is_string($issued['token'] ?? null)) {
            $fresh = $this->invitations($record)->whereKey($issued['id'] ?? 0)
                ->where('token_hash', hash('sha256', $issued['token']))->first();
            if ($fresh !== null && $fresh->canManageLink() && ! $fresh->isExpired()) {
                $link = route('attendance-invitations.show', $issued['token']);
                $qr = $this->qr($link);
            }
        }

        $correctionGames = collect();
        if (config('features.invitations.historical_game_corrections')) {
            $actor = app(\App\Modules\Identity\Application\Services\CurrentActorResolver::class)->resolve($issuer, null);
            if ($actor !== null) {
                $service = app(\App\Modules\Event\Application\Services\GameHistoricalCorrectionService::class);
                $correctionGames = $record->games()->where('status', 'completed')->orderBy('id')->get()
                    ->filter(fn ($game) => $service->canPropose($record, $game, $actor));
            }
        }

        return response()->view('invitations.attendance-management', [
            'event' => $record, 'issuer' => $issuer, 'canIssue' => $canIssue,
            'invitations' => $invitations, 'query' => $query, 'candidates' => $candidates,
            'link' => $link, 'qr' => $qr,
            'confirmedCount' => $participants->confirmedIdentityCount($record),
            'correctionGames' => $correctionGames,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request, string $event, SearchDiscoverableUsers $search): RedirectResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        $data = $request->validate(['user_id' => ['nullable', 'integer', 'min:1'], 'days' => ['required', 'integer', 'between:1,30']]);
        $recipient = isset($data['user_id'])
            ? $search->findVisibleById($issuer, (int) $data['user_id'],
                UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED)
            : null;
        abort_if(isset($data['user_id']) && $recipient === null, 403);
        [$invitation, $token] = $this->attendance->issue($record, $issuer, $recipient, (int) $data['days']);

        return $this->issued($request, $record, $issuer, $invitation, $token);
    }

    public function rotate(Request $request, string $event, int $invitation): RedirectResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        $target = $this->invitations($record)->findOrFail($invitation);
        $token = $this->attendance->rotate($target, $issuer);

        return $this->issued($request, $record, $issuer, $target, $token);
    }

    public function revoke(Request $request, string $event, int $invitation): RedirectResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        $this->attendance->revoke($this->invitations($record)->findOrFail($invitation), $issuer);

        return redirect()->route('events.attendance-invitations.index', $record->routeIdentifier())
            ->with('status', 'Приглашение отозвано.')->withHeaders(self::HEADERS);
    }

    private function context(Request $request, string $identifier): array
    {
        abort_unless(config('features.invitations.event_attendance'), 404);
        $event = Event::query()->whereRouteIdentifier($identifier)->firstOrFail();
        $user = $request->user()?->canonical();
        abort_unless($user !== null && $this->attendance->canManage($event, $user), 403);

        return [$event, $user];
    }

    private function invitations(Event $event): \Illuminate\Database\Eloquent\Builder
    {
        return AccountInvitation::query()->where('category', 'user')->where('purpose', 'event_attendance')
            ->where('scope_type', 'event')->where('scope_id', $event->id);
    }

    private function issued(Request $request, Event $event, User $issuer, AccountInvitation $invitation, string $token): RedirectResponse
    {
        return redirect()->route('events.attendance-invitations.index', $event->routeIdentifier())
            ->with('attendance_invitation_issued', [
                'event_id' => $event->id, 'issuer_id' => $issuer->id,
                'id' => $invitation->id, 'token' => $token,
            ])->withHeaders(self::HEADERS);
    }

    private function qr(string $link): ?string
    {
        // Use the portal's existing local qrencode binary. Pass the secret via
        // stdin, not a command-line argument, and never send it to a third party.
        try {
            $process = new Process([(string) config('document-templates.qr.binary', 'qrencode'),
                '-t', 'PNG', '-o', '-', '-m', '4', '-s', '8']);
            $process->setInput($link);
            $process->setTimeout(10);
            $process->run();
            $png = $process->getOutput();
            if ($process->isSuccessful() && str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
                return 'data:image/png;base64,'.base64_encode($png);
            }
        } catch (Throwable) {
            // The individual link remains usable when QR rendering is unavailable.
        }

        return null;
    }
}
