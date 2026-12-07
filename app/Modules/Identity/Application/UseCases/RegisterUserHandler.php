<?php

namespace App\Modules\Identity\Application\UseCases;

use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\DTO\ProfileDTO;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Domain\Enums\Participation\PlayerPositionEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleAssignerEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleEnum;
use App\Modules\Identity\Domain\Enums\UserParticipationRoleStatusEnum;
use App\Modules\Identity\Domain\Enums\UserRegistrationChannelEnum;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Events\UserRegistered;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserConsent;
use Illuminate\Support\Facades\DB;

final class RegisterUserHandler
{
    public function __construct(
        private readonly CreateUserAccountHandler $createUserAccount,
        private readonly UserDuplicateDetector $duplicateDetector,
    ) {}

    public function handle(
        string $username,
        ?string $password,
        ?UserParticipationRoleEnum $participantRole = null,
        ?ProfileDTO $profile = null,
        ?PrivacyConsentDTO $privacyConsent = null,
        array $playerData = [],
        UserRegistrationChannelEnum $registrationChannel = UserRegistrationChannelEnum::SITE_FULL_REGISTRATION,
    ): User {
        $user = DB::transaction(function () use ($username, $password, $participantRole, $profile, $privacyConsent, $playerData, $registrationChannel): User {
            $user = $this->createUserAccount->handle(
                username: $username,
                password: $password,
                registrationChannel: $registrationChannel,
                systemRole: UserSystemRoleEnum::USER,
                status: UserStatusEnum::UNCONFIRMED,
                isTemporaryPassword: false,
                profile: $profile,
            );

            $user->forceFill([
                'personal_data_distribution_required_at' => now(),
            ])->save();

            if ($participantRole !== null) {
                $user->participationRoles()->create([
                    'role' => $participantRole,
                    'status' => UserParticipationRoleStatusEnum::ACTIVE,
                    'assigned_at' => now(),
                    'assigned_by' => $user->id,
                    'assigner' => UserParticipationRoleAssignerEnum::USER,
                    'comment' => 'Выбрана пользователем при регистрации.',
                ]);
            }

            // The player profile is created atomically with the account and
            // participation role so no successful registration loses answers.
            if ($participantRole === UserParticipationRoleEnum::PLAYER && $playerData !== []) {
                $attributes = collect($playerData)->except('position')->all();
                $playerProfile = $user->playerProfile()->create($attributes);
                if (isset($playerData['position'])) {
                    $playerProfile->positions()->create([
                        'position' => PlayerPositionEnum::from($playerData['position']),
                    ]);
                }
            }

            if ($privacyConsent !== null) {
                $user->consents()->create([
                    'type' => UserConsent::TYPE_PERSONAL_DATA_PROCESSING,
                    'document_version' => $privacyConsent->documentVersion,
                    'accepted_at' => $privacyConsent->acceptedAt,
                    'source' => $privacyConsent->source,
                    'ip_address' => $privacyConsent->ipAddress,
                    'user_agent' => $privacyConsent->userAgent,
                ]);
            }

            return $user->loadMissing('profile', 'participationRoles');
        });

        $this->duplicateDetector->scan($user);

        // event(new UserRegistered((int) $user->id));

        return $user;
    }
}
