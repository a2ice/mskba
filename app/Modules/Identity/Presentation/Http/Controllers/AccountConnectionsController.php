<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Services\RecordedTrustDirectory;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Domain\Models\User;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

final class AccountConnectionsController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly RecordedTrustDirectory $directory,
        private readonly UserTrustConnectionLifecycle $trust,
        private readonly UserPrivacyAccessService $privacy,
    ) {}

    public function index(Request $request): Response
    {
        $owner = $this->owner($request);
        $peers = $this->directory->peers($owner)->orderBy('id')->paginate(20);
        $peers->through(function (User $peer) use ($owner): array {
            // A trust record does not override discoverability or profile
            // consent. A hidden label is still removable by its owner.
            $visible = $this->privacy->allows($peer, $owner, UserPrivacySettingTypeEnum::DISCOVERABILITY);
            $facts = $this->trust->inspect($owner, $peer);
            $reverse = $this->trust->inspect($peer, $owner);
            $available = $facts !== null && $facts->hasRecordedConnection
                && ! $facts->hasRemoval && ! $facts->hasBlock;

            return [
                'id' => $peer->id,
                'label' => $visible && $available ? ($peer->nickname ?: $peer->username) : 'Пользователь недоступен',
                'mutual' => $visible && $available && $reverse !== null && $reverse->hasRecordedConnection
                    && ! $reverse->hasRemoval && ! $reverse->hasBlock,
                'removable' => $available,
            ];
        });

        return ThemeResolver::page('account.connections', [
            'peers' => $peers,
            'friendsEnabled' => (bool) config('features.invitations.personal_friends'),
        ])->withHeaders(self::HEADERS);
    }

    public function remove(Request $request, int $peer): RedirectResponse
    {
        $owner = $this->owner($request);
        $target = User::query()->findOrFail($peer)->canonical();
        // Authorize by an existing recorded edge, never by a supplied
        // arbitrary user ID. Recheck under the lifecycle's identity locks.
        abort_unless($this->directory->peers($owner)->whereKey($target->id)->exists(), 404);
        try {
            $this->trust->remove($owner, $target);
        } catch (InvalidArgumentException $exception) {
            abort(409, 'Доверенная связь недоступна для изменения.');
        }

        return redirect()->route('account.connections')->with('status', 'Доверенная связь удалена.')
            ->withHeaders(self::HEADERS);
    }

    private function owner(Request $request): User
    {
        abort_unless(config('features.invitations.connections_workspace'), 404);
        $owner = $request->user()?->canonical();
        abort_unless($owner !== null && $owner->isConfirmed() && ! $owner->trashed()
            && ! $owner->isBlocked() && ! $owner->isAnonymized(), 403);

        return $owner;
    }
}
