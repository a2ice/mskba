<?php

namespace App\Filament\Backoffice\Resources\Venues\RelationManagers;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\VenueIntegration\Application\Services\VenueIntegrationManager;
use App\Modules\VenueIntegration\Domain\Models\VenueIntegrationSource;
use App\Modules\VenueIntegration\Infrastructure\Adapters\FindSportReadOnlyAdapter;
use App\Modules\VenueIntegration\Application\Services\ExternalAvailabilitySnapshotRecorder;
use App\Modules\VenueIntegration\Application\Services\ApplyFindSportSnapshotToNativeSchedule;
use App\Modules\VenueIntegration\Domain\Models\VenueCourtExternalScheduleImport;
use App\Modules\VenueIntegration\Domain\Models\ExternalAvailabilitySnapshot;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use App\Modules\VenueIntegration\Application\Services\FindSportOnDemandRefresh;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

final class VenueIntegrationSourcesRelationManager extends RelationManager
{
    protected static string $relationship = 'integrationSources';
    protected static ?string $title = 'Интеграции: источники и залы';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $actor = auth('web')->user();

        return VenueResource::authorized() && ! $ownerRecord->trashed()
            && $actor !== null && app(VenueIntegrationManager::class)->can(
                $actor, Permission::BACKOFFICE_VENUE_INTEGRATIONS_VIEW,
            );
    }

    private function canManage(): bool
    {
        $actor = auth('web')->user();

        return $actor !== null && app(VenueIntegrationManager::class)->can(
            $actor, Permission::BACKOFFICE_VENUE_INTEGRATIONS_MANAGE,
        );
    }

    private function canExecute(): bool
    {
        $actor = auth('web')->user();

        return $actor !== null && app(VenueIntegrationManager::class)->can(
            $actor, Permission::BACKOFFICE_VENUE_INTEGRATIONS_EXECUTE,
        );
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    /** @return array<int,mixed> */
    private function fields(): array
    {
        return [
            TextInput::make('name')->label('Название источника')->required()->maxLength(120),
            Select::make('adapter_key')->label('Тип адаптера')->required()
                ->options(['manual' => 'Ручной источник', 'api' => 'API', 'browser' => 'Browser Agent'])
                ->default('manual')->live(),
            TextInput::make('external_id')->label('Внешний ID')->maxLength(190),
            TextInput::make('endpoint_url')->label('HTTPS-адрес источника')
                ->maxLength(2048)->live(onBlur: true)->helperText('Ручная проверка доступна для тестового FindSport API-источника. Автоматическая синхронизация остаётся отключённой. Секреты в URL запрещены.'),
            TextInput::make('priority')->label('Приоритет')->numeric()->integer()
                ->minValue(0)->maxValue(1000)->default(100)->required(),
            CheckboxList::make('capabilities')->label('Данные источника')
                ->options(['availability' => 'Занятость', 'pricing' => 'Цены'])
                ->columns(2)->default([]),
            CheckboxList::make('court_ids')->label('Привязка к залам MSKBA')
                ->options(fn (): array => $this->getOwnerRecord()->courts()
                    ->pluck('name', 'id')->all())
                ->required()->columns(2)->live()
                ->helperText('Для FindSport отдельный источник и ровно один зал на каждый URL.')
                ->disableOptionWhen(function ($value, $state, Get $get): bool {
                    if ($get('adapter_key') !== 'api'
                        || ! preg_match('~^https://findsport\.ru/playground/~i', (string) $get('endpoint_url'))) {
                        return false;
                    }
                    $selected = array_map('strval', (array) $state);

                    return $selected !== [] && ! in_array((string) $value, $selected, true);
                }),
            Select::make('permission_status')->label('Статус допустимого доступа')
                ->options([
                    'unchecked' => 'Не проверено',
                    'mskba_allowed' => 'Разрешено MSKBA (по проверенному основанию)',
                    'testing_only' => 'Только тестирование',
                    'prohibited' => 'Запрещено',
                ])
                ->default('unchecked')->required(),
            Textarea::make('permission_reference')->label('Основание допустимого доступа')
                ->maxLength(2000)->helperText('Для ручного получения данных поле обязательно: укажите реальное проверенное основание допустимого доступа (например, договор или согласование). Выбор статуса «Только тестирование» без основания недостаточен.'),
            TextInput::make('credentials_token')->label('Токен / ключ доступа (зашифрован)')
                ->password()->revealable(false)->maxLength(8000)
                ->helperText('Оставьте пустым, чтобы не менять существующий ключ. Он никогда не отображается обратно.'),
            Toggle::make('enabled')->label('Активировать источник')->default(false)
                ->helperText('Оставьте выключенным для ручного предпросмотра. Этот переключатель управляет автоматической интеграцией, а не кнопкой «Получить данные».') ,
        ];
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function sourceData(array $data): array
    {
        $token = trim((string) ($data['credentials_token'] ?? ''));
        unset($data['credentials_token']);
        if ($token !== '') {
            $data['credentials'] = ['token' => $token];
        }

        return $data;
    }

    /** @return array<string,mixed> */
    private function state(VenueIntegrationSource $source): array
    {
        return [
            'name' => $source->name,
            'adapter_key' => $source->adapter_key,
            'external_id' => $source->external_id,
            'endpoint_url' => $source->endpoint_url,
            'priority' => $source->priority,
            'capabilities' => $source->capabilities ?? [],
            'court_ids' => $source->courtMappings()->pluck('venue_court_id')->all(),
            'permission_status' => $source->permission_status,
            'permission_reference' => $source->permission_reference,
            'credentials_token' => '', // never decrypt and show a stored key
            'enabled' => $source->enabled,
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Источник')->searchable(),
                TextColumn::make('adapter_key')->label('Адаптер'),
                TextColumn::make('permission_status')->label('Доступ')->badge(),
                IconColumn::make('enabled')->label('Включён')->boolean(),
                TextColumn::make('visit_refresh_last_success')->label('Последнее обновление')
                    ->state(fn (VenueIntegrationSource $record): ?string => VenueCourtExternalScheduleImport::query()
                        ->where('venue_integration_source_id', $record->id)->with('snapshot')->first()
                        ?->snapshot?->observed_at?->setTimezone(config('app.timezone'))->format('d.m.Y H:i'))
                    ->placeholder('—')->toggleable(),
                TextColumn::make('visit_refresh_status')->label('Фоновое обновление')
                    ->state(function (VenueIntegrationSource $record): string {
                        $import = VenueCourtExternalScheduleImport::query()
                            ->where('venue_integration_source_id', $record->id)->with(['source.integration', 'snapshot', 'court'])->first();
                        $service = app(\App\Modules\VenueIntegration\Application\Services\VisitScheduleRefresh::class);
                        if ($import === null || ! $service->eligible($import)) {
                            return 'Отключено';
                        }
                        $state = $service->forVenue((int) $import->venue_id, (int) $import->venue_court_id)[$import->venue_court_id]['state'] ?? 'disabled';

                        return match ($state) {
                            'cached' => 'Актуально',
                            'updating' => 'Обновляется',
                            'failed' => 'Ошибка обновления',
                            'stale' => 'Требуется обновление',
                            default => 'Отключено',
                        };
                    })->toggleable(),
                TextColumn::make('priority')->label('Приоритет'),
                TextColumn::make('version')->label('Версия'),
            ])
            ->emptyStateHeading('Источников нет')
            ->emptyStateDescription('Сначала создайте конфигурацию выше, затем добавьте источники и свяжите их с залами.')
            ->headerActions([
                Action::make('refreshAllSources')->label('Обновить все источники')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => $this->canExecute())
                    ->requiresConfirmation()
                    ->modalHeading('Обновить внешние расписания площадки')
                    ->modalDescription('Обновляются только уже применённые источники FindSport с разрешённым доступом. Новые источники сначала применяются вручную. Свежие данные повторно не запрашиваются.')
                    ->action(function (): void {
                        abort_unless($this->canExecute(), 403);
                        $venue = $this->getOwnerRecord();
                        $imports = VenueCourtExternalScheduleImport::query()
                            ->where('venue_id', $venue->id)->with('court', 'source')->get();
                        $counts = [];
                        foreach ($imports as $import) {
                            if ($import->court === null || $import->source === null) {
                                continue;
                            }
                            $state = app(FindSportOnDemandRefresh::class)->forCourt($import->court)['state'];
                            $counts[$state] = ($counts[$state] ?? 0) + 1;
                        }
                        $total = $venue->integrationSources()->count();
                        $skipped = max(0, $total - array_sum($counts))
                            + ($counts['not_configured'] ?? 0) + ($counts['disabled'] ?? 0);
                        $failed = $counts['failed'] ?? 0;
                        $notification = Notification::make()->title('Обновление источников завершено')
                            ->body('Обновлено: '.($counts['updated'] ?? 0)
                                .'. Уже актуальны: '.($counts['cached'] ?? 0)
                                .'. В процессе: '.($counts['updating'] ?? 0)
                                .'. Пропущено: '.$skipped.'. Ошибок: '.$failed.'.');
                        ($failed > 0 || $skipped > 0 ? $notification->warning() : $notification->success())->send();
                    }),
                Action::make('createIntegrationSource')->label('Добавить источник')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => $this->canManage()
                        && $this->getOwnerRecord()->integrations()->exists())
                    ->modalHeading('Новый источник расписания или цен')
                    ->schema($this->fields())
                    ->action(function (array $data): void {
                        abort_unless($this->canManage(), 403);
                        $config = $this->getOwnerRecord()->integrations()->firstOrFail();
                        app(VenueIntegrationManager::class)->saveSource(
                            $config, auth('web')->user(), $this->sourceData($data),
                        );
                        Notification::make()->success()->title('Источник сохранён как черновик')->send();
                    }),
            ])
            ->recordActions([
                Action::make('previewFindSport')->label('Получить данные')
                    ->icon('heroicon-o-eye')
                    ->visible(fn (VenueIntegrationSource $record): bool => $this->canExecute()
                        && $record->adapter_key === 'api'
                        && str_starts_with((string) $record->endpoint_url, 'https://findsport.ru/playground/'))
                    ->modalHeading('FindSport — read-only предпросмотр')
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalContent(function (VenueIntegrationSource $record): View {
                        abort_unless($this->canExecute(), 403);

                        try {
                            $report = app(FindSportReadOnlyAdapter::class)->preview(
                                $record, auth('web')->user(),
                            );
                            $error = null;
                        } catch (\Throwable $exception) {
                            report($exception);
                            $report = null;
                            $error = $exception->getMessage();
                        }

                        return view(
                            'filament.backoffice.venue-integrations.findsport-preview',
                            compact('report', 'error'),
                        );
                    }),
                Action::make('saveFindSportSnapshot')->label('Сохранить снимок')
                    ->icon('heroicon-o-circle-stack')
                    ->visible(fn (VenueIntegrationSource $record): bool => $this->canExecute()
                        && $record->adapter_key === 'api'
                        && str_starts_with((string) $record->endpoint_url, 'https://findsport.ru/playground/'))
                    ->requiresConfirmation()
                    ->modalHeading('Сохранить наблюдаемое расписание')
                    ->modalDescription('Данные FindSport будут сохранены отдельным историческим снимком. Время работы, цены, существующие заявки и бронирования MSKBA не меняются. Автоматический опрос не запускается.')
                    ->action(function (VenueIntegrationSource $record): void {
                        abort_unless($this->canExecute(), 403);
                        try {
                            $report = app(FindSportReadOnlyAdapter::class)->preview(
                                $record, auth('web')->user(),
                            );
                            $snapshot = app(ExternalAvailabilitySnapshotRecorder::class)->record(
                                $record, auth('web')->user(), $report,
                            );
                            Notification::make()->success()
                                ->title("Снимок #{$snapshot->id} сохранён")
                                ->body($snapshot->complete ? 'Все семь дней полные.' : 'Снимок частичный: неизвестные интервалы сохранены отдельно.')
                                ->send();
                        } catch (\Throwable $exception) {
                            report($exception);
                            Notification::make()->danger()
                                ->title('Не удалось сохранить снимок')
                                ->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('applyFindSportSnapshot')->label('Применить к расписанию MSKBA')
                    ->icon('heroicon-o-arrow-down-on-square')
                    ->color('warning')
                    ->visible(fn (VenueIntegrationSource $record): bool => $this->canExecute()
                        && config('venue_integrations.apply_findsport_native_enabled', false)
                        && $record->adapter_key === 'api'
                        && \App\Modules\VenueIntegration\Application\Services\FindSportSourceIdentity::matches($record)
                        && ExternalAvailabilitySnapshot::query()
                            ->where('venue_integration_source_id', $record->id)
                                ->where('parser_version', '!=', \App\Modules\VenueIntegration\Application\Services\ScopedFindSportReconciliation::PARSER)->exists())
                    ->requiresConfirmation()
                    ->modalHeading('Перезаписать расписание связанного зала?')
                    ->modalDescription('Последний полный снимок FindSport заменит часы работы, исключения по датам и цены связанного зала. Если зал единственный, обновятся также часы площадки. Занятые интервалы станут недоступны для бронирования. Мероприятия и бронирования сохраняются.')
                    ->action(function (VenueIntegrationSource $record): void {
                        abort_unless($this->canExecute(), 403);
                        try {
                            $snapshot = ExternalAvailabilitySnapshot::query()
                                ->where('venue_integration_source_id', $record->id)
                                ->where('parser_version', '!=', \App\Modules\VenueIntegration\Application\Services\ScopedFindSportReconciliation::PARSER)
                                ->orderByDesc('observed_at')->orderByDesc('id')
                                ->firstOrFail();
                            $import = app(ApplyFindSportSnapshotToNativeSchedule::class)->apply(
                                $record, $snapshot, auth('web')->user(),
                            );
                            Notification::make()->success()
                                ->title("Снимок #{$snapshot->id} применён к залу MSKBA")
                                ->body("Зал #{$import->venue_court_id}, период {$import->first_date->toDateString()} — {$import->last_date->toDateString()}. Часы, цены и занятость обновлены.")
                                ->send();
                        } catch (\Throwable $exception) {
                            report($exception);
                            Notification::make()->danger()
                                ->title('Не удалось применить снимок')
                                ->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('viewFindSportSnapshot')->label('Сохранённые данные')
                    ->icon('heroicon-o-archive-box')
                    ->visible(fn (VenueIntegrationSource $record): bool => $this->canExecute()
                        && ExternalAvailabilitySnapshot::query()
                            ->where('venue_integration_source_id', $record->id)->exists())
                    ->modalHeading('История наблюдений FindSport')
                    ->modalWidth('7xl')
                    ->modalSubmitAction(false)
                    ->modalContent(function (VenueIntegrationSource $record): View {
                        abort_unless($this->canExecute(), 403);

                        $history = ExternalAvailabilitySnapshot::query()
                            ->where('venue_integration_source_id', $record->id)
                            ->orderByDesc('observed_at')->orderByDesc('id')
                            ->limit(10)->get();
                        $latest = $history->first();
                        $latest?->load(['slots' => fn ($query) => $query->orderBy('starts_at')]);

                        $appliedImport = VenueCourtExternalScheduleImport::query()
                            ->where('venue_integration_source_id', $record->id)->first();

                        return view('filament.backoffice.venue-integrations.findsport-snapshots',
                            compact('history', 'latest', 'appliedImport'));
                    }),
                Action::make('editIntegrationSource')->label('Изменить')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => $this->canManage())
                    ->modalHeading('Настройки источника')
                    ->schema($this->fields())
                    ->fillForm(fn (VenueIntegrationSource $record): array => $this->state($record))
                    ->action(function (VenueIntegrationSource $record, array $data): void {
                        abort_unless($this->canManage(), 403);
                        $config = $this->getOwnerRecord()->integrations()->firstOrFail();
                        app(VenueIntegrationManager::class)->saveSource(
                            $config, auth('web')->user(), $this->sourceData($data), $record,
                        );
                        Notification::make()->success()->title('Источник обновлён')->send();
                    }),
            ]);
    }
}
