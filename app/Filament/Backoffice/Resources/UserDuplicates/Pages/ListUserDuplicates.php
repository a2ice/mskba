<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates\Pages;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\UserDuplicateDetector;
use App\Modules\Identity\Domain\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

final class ListUserDuplicates extends ListRecords
{
    protected static string $resource = UserDuplicateResource::class;

    private static function users(): Builder
    {
        abort_unless(UserDuplicateResource::canViewAny(), 403);

        return User::query()->whereNull('canonical_user_id')->whereNull('anonymized_at')->with('profile');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan')->label('Проверить пользователя')->icon('heroicon-o-magnifying-glass')
                ->visible(fn (): bool => UserDuplicateResource::canViewAny())
                ->modalDescription('Поиск обновит кандидатов выбранного пользователя, но ничего не объединит. Общий поиск выполняется по расписанию.')
                ->schema([
                    Select::make('user_id')->label('Пользователь')->required()->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => self::users()
                            ->where(function (Builder $q) use ($search): void {
                                $q->where('username', 'like', '%'.$search.'%')->orWhere('nickname', 'like', '%'.$search.'%');
                                if (ctype_digit($search)) {
                                    $q->orWhere('id', (int) $search);
                                }
                            })->orderBy('id')->limit(30)->get()
                            ->mapWithKeys(fn (User $user): array => [$user->id => UserDuplicateResource::label($user, $user->id)])->all())
                        ->getOptionLabelUsing(function ($value): ?string {
                            $user = self::users()->find($value);

                            return $user ? UserDuplicateResource::label($user, $user->id) : null;
                        }),
                ])
                ->action(function (array $data): void {
                    $user = self::users()->findOrFail((int) $data['user_id']);
                    $count = app(UserDuplicateDetector::class)->scan($user)->count();
                    Notification::make()->success()->title('Проверка завершена')->body('Найдено или обновлено кандидатов: '.$count)->send();
                }),
        ];
    }
}
