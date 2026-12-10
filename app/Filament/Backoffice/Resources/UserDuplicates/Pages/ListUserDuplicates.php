<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates\Pages;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\ManualIdentityGroupMerge;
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
            Action::make('manualMerge')->label('Объединить вручную')->icon('heroicon-o-arrows-pointing-in')
                ->visible(fn (): bool => UserDuplicateResource::canViewAny())
                ->modalDescription('Выберите аккаунты для сравнения. На этом шаге ничего не объединяется.')
                ->modalSubmitActionLabel('Перейти к сравнению')
                ->schema([
                    Select::make('user_ids')->label('Аккаунты')->multiple()->searchable()->required()
                        ->minItems(2)->maxItems(ManualIdentityGroupMerge::MAX_USERS)
                        ->getSearchResultsUsing(fn (string $search): array => self::users()
                            ->where(function (Builder $q) use ($search): void {
                                $q->where('username', 'like', '%'.$search.'%')->orWhere('nickname', 'like', '%'.$search.'%')
                                    ->orWhereHas('profile', fn (Builder $p) => $p->where('first_name', 'like', '%'.$search.'%')
                                        ->orWhere('last_name', 'like', '%'.$search.'%'));
                                if (ctype_digit($search)) {
                                    $q->orWhere('id', (int) $search);
                                }
                            })->orderBy('id')->limit(30)->get()
                            ->mapWithKeys(fn (User $u): array => [$u->id => UserDuplicateResource::label($u, $u->id)])->all())
                        ->getOptionLabelsUsing(fn (array $values): array => self::users()->whereIn('id', $values)->get()
                            ->mapWithKeys(fn (User $u): array => [$u->id => UserDuplicateResource::label($u, $u->id)])->all()),
                ])->action(function (array $data, Action $action): void {
                    abort_unless(UserDuplicateResource::canViewAny(), 403);
                    try {
                        $review = app(ManualIdentityGroupMerge::class)->review(auth('web')->user(), $data['user_ids']);
                    } catch (\InvalidArgumentException $exception) {
                        Notification::make()->danger()->title($exception->getMessage())->send();
                        $action->halt();
                    }
                    $this->redirect(UserDuplicateResource::getUrl('manual-merge', ['users' => $review['ids']], panel: 'backoffice'));
                }),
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
