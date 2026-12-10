<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Services\PublicUserProfileService;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Application\Services\DirectMessageRecipientAccess;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;

final class ParticipantCatalogController
{
    public function __invoke(Request $request, PublicUserProfileService $profiles): Response|\Illuminate\Http\JsonResponse
    {
        $presetRoleValue = (string) ($request->route('participant_role') ?? '');
        $presetRole = $presetRoleValue !== '' ? UserParticipationRoleEnum::tryFrom($presetRoleValue) : null;

        $requestedRoleValue = $presetRole?->value ?? trim((string) $request->query('role', ''));
        $role = $requestedRoleValue !== '' ? UserParticipationRoleEnum::tryFrom($requestedRoleValue) : null;
        $search = trim((string) $request->query('q', ''));

        $personalTagFilter = \App\Modules\PersonalNotes\Presentation\Http\PersonalCatalogFilter::fromRequest($request);
        $candidates = User::query()
            ->when($personalTagFilter->active(), fn ($query) => $query->whereIn('users.id', $personalTagFilter->entityIds('user')))
            ->whereNull('canonical_user_id')
            ->where('status', UserStatusEnum::CONFIRMED->value)
            ->when($role !== null, fn ($query) => $query->whereHas(
                'participationRoles',
                fn ($roleQuery) => $roleQuery->where('role', $role->value),
            ))
            ->with([
                'profile.activeAvatar',
                'telegramAccount',
                'vkAccount',
                'participationRoles',
            ])
            ->get();

        $viewer = $request->user()?->canonical();
        $personalSearchIds = $personalTagFilter->searchEntityIds('user', $search);
        $personalMatches = $personalSearchIds === null ? [] : array_fill_keys($personalSearchIds->pluck('personal_notes.entity_id')->all(), true);
        $items = $candidates
            ->map(fn (User $user) => $profiles->catalogEntry($user, $viewer, $role))
            ->filter()
            ->when($personalTagFilter->active(), fn ($items) => $items->filter(fn ($item) => filled($item['url'])))
            ->when($search !== '', function ($items) use ($search, $personalMatches) {
                $needle = mb_strtolower($search);

                return $items->filter(function (array $item) use ($needle, $personalMatches): bool {
                    $haystack = mb_strtolower(trim($item['name'].' '.($item['nickname'] ?? '')));

                    return str_contains($haystack, $needle)
                        || (filled($item['url']) && isset($personalMatches[$item['id']]));
                });
            })
            ->map(function (array $item) use ($viewer): array {
                $item['is_own'] = $viewer !== null && (int) $viewer->id === (int) $item['id'];

                return $item;
            })
            ->sort(function (array $left, array $right): int {
                if ($left['is_own'] !== $right['is_own']) {
                    return $left['is_own'] ? -1 : 1;
                }

                return strnatcasecmp($left['name'], $right['name']);
            })
            ->values();

        if (\App\Presentation\Http\CatalogPreviewCount::requested($request)) {
            return \App\Presentation\Http\CatalogPreviewCount::response($items->count());
        }

        $page = max(1, $request->integer('page', 1));
        $perPage = 18;
        $visibleCandidates = $candidates->keyBy('id');
        $messageAccess = app(DirectMessageRecipientAccess::class);
        $blocks = app(DirectMessageBlockService::class);
        $visibleItems = $items->forPage($page, $perPage)->values()->map(function (array $item) use ($visibleCandidates, $profiles, $viewer, $messageAccess, $blocks): array {
            $subject = $visibleCandidates->get($item['id']);
            $item['details'] = $subject && $item['url'] ? $profiles->catalogDetails($subject, $viewer) : [];
            $item['message_recipient_id'] = $subject && $item['url'] && $messageAccess->canSend($subject, $viewer, $blocks) ? $subject->id : null;

            return $item;
        });
        $participants = new LengthAwarePaginator(
            $visibleItems,
            $items->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return $personalTagFilter->protect(ThemeResolver::page('participants.index', [
            'personalTagFilter' => $personalTagFilter,
            'participants' => $participants,
            'filters' => [
                'q' => $search,
                'role' => $role?->value,
            ],
            'roleOptions' => UserParticipationRoleEnum::cases(),
            'presetRole' => $presetRole,
        ])->header('Cache-Control', 'private, no-store'));
    }
}
