<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates;

use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserResource;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ConfirmPrivilegedMerge;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ListUserDuplicates;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ManageDuplicateVerification;
use App\Filament\Backoffice\Resources\UserDuplicates\Pages\ManualGroupMerge;
use App\Modules\Identity\Application\Services\UserAccountCompleteness;
use App\Modules\Identity\Application\Services\UserDuplicateResolutionAttemptLogger;
use App\Modules\Identity\Application\UseCases\ResolveUserDuplicateHandler;
use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum as Status;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Identity\Domain\Models\UserDuplicateVerification;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class UserDuplicateResource extends Resource
{
    protected static ?string $model = UserDuplicate::class;

    protected static ?string $slug = 'user-duplicates';

    protected static string|\UnitEnum|null $navigationGroup = 'Пользователи и доступ';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return 'Дубли пользователей';
    }

    public static function getTitleCasePluralModelLabel(): string
    {
        return self::getPluralModelLabel();
    }

    public static function getModelLabel(): string
    {
        return 'кандидат на объединение';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Дубли пользователей';
    }

    public static function canViewAny(): bool
    {
        $actor = auth('web')->user()?->fresh();

        return $actor instanceof User && $actor->isConfirmed() && ! $actor->trashed()
            && ! $actor->isBlocked() && ! $actor->isAnonymized()
            && ! $actor->isIdentityAuthenticationRevoked() && $actor->canonical_user_id === null
            && $actor->system_role === Role::SUPERADMIN;
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof UserDuplicate && self::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canViewAny()) {
            return null;
        }

        $count = UserDuplicate::query()->where('status', Status::PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->when(! self::canViewAny(), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->with(['user.profile', 'duplicateUser.profile', 'evidence', 'resolvedByUser']);
    }

    public static function label(?User $user, int $id): string
    {
        if ($user === null) {
            return '#'.$id.' · Недоступен';
        }
        $name = trim(implode(' ', array_filter([$user->profile?->first_name, $user->profile?->last_name])));

        return '#'.$user->id.' · '.($name ?: $user->username ?: 'Без имени')
            .($user->username ? ' ('.$user->username.')' : '');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUserDuplicates::route('/'),
            'manual-merge' => ManualGroupMerge::route('/manual-merge'),
            'verification' => ManageDuplicateVerification::route('/{record}/verification'),
            'privileged-merge' => ConfirmPrivilegedMerge::route('/{record}/privileged-merge'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('№')->sortable()->searchable(),
                TextColumn::make('user_id')->label('Пользователь A')
                    ->formatStateUsing(fn (UserDuplicate $record): string => self::label($record->user, $record->user_id))
                    ->description(fn (UserDuplicate $record): string => self::roleStatus($record->user))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchUser($query, 'user', $search)),
                TextColumn::make('duplicate_user_id')->label('Пользователь Б')
                    ->formatStateUsing(fn (UserDuplicate $record): string => self::label($record->duplicateUser, $record->duplicate_user_id))
                    ->description(fn (UserDuplicate $record): string => self::roleStatus($record->duplicateUser))
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchUser($query, 'duplicateUser', $search)),
                TextColumn::make('evidence_types')->label('Основания')
                    ->state(fn (UserDuplicate $record): array => $record->evidence->where('is_active', true)
                        ->map(fn ($evidence): string => $evidence->type->label())->unique()->values()->all())
                    ->badge()->placeholder('Нет актуальных оснований'),
                TextColumn::make('score')->label('Оценка')->tooltip('Оценка совпадения')->sortable(),
                TextColumn::make('status')->label('Статус')->badge()
                    ->formatStateUsing(fn (Status $state): string => $state->label())
                    ->color(fn (Status $state): string => match ($state) {
                        Status::PENDING => 'warning',
                        Status::MERGED => 'success',
                        Status::REJECTED => 'gray',
                    }),
                TextColumn::make('resolvedByUser.username')->label('Рассмотрел')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('resolved_at')->label('Дата решения')->dateTime('d.m.Y H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('Статус')->options(collect(Status::cases())
                    ->mapWithKeys(fn (Status $status): array => [$status->value => $status->label()])->all()),
                Filter::make('user_id')->label('Участник пары')->schema([
                    TextInput::make('id')->label('ID пользователя')->integer()->minValue(1),
                ])->query(function (Builder $query, array $data): Builder {
                    if (! filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                        return $query;
                    }
                    $ids = User::query()->find((int) $data['id'])?->identityIds() ?? [(int) $data['id']];

                    return $query->where(fn (Builder $q) => $q->whereIn('user_id', $ids)->orWhereIn('duplicate_user_id', $ids));
                }),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('verification')->label(fn (UserDuplicate $record): string => UserDuplicateVerification::query()
                    ->where('user_duplicate_id', $record->id)->exists() ? 'Обсуждения' : 'Запросить подтверждение')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->visible(fn (UserDuplicate $record): bool => self::canView($record) && (self::mergeAvailable($record)
                        || UserDuplicateVerification::query()->where('user_duplicate_id', $record->id)->exists()))
                    ->url(fn (UserDuplicate $record): string => self::getUrl('verification', ['record' => $record])),
                Action::make('compare')->label('Сравнить')->icon('heroicon-o-eye')
                    ->visible(fn (UserDuplicate $record): bool => self::canView($record))
                    ->modalHeading(fn (UserDuplicate $record): string => 'Проверка пары #'.$record->id)
                    ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
                    ->modalContent(fn (UserDuplicate $record): View => self::comparison($record))
                    ->extraModalFooterActions(fn (UserDuplicate $record): array => [
                        self::mergeAction('mergeFromComparison')->record($record)->cancelParentActions(),
                        self::privilegedMergeAction('privilegedMergeFromComparison')->record($record),
                    ]),
                self::mergeAction(),
                self::privilegedMergeAction(),
                Action::make('reject')->label('Не дубли')->icon('heroicon-o-x-mark')->color('gray')
                    ->visible(fn (UserDuplicate $record): bool => self::canView($record) && $record->status === Status::PENDING)
                    ->modalHeading('Отклонить кандидата')
                    ->schema([Textarea::make('reason')->label('Причина отклонения')->required()->maxLength(1000)])
                    ->modalSubmitActionLabel('Отклонить')
                    ->action(function (UserDuplicate $record, array $data, Action $action): void {
                        abort_unless(self::canView($record), 403);
                        $validated = Validator::make($data, ['reason' => ['required', 'string', 'max:1000']])->validate();
                        try {
                            DB::transaction(function () use ($record, $validated): void {
                                $fresh = UserDuplicate::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                                if ($fresh->status !== Status::PENDING) {
                                    throw new InvalidArgumentException('Кандидат уже рассмотрен.');
                                }
                                app(ResolveUserDuplicateHandler::class)->reject($fresh, auth('web')->user(), trim($validated['reason']));
                            });
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();
                            $action->halt();
                        }
                        Notification::make()->success()->title('Кандидат отклонён')->send();
                    }),
            ]);
    }

    private static function privilegedMergeAction(string $name = 'privilegedMerge'): Action
    {
        return Action::make($name)->label('Объединить')->icon('heroicon-o-arrows-pointing-in')->color('warning')
            ->visible(fn (UserDuplicate $record): bool => self::canView($record) && $record->status === Status::PENDING && self::hasSuperadmin($record))
            ->disabled(fn (UserDuplicate $record): bool => self::privilegedPrimaryId($record) === null)
            ->tooltip(fn (UserDuplicate $record): ?string => self::mergeUnavailableReason($record))
            ->url(fn (UserDuplicate $record): ?string => self::privilegedPrimaryId($record) === null ? null : self::getUrl('privileged-merge', ['record' => $record]));
    }

    private static function mergeAction(string $name = 'merge'): Action
    {
        return Action::make($name)->label('Объединить')->icon('heroicon-o-arrows-pointing-in')->color('warning')
            ->visible(fn (UserDuplicate $record): bool => self::canView($record) && $record->status === Status::PENDING && ! self::hasSuperadmin($record))
            ->disabled(fn (UserDuplicate $record): bool => ! self::mergeAvailable($record))
            ->tooltip(fn (UserDuplicate $record): ?string => self::mergeUnavailableReason($record))
            ->modalHeading(fn (UserDuplicate $record): string => 'Объединить пару #'.$record->id)
            ->modalWidth('5xl')->modalContent(fn (UserDuplicate $record): View => self::comparison($record))
            ->modalSubmitActionLabel('Объединить аккаунты')
            ->schema([
                Radio::make('canonical_user_id')->label('Основной аккаунт')->required()
                    ->options(fn (UserDuplicate $record): array => [
                        $record->user_id => self::label($record->user, $record->user_id),
                        $record->duplicate_user_id => self::label($record->duplicateUser, $record->duplicate_user_id),
                    ]),
                Checkbox::make('confirm_merge')->label('Я проверил оба аккаунта. Контакты и подтверждённые привязки сохранятся, прежний пароль, сессии и токены присоединяемого аккаунта будут отозваны.')->accepted(),
                Checkbox::make('confirm_privileged')->label('Я отдельно проверил системные роли и подтверждаю объединение аккаунта с расширенными правами.')
                    ->visible(fn (UserDuplicate $record): bool => self::hasElevatedRole($record))
                    ->accepted(fn (UserDuplicate $record): bool => self::hasElevatedRole($record)),
            ])
            ->beforeFormValidated(function (UserDuplicate $record, Action $action, $livewire): void {
                abort_unless(self::canView($record), 403);
                $fresh = self::getEloquentQuery()->findOrFail($record->id);
                $validator = self::mergeValidator($fresh, (array) ($livewire->mountedActions[$action->getNestingIndex()]['data'] ?? []));
                if ($validator->fails()) {
                    app(UserDuplicateResolutionAttemptLogger::class)->mergeFailed($fresh, request(), 'validation',
                        'Запрос на объединение не прошёл проверку.', $validator->errors()->keys());
                }
            })
            ->action(fn (UserDuplicate $record, array $data, Action $action) => self::merge($record, $data, $action));
    }

    private static function searchUser(Builder $query, string $relation, string $search): Builder
    {
        return $query->whereHas($relation, function (Builder $users) use ($search): void {
            $users->where(function (Builder $q) use ($search): void {
                $q->where('username', 'like', '%'.$search.'%')->orWhere('nickname', 'like', '%'.$search.'%')
                    ->orWhereHas('profile', fn (Builder $profile) => $profile->where('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%'));
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        });
    }

    private static function roleStatus(?User $user): string
    {
        return $user ? $user->system_role->label().' · '.$user->status->label() : 'Недоступен';
    }

    public static function hasElevatedRole(UserDuplicate $record): bool
    {
        return collect([$record->user, $record->duplicateUser])->filter()
            ->contains(fn (User $user): bool => $user->canonical()->system_role !== Role::USER);
    }

    public static function hasSuperadmin(UserDuplicate $record): bool
    {
        return collect([$record->user, $record->duplicateUser])->filter()
            ->contains(fn (User $user): bool => $user->canonical()->system_role === Role::SUPERADMIN);
    }

    public static function privilegedPrimaryId(UserDuplicate $record): ?int
    {
        if (! self::canViewAny() || $record->status !== Status::PENDING
            || ! $record->user || ! $record->duplicateUser
            || ! $record->evidence->contains('is_active', true)) {
            return null;
        }
        $users = collect([$record->user, $record->duplicateUser]);
        if ($users->contains(fn (User $user): bool => $user->canonical_user_id !== null
            || $user->isBlocked() || $user->isAnonymized() || $user->isIdentityAuthenticationRevoked()
            || $user->system_role === Role::SYSTEM)) {
            return null;
        }
        $protected = $users->filter(fn (User $user): bool => $user->system_role === Role::SUPERADMIN);
        $primary = $protected->first();
        if ($protected->count() !== 1 || ! $primary || (int) $primary->id !== (int) auth('web')->id()
            || ! $primary->isConfirmed() || ! $primary->password || $primary->is_temporary_password) {
            return null;
        }

        return (int) $primary->id;
    }

    public static function mergeAvailable(UserDuplicate $record): bool
    {
        return self::mergeUnavailableReason($record) === null && ! self::hasSuperadmin($record);
    }

    public static function mergeUnavailableReason(UserDuplicate $record): ?string
    {
        if ($record->status !== Status::PENDING) {
            return 'Кандидат уже рассмотрен.';
        }
        if ($record->user === null || $record->duplicateUser === null) {
            return 'Один из аккаунтов недоступен или удалён.';
        }
        if ($record->user->isSameIdentity($record->duplicateUser)) {
            return 'Аккаунты уже относятся к одной идентичности.';
        }
        if (! $record->evidence->contains('is_active', true)) {
            return 'Нет актуальных оснований для объединения.';
        }
        if (collect([$record->user, $record->duplicateUser])->contains(fn (User $user): bool => $user->canonical()->system_role === Role::SYSTEM)) {
            return 'Системный аккаунт нельзя объединять.';
        }
        if (self::hasSuperadmin($record) && self::privilegedPrimaryId($record) === null) {
            return 'Присоединение возможно только в собственный подтверждённый аккаунт суперадминистратора с действующим постоянным паролем, без заблокированных или защищённых кандидатов.';
        }

        return null;
    }

    private static function comparison(UserDuplicate $record): View
    {
        abort_unless(self::canView($record), 403);
        $record = self::getEloquentQuery()->findOrFail($record->id);
        $accounts = collect([$record->user, $record->duplicateUser])->map(function (?User $user): ?array {
            if ($user === null) {
                return null;
            }
            $canonical = $user->canonical();
            $identities = User::query()->whereIn('id', $canonical->identityIds())->with(['telegramAccount', 'vkAccount'])->get();

            return [
                'user' => $user,
                'canonical' => $canonical,
                'url' => BackofficeUserResource::canEdit($canonical) ? BackofficeUserResource::getUrl('edit', ['record' => $canonical]) : null,
                'completeness' => app(UserAccountCompleteness::class)->summarize($canonical),
                'contacts' => $canonical->identityContactsQuery()->whereNotNull('verified_at')->get(),
                'identities' => $identities,
                'roles' => $canonical->participationRoles()->get()->map(fn ($role): string => $role->role->label())->all(),
            ];
        });

        return view('filament.backoffice.user-duplicate-comparison', ['record' => $record, 'accounts' => $accounts, 'mergeUnavailableReason' => self::mergeUnavailableReason($record)]);
    }

    private static function mergeValidator(UserDuplicate $record, array $data): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($data, [
            'canonical_user_id' => ['required', 'integer', Rule::in([$record->user_id, $record->duplicate_user_id])],
            'confirm_merge' => ['required', 'accepted'],
            'confirm_privileged' => self::hasElevatedRole($record) ? ['required', 'accepted'] : ['nullable'],
        ]);
    }

    private static function merge(UserDuplicate $record, array $data, Action $action): void
    {
        abort_unless(self::canView($record), 403);
        $record = self::getEloquentQuery()->findOrFail($record->id);
        $validator = self::mergeValidator($record, $data);
        if ($validator->fails()) {
            app(UserDuplicateResolutionAttemptLogger::class)->mergeFailed($record, request(), 'validation',
                'Запрос на объединение не прошёл проверку.', $validator->errors()->keys());
            Notification::make()->danger()->title('Проверь основной аккаунт и обязательные подтверждения.')->send();
            $action->halt();
        }
        try {
            app(ResolveUserDuplicateHandler::class)->merge(
                candidate: $record, canonicalUserId: (int) $data['canonical_user_id'], resolvedBy: auth('web')->user(),
                privilegedConfirmed: in_array($data['confirm_privileged'] ?? false, [true, 1, '1', 'yes', 'on', 'true'], true),
            );
        } catch (InvalidArgumentException $exception) {
            app(UserDuplicateResolutionAttemptLogger::class)->mergeFailed($record, request(), 'domain', $exception->getMessage());
            Notification::make()->danger()->title($exception->getMessage())->send();
            $action->halt();
        }
        Notification::make()->success()->title('Аккаунты объединены')->send();
    }
}
