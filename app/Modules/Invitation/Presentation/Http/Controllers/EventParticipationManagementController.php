<?php

namespace App\Modules\Invitation\Presentation\Http\Controllers;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\SearchDiscoverableUsers;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Application\Services\EventParticipationInvitationService;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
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
        [$record, $issuer] = $this->context($request, $event);
        $data = $request->validate(['query' => ['nullable', 'string', 'max:100']]);
        $query = trim((string) ($data['query'] ?? ''));
        $excluded = array_merge($participants->confirmedIdentityIds($record),
            AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
                ->where('status', 'pending')->where('expires_at', '>', now())
                ->pluck('recipient_user_id')->map(fn ($id): int => (int) $id)->all());
        $candidates = mb_strlen($query) >= 2
            ? $search->handle($issuer, $query, $excluded, 15, UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED)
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
        if ($request->expectsJson()) {
            return response()->json(['candidates' => $candidates->map(fn (User $candidate): array => [
                'id' => $candidate->id,
                'name' => $candidate->nickname ?: $candidate->username ?: 'Пользователь №'.$candidate->id,
            ])->values()])->withHeaders(self::HEADERS);
        }
        $records = AccountInvitation::query()->eventParticipation()->where('scope_id', $record->id)
            ->whereIn('created_by_user_id', $issuer->identityIds())->latest('id')->paginate(20)->withQueryString();

        return response()->view('invitations.event-participation-management', [
            'event' => $record, 'query' => $query, 'candidates' => $candidates, 'records' => $records,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request, string $event, SearchDiscoverableUsers $search): RedirectResponse
    {
        [$record, $issuer] = $this->context($request, $event);
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1'], 'days' => ['required', 'integer', 'between:1,30']]);
        $recipient = $search->findVisibleById($issuer, (int) $data['user_id'],
            UserPrivacySettingTypeEnum::GROUP_INVITATIONS, UserStatusEnum::CONFIRMED);
        abort_unless($recipient !== null, 403);
        [$invitation] = $this->invitations->issue($record, $issuer, $recipient, (int) $data['days']);

        return redirect()->route('account.invitations.show', $invitation->public_id)
            ->with('status', 'Приглашение отправлено. Получатель увидит его в личном кабинете.')
            ->withHeaders(self::HEADERS);
    }

    private function context(Request $request, string $event): array
    {
        abort_unless(config('features.invitations.event_participation'), 404);
        $record = Event::query()->whereRouteIdentifier($event)->firstOrFail();
        $issuer = $request->user()?->canonical();
        abort_unless($issuer !== null && $this->invitations->canIssue($record, $issuer), 403);

        return [$record, $issuer];
    }
}
