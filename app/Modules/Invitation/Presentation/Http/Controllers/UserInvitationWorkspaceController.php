<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventAttendanceInvitationService;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Application\Services\InvitationLifecycle;
use App\Modules\Invitation\Application\Services\GroupInvitationWorkspace;
use App\Modules\Invitation\Domain\Enums\InvitationDecisionStatusEnum;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class UserInvitationWorkspaceController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly EventParticipationInvitationService $participation,
        private readonly EventAttendanceInvitationService $attendance,
        private readonly InvitationLifecycle $lifecycle,
        private readonly GroupInvitationWorkspace $groups,
        private readonly \App\Modules\Invitation\Application\Services\UserInvitationConversation $conversation,
        private readonly \App\Modules\Invitation\Application\Services\PersonalFriendInvitationService $friends,
        private readonly \App\Modules\Invitation\Application\Services\SectionTraineeInvitationService $sectionTrainees,
        private readonly \App\Modules\VenueBooking\Application\Services\ExternalRentalEventLinkInvitations $rentalLinks,
    ) {}

    /** REST projection: no raw tokens, contacts or inferred profile data. */
    public function apiIndex(Request $request): \Illuminate\Http\JsonResponse
    {
        $this->assertApi();
        $user = $this->user($request);
        $filters = $request->validate([
            'direction' => ['nullable', Rule::in(['incoming', 'outgoing'])],
            'type' => ['nullable', Rule::in(array_keys($this->types()))],
            'status' => ['nullable', Rule::in(array_column(InvitationDecisionStatusEnum::cases(), 'value'))],
            'limit' => ['nullable', 'integer', 'between:1,50'],
        ]);
        $query = $this->supported();
        if (($filters['direction'] ?? 'incoming') === 'outgoing') {
            $query->whereIn('created_by_user_id', $user->identityIds());
        } else {
            $this->incoming($query, $user);
        }
        if (! empty($filters['type'])) {
            $query->where('purpose', $filters['type']);
        }
        $this->filterStatus($query, $filters['status'] ?? null);
        $page = $query->latest('id')->cursorPaginate($filters['limit'] ?? 20)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (AccountInvitation $record) => $this->apiData($record, $user))->values(),
            'meta' => ['has_more' => $page->hasMorePages(), 'next_cursor' => $page->nextCursor()?->encode()],
            'links' => ['next' => $page->nextPageUrl()],
        ])->withHeaders(self::HEADERS);
    }

    public function apiShow(Request $request, string $invitation): \Illuminate\Http\JsonResponse
    {
        $this->assertApi();
        $user = $this->user($request);
        $record = $this->visible($user)->where('public_id', $invitation)->firstOrFail();

        return response()->json(['data' => $this->apiData($record, $user)])->withHeaders(self::HEADERS);
    }

    private function assertApi(): void
    {
        abort_unless(config('features.invitations.mobile_api'), 404);
    }

    private function apiData(AccountInvitation $record, User $user): array
    {
        $incoming = $this->isIncoming($record, $user);
        $preview = $record->isEventParticipation() ? $this->participation->preview($record, $user) : null;
        $costTerms = $preview !== null && $record->canManageLink() && ! $record->isExpired()
            ? $this->participation->participationTerms($preview) : null;
        $reconfirmation = $record->isEventParticipation() ? $this->participation->reconfirmation($record, $user) : null;
        return [
            'id' => $record->public_id,
            'purpose' => $record->purpose,
            'direction' => $incoming ? 'incoming' : 'outgoing',
            'decision_status' => $record->decisionStatus()->value,
            'interaction_status' => $record->interactionStatus()->value,
            'status_label' => $record->invitationStatusLabel(),
            'created_at' => $record->created_at?->toIso8601String(),
            'expires_at' => $record->expires_at?->toIso8601String(),
            'requires_friend_acknowledgement' => $record->isPersonalFriend(),
            'requires_trust_acknowledgement' => ($record->isEventAttendance() || $record->isEventParticipation())
                && (bool) config('features.invitations.event_trust_recording'),
            'participation_cost_terms' => $costTerms,
            'game_participation_result' => $this->participation->gameResult($record, $user),
            'participation_reconfirmation' => $reconfirmation,
            'web_url' => route('account.invitations.show', $record->public_id),
        ];
    }

    /** Called only with the identity already authenticated by Telegram initData. */
    public function miniAppDestination(User $user, string $invitation): ?string
    {
        if (! config('features.invitations.mini_app') || $user->isBlocked()
            || $user->trashed() || $user->isAnonymized()) {
            return null;
        }
        $record = $this->visible($user->canonical())->where('public_id', $invitation)->first();

        return $record === null ? null : route('account.invitations.show', $record->public_id, false);
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $types = $this->types() + $this->groups->types();
        $filters = $request->validate([
            'direction' => ['nullable', Rule::in(['incoming', 'outgoing'])],
            'friend_query' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys($types))],
            'status' => ['nullable', Rule::in(array_column(InvitationDecisionStatusEnum::cases(), 'value'))],
        ]);
        $direction = $filters['direction'] ?? 'incoming';
        $query = $this->supported();
        if ($direction === 'outgoing') {
            $query->whereIn('created_by_user_id', $user->identityIds());
        } else {
            $this->incoming($query, $user);
        }
        // Available context choices reflect both directions, not just the
        // currently selected tab or status filter.
        $visibleTypes = $this->visible($user)->distinct()->pluck('purpose')->all();
        $types = array_intersect_key($types, array_flip($visibleTypes)) + $this->groups->visibleTypes($user);
        if (! empty($filters['type'])) {
            $query->where('purpose', $filters['type']);
        }
        $this->filterStatus($query, $filters['status'] ?? null);
        $records = $query->latest('id')->paginate(20)->withQueryString();
        $events = $this->publicEvents($records->getCollection()->where('scope_type', 'event')->pluck('scope_id')->all());
        $sections = $this->activeSections($records->getCollection()->where('scope_type', 'section')->pluck('scope_id')->all());
        $groupRecords = $this->groups->page($user, $direction, $filters['type'] ?? null, $filters['status'] ?? null);
        $teamIds = $groupRecords->getCollection()->filter(fn ($row) => $row->scope_type->value === 'team')->pluck('scope_id')->all();
        $groupTeams = \App\Modules\Team\Domain\Models\Team::query()->whereIn('id', $teamIds)->get(['id', 'alias'])->keyBy('id');

        $friendQuery = trim((string) ($filters['friend_query'] ?? ''));
        $friendCandidates = collect();
        if ($this->friends->enabled() && mb_strlen($friendQuery) >= 2 && $user->isConfirmed()) {
            $friendCandidates = app(\App\Modules\Identity\Application\Services\SearchDiscoverableUsers::class)
                ->handle($user, $friendQuery, requiredAccess: \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
                    requiredStatus: \App\Modules\Identity\Domain\Enums\UserStatusEnum::CONFIRMED)
                ->filter(fn (User $target) => $this->friends->canInvite($user, $target))->values();
        }
        $peerLabels = $records->getCollection()->filter(fn ($row) => $row->isPersonalFriend())
            ->mapWithKeys(fn ($row) => [$row->id => $this->friends->peerLabel($row, $user)]);

        return ThemeResolver::page('account.invitations', [
            'friendEnabled' => $this->friends->enabled(), 'friendQuery' => $friendQuery,
            'friendCandidates' => $friendCandidates, 'peerLabels' => $peerLabels,
            'invitationPeers' => $records->getCollection()->mapWithKeys(fn ($row) => [$row->id => app(\App\Modules\Invitation\Application\Services\InvitationPeerPresentation::class)->describe($row, $user, $direction === 'incoming')]),
            'records' => $records, 'groupRecords' => $groupRecords, 'groupTeams' => $groupTeams, 'types' => $types, 'events' => $events, 'sections' => $sections,
            'direction' => $direction, 'filters' => $filters, 'selected' => null,
            'statuses' => InvitationDecisionStatusEnum::cases(),
        ])->withHeaders(self::HEADERS);
    }

    public function show(Request $request, string $invitation): Response
    {
        $user = $this->user($request);
        $record = $this->visible($user)->where('public_id', $invitation)->firstOrFail();
        $incoming = $this->isIncoming($record, $user);
        if ($request->boolean('detail_fragment')) {
            abort_unless(!$incoming && $record->isEventParticipation(), 404);
        }
        if ($incoming && ($record->isEventParticipation() || $record->isSectionTrainee() || $record->isPersonalFriend() || $record->isExternalRentalEventLink()) && $record->canManageLink()) {
            $this->lifecycle->seen($record);
            $record->refresh();
        }
        $event = $record->scope_type === 'event' ? $this->publicEvents([(int) $record->scope_id])->get($record->scope_id) : null;
        $preview = $record->isEventParticipation() ? $this->participation->preview($record, $user) : null;
        $event = $preview ?? $event;
        $costTerms = $preview !== null && $record->canManageLink() && ! $record->isExpired()
            ? $this->participation->participationTerms($preview) : null;
        $reconfirmation = $record->isEventParticipation() ? $this->participation->reconfirmation($record, $user) : null;
        $section = $record->isSectionTrainee() ? $this->activeSections([(int) $record->scope_id])->get($record->scope_id) : null;
        $this->conversation->markRead($record, $user);
        $telegramLink = null;
        $bot = ltrim(trim((string) config('telegram.bot_username')), '@');
        if (! $incoming && $record->isEventParticipation() && $record->recipient_user_id !== null
            && $preview !== null && $record->canManageLink() && ! $record->isExpired()
            && config('features.invitations.mini_app') && preg_match('/^[A-Za-z0-9_]{5,32}$/D', $bot)) {
            // The UUID is a locator, not a bearer grant. The recipient still
            // has to authenticate to the addressed portal identity.
            $telegramLink = 'https://t.me/'.$bot.'?startapp=invitation_'.$record->public_id;
        }

        $detail = [
            'selected' => $record, 'incoming' => $incoming, 'event' => $event, 'section' => $section,
            'eventInvitationLanding' => $incoming && $record->isEventParticipation() && $preview !== null,
            'showInvitationSuccess' => $request->session()->get('event_invitation_success') === $record->public_id,
            'canInviteFriend' => $incoming && $record->isEventParticipation() && $record->status === 'completed'
                && $preview !== null && $this->participation->canInviteFriend($preview, $user),
            'participationCostTerms' => $costTerms,
            'landingCostTerms' => $preview !== null ? $this->participation->participationTerms($preview) : null,
            'telegramLink' => $telegramLink,
            'participationReconfirmation' => $reconfirmation,
            'gameParticipationResult' => $this->participation->gameResult($record, $user),
            'standaloneAdmission' => $preview !== null && $this->participation->standaloneGame($preview) !== null,
            'peerLabel' => $record->isPersonalFriend() ? $this->friends->peerLabel($record, $user) : null,
            'invitationPeer' => app(\App\Modules\Invitation\Application\Services\InvitationPeerPresentation::class)->describe($record, $user, $incoming),
            'types' => $this->types(),
            'rentalLinkContext' => $record->isExternalRentalEventLink() ? $this->rentalLinks->context($record, $user) : null,
            'trustRecording' => ! $record->isExternalRentalEventLink() && ! $record->isSectionTrainee() && ! $record->isPersonalFriend() && (bool) config('features.invitations.event_trust_recording'),
            'ready' => $user->isConfirmed(),
            'dialogVisible' => $this->conversation->canRead($record, $user),
            'dialogWritable' => $this->conversation->canSend($record, $user),
            'dialogMessages' => $this->conversation->messages($record, $user),
            'dialogViewerIds' => $user->identityIds(),
        ];
        if ($request->boolean('detail_fragment')) {
            return response()->view('account.partials.invitation-detail', $detail)->withHeaders(self::HEADERS);
        }

        return ThemeResolver::page('account.invitations', $detail)->withHeaders(self::HEADERS);
    }

    public function sendMessage(Request $request, string $invitation): RedirectResponse
    {
        $user = $this->user($request);
        $record = $this->visible($user)->where('public_id', $invitation)->firstOrFail();
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $this->conversation->send($record, $user, $data['body']);
        $this->conversation->markRead($record, $user);

        return redirect()->route('account.invitations.show', $record->public_id)->withHeaders(self::HEADERS);
    }

    public function issueFriend(Request $request, \App\Modules\Identity\Application\Services\SearchDiscoverableUsers $search): RedirectResponse
    {
        abort_unless($this->friends->enabled(), 404);
        $user = $this->user($request);
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);
        $target = $search->findVisibleById($user, (int) $data['user_id'],
            \App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum::GROUP_INVITATIONS,
            \App\Modules\Identity\Domain\Enums\UserStatusEnum::CONFIRMED);
        abort_unless($target !== null, 403);
        $record = $this->friends->issue($user, $target);

        return redirect()->route('account.invitations.show', $record->public_id)
            ->with('status', 'Приглашение в друзья отправлено.')->withHeaders(self::HEADERS);
    }

    public function respond(Request $request, string $invitation): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($request->routeIs('api.v1.me.invitations.respond')) {
            $this->assertApi();
        }
        $user = $this->user($request);
        $record = $this->visible($user)->where('public_id', $invitation)->firstOrFail();
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'decline', 'interested', 'revoke', 'reconfirm', 'decline_reconfirmation'])]]);
        $decision = $data['decision'];
        if (in_array($decision, ['reconfirm', 'decline_reconfirmation'], true)) {
            abort_unless($record->isEventParticipation() && $this->isIncoming($record, $user), 403);
            $confirmation = $request->validate([
                'confirmation_version' => ['required', 'integer', 'min:1'],
                'cost_terms_version' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
                'cost_acknowledged' => ['nullable', 'boolean'],
            ]);
            $this->participation->reconfirm($record, $user, (int) $confirmation['confirmation_version'],
                $request->boolean('cost_acknowledged') ? ($confirmation['cost_terms_version'] ?? null) : null, $decision === 'reconfirm');
        } elseif ($record->isExternalRentalEventLink()) {
            $choice = $request->validate(['rental_choice' => ['nullable', 'regex:/^[a-f0-9-]{36}:[1-9][0-9]*$/i']]);
            [$key, $version] = isset($choice['rental_choice']) ? explode(':', $choice['rental_choice'], 2) : [null, null];
            $this->rentalLinks->respond($record, $user, $decision, $key, $version === null ? null : (int) $version);
        } elseif ($decision === 'revoke') {
            abort_unless($user->isSameIdentity((int) $record->created_by_user_id), 403);
            if ($record->isEventParticipation()) {
                $this->participation->revoke($record, $user);
            } elseif ($record->isSectionTrainee()) {
                $this->sectionTrainees->revoke($record, $user);
            } elseif ($record->isPersonalFriend()) {
                $this->friends->revoke($record, $user);
            } else {
                $this->attendance->revoke($record, $user);
            }
        } else {
            abort_unless($this->isIncoming($record, $user), 403);
            if ($decision === 'accept' && $record->isPersonalFriend() && $record->status !== 'completed') {
                $request->validate(['friend_acknowledged' => ['accepted']]);
            }
            if ($decision === 'accept' && ! $record->isSectionTrainee() && ! $record->isPersonalFriend() && config('features.invitations.event_trust_recording')
                && $record->status !== 'completed') {
                $request->validate(['trust_acknowledged' => ['accepted']]);
            }
            if ($record->isEventParticipation()) {
                $cost = $decision === 'accept' ? $request->validate([
                    'cost_terms_version' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
                    'cost_acknowledged' => ['nullable', 'boolean'],
                ]) : [];
                match ($decision) {
                    'accept' => $this->participation->accept($record, $user, $request->boolean('trust_acknowledged'),
                        $request->boolean('cost_acknowledged') ? ($cost['cost_terms_version'] ?? null) : null),
                    'decline' => $this->participation->decline($record, $user, $request->validate(['decline_reason' => ['nullable', 'string', 'max:300']])['decline_reason'] ?? null),
                    'interested' => $this->participation->interested($record, $user),
                };
            } elseif ($record->isSectionTrainee()) {
                $this->sectionTrainees->respond($record, $user, $decision);
            } elseif ($record->isPersonalFriend()) {
                $this->friends->respond($record, $user, $decision);
            } else {
                // A completed unassigned attendance link is only a receipt
                // here. Pending addressed attendance may be accepted by its
                // explicit authenticated recipient, not a bearer/guest.
                abort_unless($decision === 'accept' && $record->recipient_user_id !== null, 409);
                $this->attendance->accept($record, $user, $request->boolean('trust_acknowledged'));
            }
        }

        if ($request->routeIs('api.v1.me.invitations.respond')) {
            return response()->json(['data' => $this->apiData($record->refresh(), $user)])->withHeaders(self::HEADERS);
        }

        if ($request->expectsJson() && $decision === 'revoke' && $record->isEventParticipation()) {
            return response()->json(['status' => $record->refresh()->status])->withHeaders(self::HEADERS);
        }

        if ($decision === 'accept' && $record->isEventParticipation() && $record->refresh()->status === 'completed') {
            $request->session()->flash('event_invitation_success', $record->public_id);
        }

        return redirect()->route('account.invitations.show', $record->public_id)
            ->with('status', match ($decision) {
                'accept' => 'Приглашение принято.',
                'reconfirm' => 'Участие повторно подтверждено.',
                'decline_reconfirmation' => 'Отказ от участия сохранён.',
                'decline' => 'Приглашение отклонено.',
                'interested' => 'Ваш интерес отмечен.',
                'revoke' => 'Приглашение отозвано.',
            })->withHeaders(self::HEADERS);
    }

    /** Bearer entry never exposes event or recipient data, and never accepts. */
    public function entry(Request $request, string $token): RedirectResponse
    {
        $record = $this->participation->findByToken($token);
        $user = $request->user()?->canonical();
        if ($record->recipient_user_id === null || $user === null || ! $user->isSameIdentity((int) $record->recipient_user_id)) {
            return app(EventParticipationLinkController::class)->entry($request, $token);
        }

        return redirect()->route('account.invitations.show', $record->public_id)->withHeaders(self::HEADERS);
    }

    private function user(Request $request): User
    {
        abort_unless($this->types() !== [] || $this->groups->types() !== [], 404);
        $user = $request->user()?->canonical();
        abort_unless($user !== null && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized(), 403);

        return $user;
    }

    private function types(): array
    {
        return array_filter([
            'external_rental_event_link' => $this->rentalLinks->enabled() ? 'Связь аренды и мероприятия' : null,
            'event_participation' => config('features.invitations.event_participation') ? 'Мероприятия' : null,
            'event_attendance' => config('features.invitations.event_attendance') ? 'Фактическое участие' : null,
            'group_membership' => $this->sectionTrainees->enabled() ? 'Секции — занимающиеся' : null,
            'personal_connection' => $this->friends->enabled() ? 'Друзья' : null,
        ]);
    }

    private function supported(): Builder
    {
        return AccountInvitation::query()->where('category', 'user')
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $q) => $q->where('scope_type', 'event')
                    ->whereIn('purpose', array_intersect(['event_participation', 'event_attendance', 'external_rental_event_link'], array_keys($this->types())))->where('scope_id', '>', 0));
                if ($this->sectionTrainees->enabled()) {
                    $query->orWhere(fn (Builder $q) => $q->sectionTrainee());
                }
                if ($this->friends->enabled()) {
                    $query->orWhere(fn (Builder $q) => $q->personalFriend());
                }
            })
            ->whereNull('role')->whereNull('granted_membership_id')->whereNull('contact_type')->whereNull('contact_value')
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $q) => $q->where('recipient_mode', 'canonical_user')->whereNotNull('recipient_user_id'))
                    ->orWhere(fn (Builder $q) => $q->whereIn('purpose', ['event_attendance', 'event_participation'])
                        ->where('recipient_mode', 'single_use_link')->whereNull('recipient_user_id'));
            });
    }

    private function incoming(Builder $query, User $user): void
    {
        $ids = $user->identityIds();
        $query->where(fn (Builder $q) => $q->whereIn('recipient_user_id', $ids)
            ->orWhere(fn (Builder $receipt) => $receipt->where('status', 'completed')->whereIn('accepted_user_id', $ids)));
    }

    private function visible(User $user): Builder
    {
        return $this->supported()->where(function (Builder $query) use ($user): void {
            $query->whereIn('created_by_user_id', $user->identityIds())
                ->orWhere(fn (Builder $q) => $this->incoming($q, $user));
        });
    }

    private function isIncoming(AccountInvitation $record, User $user): bool
    {
        return ($record->recipient_user_id !== null && $user->isSameIdentity((int) $record->recipient_user_id))
            || ($record->status === 'completed' && $record->accepted_user_id !== null
                && $user->isSameIdentity((int) $record->accepted_user_id));
    }

    private function filterStatus(Builder $query, ?string $status): void
    {
        match ($status) {
            'accepted' => $query->whereNotNull('accepted_user_id'),
            'declined', 'revoked' => $query->whereNull('accepted_user_id')->where('status', $status),
            'expired' => $query->whereNull('accepted_user_id')->where('status', 'pending')->where('expires_at', '<=', now()),
            'pending' => $query->whereNull('accepted_user_id')->where('status', 'pending')->unexpired(),
            default => null,
        };
    }

    private function activeSections(array $ids): \Illuminate\Support\Collection
    {
        return \App\Modules\SportsSection\Domain\Models\SportsSection::query()
            ->whereIn('id', $ids)->where('status', 'active')->get(['id', 'name'])->keyBy('id');
    }

    private function publicEvents(array $ids): \Illuminate\Support\Collection
    {
        // Invitation provenance alone does not grant access to a private event.
        return Event::query()->whereIn('id', $ids)->where('visibility', EventVisibilityEnum::PUBLIC->value)
            ->whereIn('status', ['published', 'completed'])->get(['id', 'alias', 'title', 'starts_at', 'ends_at', 'status', 'closed_at', 'venue_id', 'venue_court_id'])->keyBy('id');
    }
}
