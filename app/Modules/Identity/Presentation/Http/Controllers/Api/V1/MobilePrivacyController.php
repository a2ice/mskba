<?php

namespace App\Modules\Identity\Presentation\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\DTO\PrivacyConsentDTO;
use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Application\Services\SearchDiscoverableUsers;
use App\Modules\Identity\Application\UseCases\UpdateUserPrivacySettingsHandler;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum as Visibility;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Presentation\Http\Requests\UpdateAccountPrivacySettingsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class MobilePrivacyController extends Controller
{
    public function show(Request $request, PersonalDataDistributionConsentService $consents): JsonResponse
    {
        $user = $request->user()->canonical()->refresh();
        $settings = $user->privacySettings()->with('allowedUsers.profile')->get()->keyBy(fn ($setting) => $setting->type->value);
        $privacy = collect(Type::cases())->mapWithKeys(function (Type $type) use ($settings, $user): array {
            $setting = $settings->get($type->value);
            $options = collect(Visibility::cases())->filter(fn (Visibility $option): bool =>
                $option !== Visibility::MY_CONNECTIONS || in_array($type, [Type::MESSAGES, Type::GROUP_INVITATIONS], true));
            $visibility = $setting?->visibility ?? $type->defaultVisibility();

            return [$type->value => [
                'label' => $type->label(),
                'description' => $type->description(),
                'visibility' => $visibility->value,
                'default_visibility' => $type->defaultVisibility()->value,
                'requires_distribution_consent' => $type->requiresDistributionConsent(),
                'options' => $options->map(fn (Visibility $option): array => ['value' => $option->value, 'label' => $option->label()])->values()->all(),
                'allowed_user_ids' => $visibility === Visibility::SELECTED_USERS ? ($setting?->allowedUsers->modelKeys() ?? []) : [],
                'allowed_users' => $visibility === Visibility::SELECTED_USERS
                    ? ($setting?->allowedUsers->map(fn (User $candidate): array => $this->userData($candidate, $user))->values()->all() ?? [])
                    : [],
            ]];
        });
        $publicTypes = collect(Type::distributionTypes())
            ->filter(fn (Type $type): bool => $privacy->get($type->value)['visibility'] === Visibility::EVERYONE->value)
            ->map(fn (Type $type): string => $type->value)->values()->all();

        return response()->json(['data' => [
            'privacy' => $privacy,
            'distribution_consent' => [
                'enforced' => $consents->isEnforcedFor($user),
                'requires_setup' => $consents->requiresSetup($user),
                'needs_acceptance' => $consents->needsAcceptance($user, $publicTypes),
                'allowed_types' => $consents->allowedTypeValues($user),
                'document_version' => (string) config('legal.personal_data_distribution_consent_version'),
                'document_url' => route('personal-data.distribution-consent'),
            ],
        ]]);
    }

    public function update(
        UpdateAccountPrivacySettingsRequest $request,
        UpdateUserPrivacySettingsHandler $handler,
        PersonalDataDistributionConsentService $consents,
    ): JsonResponse {
        $user = $request->user()->canonical();
        $settings = $request->settings();
        $version = (string) config('legal.personal_data_distribution_consent_version');
        if ($request->distributionConsentAccepted() && $request->input('distribution_consent_version') !== $version) {
            throw ValidationException::withMessages(['distribution_consent_version' => 'Откройте актуальную версию согласия.']);
        }

        // Initial setup must be an explicit complete choice, not implicit public defaults.
        if ($consents->requiresSetup($user) && count($settings) !== count(Type::cases())) {
            throw ValidationException::withMessages(['privacy' => 'Для первоначальной настройки укажите все настройки приватности.']);
        }

        $evidence = $request->distributionConsentAccepted() ? new PrivacyConsentDTO(
            documentVersion: $version,
            acceptedAt: CarbonImmutable::now(),
            source: 'mobile_api_privacy_settings',
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        ) : null;

        try {
            // Updating privacy never changes the separate notification preferences.
            $handler->handle($user, $settings, null, null, $evidence);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['distribution_consent' => $exception->getMessage()]);
        }

        return $this->show($request, $consents);
    }

    public function users(Request $request, SearchDiscoverableUsers $search): JsonResponse
    {
        $input = $request->validate(['query' => ['nullable', 'string', 'max:100']]);
        $query = trim($input['query'] ?? '');

        return response()->json(['data' => $search->handle($request->user(), $query)
            ->map(fn (User $candidate): array => $this->userData($candidate, $request->user()))->values()]);
    }

    private function userData(User $user, User $viewer): array
    {
        $name = app(SearchDiscoverableUsers::class)->displayName($user, $viewer);

        return [
            'id' => (int) $user->id,
            'name' => $name !== '' ? $name : ($user->username ?: "Пользователь #{$user->id}"),
            'username' => $user->username,
        ];
    }
}
