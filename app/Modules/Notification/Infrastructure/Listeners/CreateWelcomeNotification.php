<?php

namespace App\Modules\Notification\Infrastructure\Listeners;

use App\Modules\Identity\Domain\Events\UserFirstLogin;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationSourceEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class CreateWelcomeNotification implements ShouldQueue
{
    use Queueable;

    /* public function withDelay(UserFirstLogin $event): int
    {
        return 10;
    } */

    public function __construct(
        private readonly CreateUserNotificationHandler $createUserNotification,
    ) {}

    public function handle(UserFirstLogin $event): void
    {
        DB::transaction(function () use ($event): void {
            $owner = User::query()->whereKey($event->userId)->lockForUpdate()->first();
            if (! $owner || $owner->isIdentityAuthenticationRevoked() || $owner->canonical_user_id !== null) {
                return;
            }

            $this->createUserNotification->handle(new CreateUserNotificationDTO(
                userId: $event->userId,
                type: UserNotificationTypeEnum::SYSTEM,
                title: 'Добро пожаловать в MSKBA',
                body: 'Аккаунт создан. Теперь для полноценной работы вам необходимо подтвердить аккаунт',
                actionUrl: route('faq.welcome', [], false),
                actionText: 'Подробнее о первых шагах',
                payload: [
                    'source' => UserNotificationSourceEnum::IDENTITY_REGISTRATION->value,
                ],
            ), deferEventUntilCommit: true);
        });
    }
}
