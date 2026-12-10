<?php

namespace App\Filament\Backoffice\Resources\BackofficeUsers\Pages\Concerns;

use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserResource;
use App\Modules\Identity\Application\UseCases\AdminUpdateUserPrivacySettingHandler;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Type;
use App\Modules\Identity\Domain\Enums\UserPrivacyVisibilityEnum as Visibility;
use App\Modules\Identity\Domain\Enums\UserStatusEnum;
use App\Modules\Identity\Domain\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait ManagesUserPrivacySettings
{
    /** @return list<Action> */
    protected function privacyManagementActions(): array
    {
        $visible = fn (): bool => BackofficeUserResource::canEdit($this->getRecord());
        $resolveType = static function (array $arguments): Type {
            $type = Type::tryFrom((string) ($arguments['type'] ?? ''));
            abort_unless($type !== null, 404);

            return $type;
        };

        return [
            Action::make('editPrivacySetting')
                ->label('Изменить настройку')
                ->extraAttributes(['style' => 'display:none'])
                ->visible($visible)
                ->modalHeading(fn (array $arguments): string => $resolveType($arguments)->label())
                ->modalDescription('Настройки сохраняются независимо от записи согласия. Изменения и основания записываются в журнал; согласие пользователя и онбординг не изменяются.')
                ->modalSubmitActionLabel('Сохранить')
                ->fillForm(function (array $arguments) use ($resolveType, $visible): array {
                    abort_unless($visible(), 403);

                    return app(AdminUpdateUserPrivacySettingHandler::class)->snapshot(
                        auth('web')->user(), $this->getRecord(), $resolveType($arguments),
                    );
                })
                ->schema(function (array $arguments) use ($resolveType, $visible): array {
                    $type = $resolveType($arguments);
                    $options = collect(Visibility::cases())
                        ->filter(fn (Visibility $mode): bool => $mode !== Visibility::MY_CONNECTIONS || in_array($type, [Type::MESSAGES, Type::GROUP_INVITATIONS], true))
                        ->mapWithKeys(fn (Visibility $mode): array => [$mode->value => $mode->label()])->all();

                    return [
                        Hidden::make('version')->required(),
                        Select::make('visibility')
                            ->label('Доступ')
                            ->options($options)
                            ->required(),
                        Select::make('allowed_user_ids')
                            ->label('Выбранные пользователи')
                            ->helperText('Список применяется только при соответствующем режиме доступа.')
                            ->multiple()
                            ->searchable()
                            ->getSearchResultsUsing(function (string $search) use ($visible): array {
                                abort_unless($visible(), 403);

                                return User::query()
                                    ->whereNull('canonical_user_id')
                                    ->where('status', '!=', UserStatusEnum::BLOCKED->value)
                                    ->where('id', '!=', $this->getRecord()->canonical()->id)
                                    ->where('username', 'like', '%'.$search.'%')
                                    ->orderBy('username')->limit(30)->pluck('username', 'id')->all();
                            })
                            ->getOptionLabelsUsing(function (array $values) use ($visible): array {
                                abort_unless($visible(), 403);

                                return User::query()->whereIn('id', $values)->pluck('username', 'id')->all();
                            }),
                        Checkbox::make('admin_public_access')
                            ->label('Есть самостоятельное основание для публичного доступа')
                            ->helperText('Отметьте только при наличии проверенного основания для публичного распространения без согласия пользователя. Опишите основание ниже. Это не согласие от имени пользователя.')
                            ->visible($type->requiresDistributionConsent()),
                        Textarea::make('reason')->label('Основание изменения')->required()->minLength(10)->maxLength(500),
                    ];
                })
                ->action(function (array $arguments, array $data, Action $action) use ($resolveType, $visible): void {
                    abort_unless($visible(), 403);
                    $visibility = Visibility::tryFrom((string) ($data['visibility'] ?? ''));
                    if ($visibility === null) {
                        throw ValidationException::withMessages(['visibility' => 'Недопустимый режим доступа.']);
                    }
                    try {
                        $changed = app(AdminUpdateUserPrivacySettingHandler::class)->handle(
                            auth('web')->user(), $this->getRecord(), $resolveType($arguments), $visibility,
                            $data['allowed_user_ids'] ?? [], (string) ($data['reason'] ?? ''), (string) ($data['version'] ?? ''), (bool) ($data['admin_public_access'] ?? false),
                        );
                    } catch (ValidationException $exception) {
                        Notification::make()->danger()->title('Настройка не изменена')->body($exception->getMessage())->send();
                        $action->halt();

                        return;
                    }

                    $this->getRecord()->refresh();
                    Notification::make()->success()->title($changed ? 'Настройка сохранена' : 'Изменений нет')->send();
                }),
        ];
    }
}
