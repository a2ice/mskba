<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Application\Services\PublicUserProfileService;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum;
use App\Modules\Identity\Application\Services\UserTrustConnectionLifecycle;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;

final class InvitationPeerPresentation
{
    public function __construct(private readonly PublicUserProfileService $profiles, private readonly UserTrustConnectionLifecycle $trust, private readonly UserPrivacyAccessService $privacy) {}

    public function describe(AccountInvitation $record, User $viewer, bool $incoming): array
    {
        $id = $incoming ? $record->created_by_user_id : ($record->recipient_user_id ?? $record->accepted_user_id);
        $fallback = ['name' => $id === null && !$incoming ? 'Получатель ещё не определён' : 'Пользователь недоступен',
            'nickname' => null, 'avatar_url' => null, 'url' => null];
        $peer = $id === null ? null : User::query()->find($id)?->canonical();
        if (!$peer || $peer->isAnonymized() || $viewer->isSameIdentity($peer)) return $fallback;
        $pair = $this->trust->inspect($viewer, $peer);
        if (!$pair || $pair->hasBlock) return $fallback;

        return $this->profiles->catalogEntry($peer, $viewer) ?? (
            $peer->isConfirmed() && !$peer->isBlocked()
                && $this->privacy->allows($peer, $viewer, UserPrivacySettingTypeEnum::DISCOVERABILITY)
                ? array_replace($fallback, ['name' => $peer->nickname ?: $peer->username ?: 'Пользователь'], $this->profiles->avatarProjection($peer, $viewer))
                : $fallback
        );
    }
}
