<?php

namespace App\Modules\Notification\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationSourceEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Notification\Domain\Models\UserNotification;

final class IdentityMergeNotifications
{
    public function __construct(private readonly CreateUserNotificationHandler $notifications) {}

    /** @param list<int> $sourceIds */
    public function complete(User $primary, User $source, array $sourceIds, UserDuplicate $candidate): void
    {
        // Registration messages are historical after consolidation, not new tasks
        // for the main account. Preserve the records and all other unread notices.
        UserNotification::query()->whereIn('user_id', $sourceIds)
            ->where('status', UserNotificationStatusEnum::NEW)
            ->where('payload->source', UserNotificationSourceEnum::IDENTITY_REGISTRATION->value)
            ->update(['status' => UserNotificationStatusEnum::READ, 'read_at' => now()]);

        $name = $source->nickname ?: $source->username;
        $label = $name ? '@'.ltrim($name, '@') : '#'.$source->id;
        $this->notifications->handle(new CreateUserNotificationDTO(
            userId: (int) $primary->id,
            type: UserNotificationTypeEnum::SYSTEM,
            title: 'Аккаунты объединены',
            body: 'Аккаунт '.$label.' успешно присоединён к твоему аккаунту. Подтверждённые контакты и привязки сохранены.',
            actionUrl: route('account', [], false),
            actionText: 'В личный кабинет',
            payload: [
                'source' => UserNotificationSourceEnum::IDENTITY_MERGED->value,
                'candidate_id' => (int) $candidate->id,
                'source_user_id' => (int) $source->id,
            ],
        ), deferEventUntilCommit: true);
    }
}
