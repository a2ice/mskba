<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\SearchDiscoverableUsers;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Application\Services\EventInvitationLinkHistory;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EventParticipationManagementController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(private readonly EventParticipationInvitationService $invitations) {}

    public function index(Request $request, string $event, SearchDiscoverableUsers $search,
        EventIdentityParticipationService $participants): Response|JsonResponse
    {
        [$record, $issuer] = $this->context($request, $event, readOnly: true);
        $history = app(EventInvitationLinkHistory::class);
        $canManage = $history->canManage($record, $issuer);
        $canCreate = $this->invitations->canOpenInvitationWorkspace($record, $issuer);
        $live = $request->expectsJson() && $request->boolean('workspace_state');
        $data = $request->validate(['query' => ['nullable', 'string', 'max:100']]);
        $query = trim((string) ($data['query'] ?? ''));
        $confirmedIds = $participants->confirmedIdentityIds($record);
        $candidates = ! $live && $canCreate && mb_strlen($query) >= 2
            ? $search->handle($issuer, $query, $confirmedIds, 15, UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED)
            : collect();
        // Keep the search surface consistent with block suppression before showing candidates.
        $candidates = $candidates->filter(function (User $candidate) use ($issuer, $record): bool {
            $owner = $record->organizerActor?->user?->canonical();
            if ($owner === null || $owner->isSameIdentity($candidate)) {
                return false;
            }
            $trust = app(\App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle::class);
            foreach ([$issuer, $owner] as $sender) {
                $pair = $trust->inspect($sender, $candidate);
                if ($pair === null || $pair->hasBlock) {
                    return false;
                }
            }

            return true;
        })->values();
        if ($request->expectsJson() && ! $live) {
            abort_unless($canCreate, 403);
            $identityIds = $issuer->identityIds();
            $candidateIds = $candidates->flatMap(fn (User $candidate) => $candidate->identityIds())->unique()->all();
            $pending = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
                ->whereIn('recipient_user_id', $candidateIds)->where('status', 'pending')->unexpired()->latest('id')->get();
            return response()->json(['candidates' => $candidates->map(function (User $candidate) use ($pending, $identityIds, $record): array {
                $ids = $candidate->identityIds();
                $duplicate = $pending->first(fn ($item) => in_array((int) $item->recipient_user_id, $ids, true));
                $result = ['id' => $candidate->id, 'name' => $candidate->nickname ?: $candidate->username ?: 'Пользователь №'.$candidate->id];
                if (!$duplicate) return $result;
                $result += ['disabled' => true, 'meta' => 'Приглашение уже отправлено'];
                // Never disclose another issuer's invitation identifier or history.
                if (in_array((int) $duplicate->created_by_user_id, $identityIds, true)) {
                    $newer = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
                        ->whereIn('created_by_user_id', $identityIds)->where('id', '>', $duplicate->id)->count();
                    $result['href'] = route('events.participation-invitations.index', [$record->routeIdentifier(), 'page' => intdiv($newer, 20) + 1], absolute: false).'#sent-invitation-'.$duplicate->id;
                }
                return $result;
            })->values()])->withHeaders(self::HEADERS);
        }
        $identityIds = $issuer->identityIds();
        $pagination = $request->except('workspace_state');
        $records = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
            ->whereIn('created_by_user_id', $identityIds)->latest('id')->paginate(20)->appends($pagination);

        $sharedLinks = EventInvitationLink::query()->where('event_id', $record->id)
            ->when(! $canManage, fn ($q) => $q->whereIn('created_by_user_id', $identityIds))
            ->withCount(['visits' => fn ($q) => $q->whereNull('merged_into_id'), 'invitations',
                'invitations as joined_count' => fn ($q) => $q->where('status', 'completed')
                    ->whereIn('accepted_user_id', $confirmedIds)])
            ->latest('id')->paginate(10, ['*'], 'shared_page')->appends($pagination);
        $individualLinks = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
            ->whereIn('created_by_user_id', $issuer->identityIds())->whereNull('event_invitation_link_id')
            ->where(fn ($q) => $q->where('recipient_mode', 'single_use_link')->orWhereNotNull('token_ciphertext'))
            ->latest('id')->paginate(10, ['*'], 'individual_page')->appends($pagination);
        $workspaceData = [
            'event' => $record, 'canCreate' => $canCreate, 'canManageHistory' => $canManage,
            'issuerIdentityIds' => $identityIds, 'sharedLinks' => $sharedLinks,
            'individualLinks' => $individualLinks, 'records' => $records,
            'invitationPeers' => $records->getCollection()->mapWithKeys(fn ($item) => [$item->id => app(\App\Modules\Invitation\Application\Services\InvitationPeerPresentation::class)->describe($item, $issuer, false)]),
        ];
        if ($live) {
            return response()->json([
                'html' => view('invitations.partials.event-invitation-workspace-lists', $workspaceData)->render(),
                'can_create' => $canCreate,
            ])->withHeaders(self::HEADERS);
        }
        $link = null;
        $telegramLink = null;
        $issued = $request->session()->get('participation_invitation_issued');
        if ($canCreate && is_array($issued) && ($issued['event_id'] ?? null) === $record->id
            && ($issued['issuer_id'] ?? null) === $issuer->id && is_string($issued['token'] ?? null)) {
            $fresh = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
                ->whereKey($issued['id'] ?? 0)->where('token_hash', hash('sha256', $issued['token']))->first();
            if ($fresh !== null && $fresh->recipient_mode === 'single_use_link' && $fresh->canManageLink() && ! $fresh->isExpired()) {
                $link = route('event-invitations.show', $issued['token']);
                $bot = ltrim(trim((string) config('telegram.bot_username')), '@');
                if (config('features.invitations.mini_app') && preg_match('/^[A-Za-z0-9_]{5,32}$/D', $bot)) {
                    $telegramLink = 'https://t.me/'.$bot.'?startapp=event_invite_'.$issued['token'];
                }
            }
        }

        return response()->view('invitations.event-participation-management', [
            ...$workspaceData,
            'friendMode' => ! $canManage, 'query' => $query, 'candidates' => $candidates, 'link' => $link, 'telegramLink' => $telegramLink,
            'historyChannel' => 'event-invitation-history.'.$record->id.($canManage ? '.managers' : '.issuer.'.$issuer->id),
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request, string $event, SearchDiscoverableUsers $search): RedirectResponse|JsonResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        $data = $request->validate([
            'user_id' => ['required_without:external', 'nullable', 'integer', 'min:1'],
            'external' => ['nullable', 'boolean'],
            'link_type' => ['nullable', 'in:individual,shared'],
            'expiry_unit' => ['nullable', 'in:hours,days,until_closed'],
            'days' => ['required_unless:expiry_unit,until_closed', 'nullable', 'integer', 'min:1', 'max:720'],
        ]);
        $unit = $data['expiry_unit'] ?? 'days';
        $amount = (int) ($data['days'] ?? 0);
        if ($request->boolean('external')) {
            abort_if(isset($data['user_id']), 422);
            if (($data['link_type'] ?? 'individual') === 'shared') {
                $source = $this->invitations->createSharedLink($record, $issuer, $unit, $amount);
                $url = route('event-shared-invitations.show', $source->token_ciphertext);
                if ($request->expectsJson()) {
                    return response()->json(['url' => $url, 'type' => 'shared', 'workspace_url' => route('events.participation-invitations.index', $record->routeIdentifier())], 201)->withHeaders(self::HEADERS);
                }

                return redirect()->route('events.participation-invitations.index', $record->routeIdentifier())
                    ->with('shared_invitation_issued', $source->id)->withHeaders(self::HEADERS);
            }
            [$invitation, $token] = $this->invitations->issue($record, $issuer, null, $amount, $unit);
            if ($request->expectsJson()) {
                return response()->json(['url' => route('event-invitations.show', $token), 'type' => 'individual', 'workspace_url' => route('events.participation-invitations.index', $record->routeIdentifier())], 201)->withHeaders(self::HEADERS);
            }

            return redirect()->route('events.participation-invitations.index', $record->routeIdentifier())
                ->with('participation_invitation_issued', [
                    'event_id' => $record->id, 'issuer_id' => $issuer->id,
                    'id' => $invitation->id, 'token' => $token,
                ])->withHeaders(self::HEADERS);
        }
        $recipient = $search->findVisibleById($issuer, (int) ($data['user_id'] ?? 0),
            UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED);
        abort_unless($recipient !== null, 403);
        [$invitation] = $this->invitations->issue($record, $issuer, $recipient, $amount, $unit);

        if ($request->expectsJson()) {
            return response()->json([
                'invitation_id' => $invitation->public_id,
                'message' => 'Приглашение отправлено.',
            ], 201)->withHeaders(self::HEADERS);
        }

        return redirect()->route('account.invitations.show', $invitation->public_id)
            ->with('status', 'Приглашение отправлено. Получатель увидит его в личном кабинете.')
            ->withHeaders(self::HEADERS);
    }

    public function history(Request $request, string $event, int $link, EventInvitationLinkHistory $history): JsonResponse
    {
        abort_unless(config('features.invitations.event_participation'), 404);
        $record = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        $source = EventInvitationLink::query()->where('event_id', $record->id)->findOrFail($link);
        $viewer = $request->user()?->canonical();
        abort_unless($history->canRead($record, $source, $viewer), 403);
        $data = $request->validate(['filter' => ['nullable', 'in:visits,invitations,joined'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);

        return response()->json($history->snapshot($record, $source, $viewer, $data['filter'] ?? 'visits', (int) ($data['page'] ?? 1)))
            ->withHeaders(self::HEADERS);
    }

    public function revokeLink(Request $request, string $event, string $kind, int $link): RedirectResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        if ($kind === 'shared') {
            $source = EventInvitationLink::query()->where('event_id', $record->id)
                ->whereIn('created_by_user_id', $issuer->identityIds())->findOrFail($link);
            $this->invitations->revokeSharedLink($source, $issuer);
        } else {
            abort_unless($kind === 'individual', 404);
            $source = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
                ->whereIn('created_by_user_id', $issuer->identityIds())->whereNull('event_invitation_link_id')
                ->where(fn ($q) => $q->where('recipient_mode', 'single_use_link')->orWhereNotNull('token_ciphertext'))->findOrFail($link);
            $this->invitations->revoke($source, $issuer);
        }

        return redirect()->route('events.participation-invitations.index', $record->routeIdentifier())
            ->with('status', 'Ссылка отозвана.')->withHeaders(self::HEADERS);
    }

    private function context(Request $request, string $event, bool $readOnly = false): array
    {
        abort_unless(config('features.invitations.event_participation'), 404);
        $record = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        $issuer = $request->user()?->canonical();
        abort_unless($issuer !== null && ($readOnly
            ? app(EventInvitationLinkHistory::class)->canOpenWorkspace($record, $issuer)
            : $this->invitations->canOpenInvitationWorkspace($record, $issuer)), 403);

        return [$record, $issuer];
    }
}
