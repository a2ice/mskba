<?php

namespace App\Filament\Backoffice\Resources\Venues\Support;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\VenueConfigurationArchive;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class VenueConfigurationArchiveActions
{
    /** Both the venue editor and its court relation use the same permission gate. */
    public static function make(Venue $venue, bool $court = false): array
    {
        $service = fn () => app(VenueConfigurationArchive::class);
        $actor = fn () => auth('web')->user();
        $visible = fn (): bool => $service()->canTransfer($actor(), $venue);
        $scope = $court ? 'зала' : 'площадки и всех залов';

        return [
            Action::make('exportConfiguration')->label('Экспорт ZIP')->icon('heroicon-o-arrow-down-tray')
                ->visible($visible)
                ->modalHeading('Экспорт конфигурации '.$scope)
                ->modalDescription('Описания, удобства, 3D-конфигурация и изображения. Бронирования, цены, расписания и права не входят. Баннер страницы включается только при наличии соответствующего права.')
                ->modalSubmitActionLabel('Скачать ZIP')
                ->requiresConfirmation()
                ->action(function (Action $action, ?Model $record = null) use ($venue, $court, $service, $actor) {
                    $user = $actor();
                    abort_unless($user instanceof User && $service()->canTransfer($user, $venue) && (!$court || $record instanceof VenueCourt), 403);
                    try {
                        $target = $court ? $record : null;
                        $path = $service()->export($user, $venue, $target);
                        $name = $venue->alias.($target ? '--'.$target->alias : '').'--configuration.zip';
                        return response()->download($path, $name, ['Content-Type'=>'application/zip'])->deleteFileAfterSend(true);
                    } catch (ValidationException $e) {
                        self::error($e);$action->halt();
                    }
                }),
            Action::make('importConfiguration')->label('Импорт ZIP')->icon('heroicon-o-arrow-up-tray')
                ->visible($visible)
                ->modalHeading('Импорт конфигурации '.$scope)
                ->modalDescription('Архив должен относиться к этой площадке и существующим залам с совпадающими алиасами. Описания, удобства и галереи из архива заменят текущие. Данные аренды и связи сохраняются. Рекомендуется предварительно скачать ZIP текущей конфигурации.')
                ->modalSubmitActionLabel('Импортировать')
                ->schema([
                    FileUpload::make('archive')->label('Архив конфигурации')->storeFiles(false)
                        ->acceptedFileTypes(['application/zip','application/x-zip-compressed','application/octet-stream'])
                        ->maxSize(VenueConfigurationArchive::MAX_KB)->required(),
                    Toggle::make('include_banner')->label('Также перенести баннер страницы площадки')
                        ->default(true)->visible(fn (): bool => !$court && $actor() instanceof User && $service()->canBanner($actor()))
                        ->dehydrated(fn (): bool => !$court && $actor() instanceof User && $service()->canBanner($actor())),
                ])
                ->action(function (Action $action, array $data, ?Model $record = null) use ($venue, $court, $service, $actor) {
                    $user = $actor();
                    abort_unless($user instanceof User && $service()->canTransfer($user, $venue) && (!$court || $record instanceof VenueCourt), 403);
                    try {
                        $file = $data['archive'] ?? null;
                        if (!$file instanceof TemporaryUploadedFile || !$file->getRealPath()) {
                            throw ValidationException::withMessages(['archive'=>'Не удалось прочитать загруженный ZIP.']);
                        }
                        $result = $service()->import($user, $venue, $file->getRealPath(), $court ? $record : null, !$court && (bool) ($data['include_banner'] ?? false));
                        Notification::make()->success()->title('Конфигурация импортирована')
                            ->body('Залов: '.$result['courts'].'. Новых изображений: '.$result['images'].'. Данные аренды не изменены.')->send();
                        // Reload the actual record; never leave stale editable values after import.
                        return redirect()->to(VenueResource::getUrl('edit',['record'=>$venue]));
                    } catch (ValidationException $e) {
                        self::error($e);$action->halt();
                    }
                }),
        ];
    }

    private static function error(ValidationException $e): void
    {
        Notification::make()->danger()->title('Перенос конфигурации не выполнен')
            ->body(collect($e->errors())->flatten()->take(5)->implode(' '))->send();
    }
}
