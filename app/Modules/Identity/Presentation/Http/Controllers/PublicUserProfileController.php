<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Services\PublicUserProfileService;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\DirectMessageBlockService;
use App\Modules\Notification\Application\Services\DirectMessageRecipientAccess;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PublicUserProfileController
{
    public function show(Request $request, string $user, PublicUserProfileService $profiles)
    {
        $role = $request->route('role');
        $requestedIdentifier = $user;
        $user = $this->resolve($user, (bool) $request->route('by_id'));
        $canonical = $user->canonical();
        abort_if($user->isBlocked() || $canonical->isBlocked() || $canonical->trashed(), 404);
        $data = $profiles->page($canonical, $request->user(), $role);
        $roleOnly = $data['role_only'] ?? false;
        $canonicalUrl = $roleOnly
            ? route('users.id.role', ['user' => $canonical->id, 'role' => $role])
            : $profiles->url($canonical, $role);
        $canonicalIdentifier = $roleOnly ? null : ($canonical->nickname ?: $canonical->username);
        if (
            $canonical->id !== $user->id
            || ($roleOnly && ! $request->route('by_id'))
            || ($request->route('by_id') && $canonicalIdentifier)
            || (! $request->route('by_id') && $canonicalIdentifier && strcasecmp($requestedIdentifier, $canonicalIdentifier) !== 0)
        ) {
            // Viewer-dependent privacy redirects must not be cached permanently.
            return $roleOnly
                ? redirect($canonicalUrl, 302)->header('Cache-Control', 'private, no-store')
                : redirect($canonicalUrl, 301);
        }

        $viewer = $request->user()?->canonical();
        $isOwnProfile = $viewer !== null && (int) $viewer->id === (int) $canonical->id;

        $selectedRole = collect($data['roles'])->firstWhere('value', $data['role']);
        $roleNames = collect($data['roles'])->pluck('name')->filter()->implode(', ');
        $metaTitle = $selectedRole
            ? $data['name'].' — '.$selectedRole['name'].' · MSKBA'
            : $data['name'].' · MSKBA';
        $metaDescription = $selectedRole
            ? $data['name'].' — '.$selectedRole['name'].' в MSKBA. '.$selectedRole['description']
            : $data['name'].' — участник баскетбольного сообщества MSKBA'
                .($roleNames !== '' ? '. Публичные роли: '.$roleNames.'.' : '.');

        return ThemeResolver::page('users.show', [
            'publicProfile' => $data,
            'publicProfileNoteId' => (int) $canonical->id,
            'isOwnProfile' => $isOwnProfile,
            'publicProfileMessageRecipientId' => app(DirectMessageRecipientAccess::class)
                ->canSend($canonical, $viewer, app(DirectMessageBlockService::class)) ? $canonical->id : null,
            'publicProfileEditUrl' => $isOwnProfile
                ? ($data['role'] !== null
                    ? route('account.participation-role', ['role' => $data['role']])
                    : route('account.profile'))
                : ($request->user()?->can('access-admin-panel') && $request->user()?->can('manage-users-as-superadmin')
                    ? route('admin.users.edit', $canonical->id)
                    : null),
            'metaTitle' => $metaTitle,
            'metaDescription' => Str::limit(trim($metaDescription), 300, '…'),
            'canonicalUrl' => $canonicalUrl,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $user, PublicUserProfileService $profiles)
    {
        $user = $this->resolve($user, (bool) $request->route('by_id'));
        abort_if($user->isBlocked(), 404);

        $data = $request->query('details') === 'participant'
            ? $profiles->participantPreview($user, $request->user())
            : $profiles->preview($user, $request->user());

        return response()->json(['user' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function resolve(string $identifier, bool $byId): User
    {
        if ($byId) {
            return User::query()->findOrFail($identifier);
        }

        $normalized = strtolower($identifier);

        return User::query()->whereRaw('LOWER(nickname) = ?', [$normalized])->first()
            ?? User::query()->whereRaw('LOWER(username) = ?', [$normalized])->firstOrFail();
    }
}
