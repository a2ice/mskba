<?php

namespace App\Filament\Backoffice\Resources\BackofficeUsers;

use App\Modules\Identity\Application\UseCases\AdminBulkChangeUserDeletionStateHandler;
use App\Modules\Identity\Application\UseCases\AdminForceDeleteUserHandler;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;
use Filament\Notifications\Notification;

final class BackofficeUserDeletionActions
{
    public static function canSeeDeleted(): bool
    {
        $actor = auth('web')->user()?->canonical();

        return $actor !== null && $actor->isConfirmed() && ! $actor->trashed()
            && ! $actor->isBlocked() && $actor->system_role === UserSystemRoleEnum::SUPERADMIN;
    }

    public static function canManage(User $target): bool
    {
        $actor = auth('web')->user()?->canonical();

        return self::canSeeDeleted() && $actor !== null
            && ! $target->isAnonymized()
            && (int) $actor->id !== (int) $target->id
            && ! in_array($target->system_role, [UserSystemRoleEnum::SUPERADMIN, UserSystemRoleEnum::SYSTEM], true)
            && $target->canonical_user_id === null
            && ! $target->aliases()->withTrashed()->exists();
    }

    public static function canViewDeleted(User $target): bool
    {
        return self::canSeeDeleted() && $target->trashed()
            && $target->canonical_user_id === null
            && $target->system_role !== UserSystemRoleEnum::SUPERADMIN;
    }

    public static function viewDeleted(): Action
    {
        return Action::make('viewDeletedUser')
            ->label('Просмотр')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->visible(fn (User $record): bool => self::canViewDeleted($record))
            ->authorize(fn (User $record): bool => self::canViewDeleted($record))
            ->modalHeading('Удалённый пользователь')
            ->modalDescription(fn (User $record): string => $record->isAnonymized()
                ? 'Аккаунт обезличен. Восстановление невозможно.'
                : 'Только просмотр. Для изменения данных необходимо восстановить аккаунт.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть')
            ->modalContent(function (User $record) {
                $target = User::withTrashed()->findOrFail($record->id);
                abort_unless(self::canViewDeleted($target), 403);

                return view('filament.backoffice.deleted-user-summary', [
                    'target' => $target->load('profile'),
                ]);
            });
    }

    public static function softDelete(): Action
    {
        return self::action(false);
    }

    public static function restore(): Action
    {
        return self::action(true);
    }

    public static function canAnonymize(User $target): bool
    {
        return self::canManage($target) && $target->trashed();
    }

    public static function anonymize(): Action
    {
        return Action::make('anonymizeDeletedUser')
            ->label('Удалить навсегда')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('danger')
            ->visible(fn (User $record): bool => self::canAnonymize($record))
            ->authorize(fn (User $record): bool => self::canAnonymize($record))
            ->modalHeading('Окончательное удаление')
            ->modalDescription(fn (User $record): string => 'Подтверждение: '.(filled($record->username) ? $record->username : 'ID '.$record->id)
                .'. Личные данные будут обезличены, история останется. Восстановление невозможно. Очистка файлов может завершиться отдельно.')
            ->modalSubmitActionLabel('Удалить навсегда')
            ->schema([
                TextInput::make('username')->label('Логин или указанный ID')->required()->maxLength(255),
                TextInput::make('password')->label('Ваш текущий пароль')->password()->required()->maxLength(255),
                Textarea::make('reason')->label('Основание')->required()->minLength(10)->maxLength(500),
            ])
            ->action(function (User $record, array $data, Action $action): void {
                abort_unless(self::canAnonymize($record), 403);
                try {
                    app(AdminForceDeleteUserHandler::class)->handle(
                        auth('web')->user(), (int) $record->id, (string) $data['username'],
                        (string) $data['password'], (string) $data['reason'],
                    );
                } catch (UserCannotBeChangedException $exception) {
                    Notification::make()->danger()->title('Удаление не выполнено')->body($exception->getMessage())->send();
                    $action->halt();
                    return;
                } catch (\Illuminate\Database\QueryException $exception) {
                    // SQL bindings may include personal data. Do not copy the query into notifications.
                    Notification::make()->danger()->title('Удаление не выполнено')
                        ->body('Не удалось безопасно обезличить данные. Изменения отменены.')->send();
                    $action->halt();
                    return;
                }
                $pending = DB::table('user_anonymization_file_cleanup')->where('user_id', $record->id)->exists();
                if ($pending) {
                    Notification::make()->warning()->title('Аккаунт обезличен')
                        ->body('Восстановление невозможно. Очистка файлов ещё выполняется.')->send();
                } else {
                    Notification::make()->success()->title('Пользователь обезличен')->send();
                }
            });
    }

    private static function action(bool $restore): Action
    {
        return Action::make($restore ? 'restoreDeletedUser' : 'softDeleteUser')
            ->label($restore ? 'Восстановить' : 'Удалить пользователя')
            ->icon($restore ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-trash')
            ->color($restore ? 'success' : 'danger')
            ->visible(fn (User $record): bool => self::canManage($record) && $record->trashed() === $restore)
            ->modalHeading($restore ? 'Восстановление пользователя' : 'Удаление пользователя')
            ->modalDescription(fn (User $record): string => 'Пользователь: '.$record->username.' (ID '.$record->id.'). '
                .($restore
                    ? 'Подтверждения и освобождённые контакты не восстанавливаются автоматически.'
                    : 'Авторизация будет недоступна, контакты освобождены, логин и история сохранены.'))
            ->modalSubmitActionLabel($restore ? 'Восстановить' : 'Удалить')
            ->schema([
                Textarea::make('reason')->label('Основание')->required()->minLength(10)->maxLength(500),
            ])
            ->action(function (User $record, array $data, Action $action) use ($restore): void {
                abort_unless(self::canManage($record) && $record->trashed() === $restore, 403);

                try {
                    $handler = app(AdminBulkChangeUserDeletionStateHandler::class);
                    if ($restore) {
                        $handler->restore(auth('web')->user(), [(int) $record->id], (string) $data['reason']);
                    } else {
                        $handler->delete(auth('web')->user(), [(int) $record->id], (string) $data['reason']);
                    }
                } catch (UserCannotBeChangedException $exception) {
                    Notification::make()->danger()->title('Операция не выполнена')->body($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()
                    ->title($restore ? 'Пользователь восстановлен' : 'Пользователь удалён')
                    ->send();
            });
    }
}
