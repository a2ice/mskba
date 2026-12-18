<?php

namespace App\Filament\Backoffice\Resources\Venues;

use App\Filament\Backoffice\Resources\Venues\Pages\CreateVenue;
use App\Filament\Backoffice\Resources\Venues\Pages\EditVenue;
use App\Filament\Backoffice\Resources\Venues\Pages\EditVenueTariffs;
use App\Filament\Backoffice\Resources\Venues\Pages\EditVenueScheduleStudio;
use App\Filament\Backoffice\Resources\Venues\Pages\EditVenueCourtVisual;
use App\Filament\Backoffice\Resources\Venues\Pages\ListVenues;
use App\Filament\Backoffice\Resources\Venues\Support\VenueRentalPolicyEditor;
use App\Filament\Backoffice\Resources\Venues\Support\VenueTariffModal;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\CourtsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\ContactsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\PricingRulesRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueRentalBookingsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueRentalInterestsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\SpecialTermsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationSourcesRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueIntegrationAuditRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\CommissionAgentsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\CommercialMembershipsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\CourtCommissionsRelationManager;
use App\Filament\Backoffice\Resources\Venues\RelationManagers\PhotosRelationManager;
use App\Modules\Rewards\Application\Services\VenueRentalCashbackSettings;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Location\Domain\Models\MetroStation;
use App\Modules\Location\Domain\Models\City;
use App\Modules\Location\Domain\Models\District;
use App\Modules\Venue\Domain\Enums\VenueCourtEnvironmentEnum;
use App\Modules\Venue\Domain\Enums\VenueSurfaceTypeEnum;
use App\Modules\Venue\Domain\Enums\VenueMarkingConditionEnum;
use App\Modules\Venue\Domain\Enums\VenueOperationalStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Modules\Venue\Domain\Models\Amenity;
use App\Modules\Venue\Domain\Models\Venue;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Filters\Filter;
use Filament\Notifications\Notification;
use App\Modules\Venue\Application\UseCases\BackofficeVenueModerationHandler;
use App\Modules\Venue\Application\UseCases\UpdateVenueStatusHandler;
use App\Modules\Venue\Application\UseCases\BulkChangeVenueDeletionStateHandler;
use App\Modules\Venue\Application\UseCases\BulkUpdateVenueStatusHandler;
use App\Modules\Moderation\Domain\Enums\ModerationRequestStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class VenueResource extends Resource
{
    protected static ?string $model = Venue::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Площадки';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';
    protected static ?int $navigationSort = 1;
    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string { return 'Площадки'; }
    public static function getModelLabel(): string { return 'площадка'; }
    public static function getPluralModelLabel(): string { return 'площадки'; }

    public static function authorized(): bool
    {
        $user = auth('web')->user();

        return $user !== null
            && app(BackofficePermissionManager::class)->allows($user, Permission::BACKOFFICE_ACCESS)
            && app(BackofficePermissionManager::class)->allows($user, Permission::BACKOFFICE_VENUE_MANAGE);
    }

    public static function canViewAny(): bool { return self::authorized(); }
    public static function canView(Model $record): bool { return $record instanceof Venue && self::authorized(); }
    public static function canCreate(): bool { return self::authorized(); }
    public static function canEdit(Model $record): bool { return $record instanceof Venue && ! $record->trashed() && self::authorized(); }
    public static function canManageBanner(): bool
    {
        $user = auth('web')->user();

        return $user instanceof User && self::authorized()
            && app(\App\Modules\Identity\Application\Services\UserOperationalPermissionChecker::class)
                ->allows($user, Permission::EDIT_VENUE_BANNERS);
    }

    public static function canDelete(Model $record): bool { return self::canEdit($record); }
    public static function canRestore(Model $record): bool { return $record instanceof Venue && $record->trashed() && self::authorized(); }
    public static function canDeleteAny(): bool { return false; }
    public static function canForceDelete(Model $record): bool { return false; }
    public static function canForceDeleteAny(): bool { return false; }

    private static function options(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn ($case): array => [$case->value => $case->label()])->all();
    }

    private static function rentalSaveAction(string $section): SchemaActions
    {
        $actions = [
            Action::make('saveRental'.ucfirst($section))
                ->label($section === 'all' ? 'Сохранить всё по аренде' : 'Сохранить')
                ->action(fn (EditVenue $livewire) => $livewire->saveRentalSection($section)),
        ];

        if (in_array($section, ['access', 'prices', 'limits', 'all'], true)) {
            $actions[] = Action::make('applyRental'.ucfirst($section))
                ->label('Сохранить и применить для залов')
                ->color('gray')
                ->disabled(fn (EditVenue $livewire): bool => $livewire->rentalCourtApplyReason($section) !== null)
                ->tooltip(fn (EditVenue $livewire): ?string => $livewire->rentalCourtApplyReason($section))
                ->extraAttributes(fn (EditVenue $livewire): array => [
                    'data-rental-apply' => $section,
                    'title' => $livewire->rentalCourtApplyReason($section),
                ])
                ->modalHeading('Применение настроек для залов')
                ->modalDescription('Вы уверены, что хотите применить следующие изменения для залов?')
                ->modalSubmitActionLabel('Применить')
                ->stickyModalHeader()
                ->stickyModalFooter()
                ->fillForm(fn (EditVenue $livewire): array => $livewire->prepareRentalCourtPreview($section))
                ->schema([
                    CheckboxList::make('court_ids')
                        ->label('Залы и изменения')
                        ->options(fn (EditVenue $livewire): array => array_column($livewire->rentalCourtPreview['courts'] ?? [], 'name', 'id'))
                        ->descriptions(fn (EditVenue $livewire): array => collect($livewire->rentalCourtPreview['courts'] ?? [])
                            ->mapWithKeys(fn (array $court): array => [$court['id'] => collect($court['changes'])
                                ->map(fn (array $change): string => $change['label'].': '.$change['before_label'].' → '.$change['after_label'])
                                ->implode(' · ')])->all())
                        ->bulkToggleable()
                        ->live()
                        ->required()
                        ->minItems(1)
                        ->extraAttributes(['style' => 'max-height:300px;overflow-y:auto'])
                        ->helperText(fn (EditVenue $livewire): string => empty($livewire->rentalCourtPreview['courts'])
                            ? 'Нет индивидуальных параметров для применения. Используйте обычное сохранение.'
                            : 'Наследуемые настройки обновляются автоматически; они не включены в этот список.'),
                ])
                ->modalSubmitAction(fn (Action $action, EditVenue $livewire): Action => $action
                    ->disabled(fn (): bool => ! $livewire->hasRentalCourtSelection()))
                ->action(fn (EditVenue $livewire, array $data) => $livewire->applyRentalCourts($section, $data['court_ids']));
        }

        return SchemaActions::make($actions)->columnSpanFull();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Tabs::make('Площадка')->persistTabInQueryString()->tabs([
                Tab::make('Основное')->schema([
                    Section::make('Карточка площадки')->columns(2)->schema([
                        TextInput::make('name')->label('Название')->required()->minLength(3)->maxLength(255),
                        TextEntry::make('created_by_actor_id')->label('Кем добавлена')
                            ->state(fn (?Venue $record): string => self::creatorLabel($record))
                            ->visible(fn (?Venue $record): bool => $record !== null),
                        TextEntry::make('created_at')->label('Дата добавления')->dateTime('d.m.Y H:i')
                            ->visible(fn (?Venue $record): bool => $record !== null),
                        TextEntry::make('primary_manager_summary')->label('Главный ответственный')
                            ->state(fn (?Venue $record): string => self::primaryManagerLabel($record))
                            ->visible(fn (?Venue $record): bool => $record !== null),
                        Select::make('owner_user_id')->label('Ответственный за площадку')
                            ->default(fn (): ?int => auth('web')->user()?->canonical()->id)
                            ->visible(fn (?Venue $record): bool => $record === null)
                            ->searchable()->getSearchResultsUsing(fn (string $search): array => User::query()
                                ->whereNull('canonical_user_id')->whereLike('username', '%'.$search.'%')
                                ->limit(30)->get(['id', 'username'])
                                ->mapWithKeys(fn (User $user): array => [
                                    $user->id => $user->username ?: 'Пользователь #'.$user->id,
                                ])->all())
                            ->getOptionLabelUsing(function ($value): ?string {
                                $user = User::query()->whereKey($value)->first(['id', 'username']);

                                return $user?->username ?: ($user ? 'Пользователь #'.$user->id : null);
                            }),

                        TextInput::make('alias')->label('URL-алиас')->maxLength(255)
                            ->regex('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D')
                            ->helperText('Можно оставить пустым при создании — алиас будет сформирован автоматически. URL использует ID площадки.'),
                        Select::make('type')->label('Тип')->required()->options(self::options(VenueTypeEnum::class)),
                        Select::make('status')->label('Статус модерации')->required()->live()
                            ->options(function (?Venue $record): array {
                                $options = $record?->status === VenueStatusEnum::CONFIRMED
                                    ? [
                                        VenueStatusEnum::CONFIRMED->value => VenueStatusEnum::CONFIRMED->label(),
                                        VenueStatusEnum::BLOCKED->value => VenueStatusEnum::BLOCKED->label(),
                                    ] : [
                                        VenueStatusEnum::UNCONFIRMED->value => VenueStatusEnum::UNCONFIRMED->label(),
                                        VenueStatusEnum::BLOCKED->value => VenueStatusEnum::BLOCKED->label(),
                                    ];
                                if (($record === null || $record->status === VenueStatusEnum::UNCONFIRMED)
                                    && app(BackofficeVenueModerationHandler::class)
                                        ->canApproveImmediately(auth('web')->user())) {
                                    $options[VenueStatusEnum::CONFIRMED->value] = 'Подтверждён (через модерацию)';
                                }
                                return $options;
                            })
                            ->default(VenueStatusEnum::UNCONFIRMED->value)
                            ->helperText('Superadmin может выбрать «Подтверждён»: заявка и её одобрение будут записаны автоматически.'),
                        Toggle::make('is_published')->label('Показывать на сайте')
                            ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Управляет публикацией независимо от модерации и состояния работы. Выключение скрывает площадку из публичного каталога, карты, поиска и API. Данные и статус подтверждения сохраняются. Просмотр и управление доступны уполномоченным пользователям.')
                            ->default(true)->columnSpanFull(),
                        Textarea::make('status_info')->label('Комментарий к статусу и публикации')
                            ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Внутреннее пояснение для ответственных: почему площадка скрыта, ожидает уточнения данных, закрыта или заблокирована, а также основание смены статуса. История правок, автор и время фиксируются в журнале аудита. Комментарий не предназначен для публичного показа.')
                            ->maxLength(5000)->columnSpanFull(),
                        Select::make('operational_status')->label('Состояние работы')->required()
                            ->options(self::options(VenueOperationalStatusEnum::class))
                            ->default(VenueOperationalStatusEnum::ACTIVE->value),
                        Select::make('access_type')->label('Оплата доступа')->required()
                            ->options(['unknown' => 'Не указано', 'free' => 'Бесплатно', 'paid' => 'Платно'])
                            ->default('unknown'),
                        Toggle::make('requires_booking_approval')->label('Нужна предварительная запись')
                            ->default(false)->columnSpanFull(),
                        Textarea::make('short_description')->label('Краткое описание')->maxLength(500)->columnSpanFull(),
                        Textarea::make('full_description')->label('Полное описание')->maxLength(10000)->rows(9)
                            ->helperText('Поддерживается безопасный HTML, фото с лайтбоксом и сетки (content-gallery или d-flex flex-wrap gap-3). Кнопки ниже добавляют готовую разметку в поле. После добавления сохраните площадку.')
                            ->columnSpanFull(),
                        SchemaActions::make([
                            Action::make('insertVenueDescriptionPhotos')
                                ->label('Добавить фото / галерею')->icon('heroicon-o-photo')
                                ->modalHeading('Фото для полного описания')
                                ->modalDescription('Загрузите от 1 до 8 фото. Для нескольких снимков будет создана адаптивная сетка. Клик по превью откроет лайтбокс.')
                                ->schema([
                                    FileUpload::make('images')->label('Фотографии')
                                        ->required()->image()->multiple()->maxFiles(8)
                                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                        ->maxSize(10240)->storeFiles(false),
                                    TextInput::make('alt_text')->label('Подпись к фото (alt)')
                                        ->default('Фото площадки')->maxLength(180),
                                ])
                                ->action(function (array $data, Get $schemaGet, Set $schemaSet): void {
                                    abort_unless(self::authorized(), 403);
                                    $files = $data['images'] ?? [];
                                    if (! is_array($files) || $files === [] || count($files) > 8) {
                                        throw ValidationException::withMessages(['images' => 'Выберите от 1 до 8 изображений.']);
                                    }
                                    foreach ($files as $file) {
                                        if (! $file instanceof UploadedFile) {
                                            throw ValidationException::withMessages(['images' => 'Файл изображения не получен.']);
                                        }
                                    }

                                    $label = trim((string) ($data['alt_text'] ?? '')) ?: 'Фото площадки';
                                    $paths = [];
                                    $items = [];
                                    foreach (array_values($files) as $index => $file) {
                                        $path = $file->storePublicly('venues/descriptions', 'public');
                                        if (! is_string($path) || $path === '') {
                                            foreach ($paths as $stored) Storage::disk('public')->delete($stored);
                                            throw ValidationException::withMessages(['images' => 'Не удалось сохранить изображение.']);
                                        }
                                        $paths[] = $path;
                                        $url = e(Storage::disk('public')->url($path));
                                        $alt = e($label.(count($files) > 1 ? ' '.($index + 1) : ''));
                                        $items[] = '<a href="'.$url.'" class="content-lightbox" data-venue-lightbox="venue-photos">'
                                            .'<img src="'.$url.'" alt="'.$alt.'"></a>';
                                    }
                                    $snippet = count($items) > 1
                                        ? '<div class="content-gallery d-flex flex-wrap gap-3">'."\n".implode("\n", $items)."\n</div>"
                                        : $items[0];
                                    $existing = trim((string) $schemaGet('full_description'));
                                    $combined = $existing === '' ? $snippet : $existing."\n".$snippet;
                                    if (mb_strlen($combined) > 10000) {
                                        foreach ($paths as $stored) Storage::disk('public')->delete($stored);
                                        throw ValidationException::withMessages(['full_description' => 'Полное описание превышает 10 000 символов.']);
                                    }
                                    $schemaSet('full_description', $combined);
                                    Notification::make()->success()->title('Фото вставлены в описание')
                                        ->body('Сохраните площадку, чтобы опубликовать изменения.')->send();
                                }),
                            Action::make('insertVenueDescriptionAction')
                                ->label('Добавить ссылку / действие')->icon('heroicon-o-link')
                                ->modalHeading('Ссылка в описании')
                                ->schema([
                                    Select::make('kind')->label('Действие')->required()->default('rental')
                                        ->options([
                                            'rental' => 'Открыть аренду площадки',
                                            'play' => 'Открыть «Хочу здесь играть»',
                                            'link' => 'Обычная ссылка',
                                        ])->live(),
                                    TextInput::make('text')->label('Текст ссылки')->required()->maxLength(120),
                                    TextInput::make('url')->label('Адрес ссылки (https:// или /путь)')
                                        ->visible(fn (Get $get): bool => $get('kind') === 'link')
                                        ->required(fn (Get $get): bool => $get('kind') === 'link')->maxLength(2048),
                                ])
                                ->action(function (array $data, Get $schemaGet, Set $schemaSet): void {
                                    abort_unless(self::authorized(), 403);
                                    $text = trim((string) ($data['text'] ?? ''));
                                    if ($text === '') {
                                        throw ValidationException::withMessages(['text' => 'Укажите текст ссылки.']);
                                    }
                                    $kind = $data['kind'] ?? '';
                                    if ($kind === 'rental') {
                                        $snippet = '<a href="#app-venue-schedule" data-venue-rental-open="1">'.e($text).'</a>';
                                    } elseif ($kind === 'play') {
                                        $snippet = '<a href="#app-venue-about" data-venue-play-open="1">'.e($text).'</a>';
                                    } elseif ($kind === 'link') {
                                        $url = trim((string) ($data['url'] ?? ''));
                                        if (! preg_match('~^(?:https?://|/(?!/))~i', $url)) {
                                            throw ValidationException::withMessages(['url' => 'Используйте адрес https:// или путь с /.']);
                                        }
                                        $snippet = '<a href="'.e($url).'">'.e($text).'</a>';
                                    } else {
                                        throw ValidationException::withMessages(['kind' => 'Выберите действие.']);
                                    }
                                    $existing = trim((string) $schemaGet('full_description'));
                                    $combined = $existing === '' ? $snippet : $existing."\n".$snippet;
                                    if (mb_strlen($combined) > 10000) {
                                        throw ValidationException::withMessages(['full_description' => 'Полное описание превышает 10 000 символов.']);
                                    }
                                    $schemaSet('full_description', $combined);
                                    Notification::make()->success()->title('Ссылка добавлена в описание')
                                        ->body('Сохраните площадку, чтобы опубликовать изменения.')->send();
                                }),
                        ])->columnSpanFull(),
                        TextInput::make('tags_text')->label('Теги')->maxLength(1000)->columnSpanFull()
                            ->helperText('Через запятую. Связанные теги сохраняются в стандартной таблице площадки.'),
                        Select::make('banner_display_mode')
                            ->label('Размещение баннера')
                            ->options([
                                'top' => 'Широкая плашка над содержимым',
                                'background' => 'Фиксированный фон на всю страницу',
                            ])
                            ->default('top')->required()->live()
                            ->visible(fn (): bool => self::canManageBanner())
                            ->dehydrated(fn (): bool => self::canManageBanner())
                            ->helperText('Настройка относится только к странице этой площадки и не меняет изображения галереи.')
                            ->columnSpanFull(),
                        TextInput::make('banner_overlay_color')
                            ->label('Наложение поверх фонового баннера (CSS)')
                            ->default('rgba(0,0,0,0.5)')
                            ->visible(fn (Get $get): bool => self::canManageBanner() && $get('banner_display_mode') === 'background')
                            ->dehydrated(fn (): bool => self::canManageBanner())
                            ->helperText('Без проверки цвета: rgba(0,0,0,0.25), rgba(255,255,255,0.5), #ffffff80, linear-gradient(...).')
                            ->columnSpanFull(),
                        View::make('filament.backoffice.entity-banner')
                            ->visible(fn (?Venue $record): bool => $record !== null && self::canEdit($record) && self::canManageBanner())
                            ->columnSpanFull(),
                    ]),
                ]),
                Tab::make('Аренда')->icon('heroicon-o-calendar-days')
                    ->visible(fn (?Venue $record): bool => $record !== null
                        && app(VenueRentalPolicyEditor::class)->canManage($record))
                    ->schema([
                        View::make('filament.backoffice.venue-rental-navigation')->columnSpanFull(),
                        Section::make('Доступ и бронирование')
                            ->extraAttributes(['id' => 'venue-rental-access', 'data-venue-rental-section' => 'access'])
                            ->description(fn (?Venue $record): string => $record === null
                                ? '' : app(VenueRentalPolicyEditor::class)->description($record))
                            ->columns(2)
                            ->schema([
                                Toggle::make('rental_policy_enabled')
                                    ->label('Принимать заявки на аренду')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Включает приём заявок на аренду всех залов площадки, если разрешён общий механизм аренды. Выключение площадки имеет приоритет над залами.')
                                    ->default(false)->live(),
                                Toggle::make('occupancy_requires_confirmation')
                                    ->live()
                                    ->label('Занятость уточняется')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Включено: занятость требует подтверждения, принимаются запросы без резервирования. Выключено: без активной интеграции свободные по рабочему графику интервалы можно бронировать, если нет явной занятости или конфликта. Данные интеграций и явно неизвестные интервалы сохраняют приоритет.')
                                    ->default(false),
                                Toggle::make('rental_policy_requires_payment')
                                    ->label('Платная аренда')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Если включено, для каждого оплачиваемого слота применяется тариф. Зал может иметь собственное условие оплаты.')
                                    ->default(false)->live(),
                                Toggle::make('rental_policy_allows_whole')
                                    ->live()
                                    ->label('Разрешать аренду целиком')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Разрешает бронировать зал целиком. Фактическая доступность зависит от настроек выбранного зала.')
                                    ->default(true),
                                Toggle::make('rental_policy_allows_halves')
                                    ->label('Разрешать аренду половин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Разрешает раздельную аренду половин там, где зал физически поддерживает это и разрешил в своих настройках.')
                                    ->default(false)->live(),
                                self::rentalSaveAction('access'),
                            ]),
                        Section::make('Минимальные цены площадки')
                            ->extraAttributes(['id' => 'venue-rental-prices', 'data-venue-rental-section' => 'prices'])
                            ->description('Сумма указана за один шаг аренды, а не за день. Это нижняя граница цены каждого платного интервала и резервный тариф, если у слота нет собственной цены. Индивидуальные цены задаются для зала, дня недели или конкретной даты вручную либо при синхронизации. К комиссии и скидкам применяется итоговый тариф.')
                            ->columns(2)
                            ->schema([
                                TextInput::make('rental_policy_currency')
                                    ->live(debounce: 400)
                                    ->label('Валюта (ISO)')->required()->default('RUB')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Трёхбуквенный код валюты. RUB — российский рубль. Все цены на площадке и в залах используют эту валюту.')
                                    ->maxLength(3)->regex('/\A[A-Za-z]{3}\z/D'),
                                TextInput::make('rental_policy_whole_price_rub')
                                    ->live(debounce: 400)
                                    ->label('Весь зал — минимум за шаг, ₽')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Например, 500 ₽ при шаге 30 минут — минимум 500 ₽ за каждый получасовой слот; за 60 минут минимум 1000 ₽. Цена отдельного слота может быть выше.')
                                    ->required(fn (Get $get): bool => (bool) $get('rental_policy_requires_payment'))
                                    ->visible(fn (Get $get): bool => (bool) $get('rental_policy_requires_payment'))
                                    ->numeric()->minValue(0)->default('0'),
                                TextInput::make('rental_policy_half_price_rub')
                                    ->live(debounce: 400)
                                    ->label('Половина зала — минимум за шаг, ₽')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Независимый минимальный тариф за аренду одной половины зала. Задайте его, если хотя бы один зал допускает аренду половин.')
                                    ->required(fn (Get $get): bool => (bool) $get('rental_policy_requires_payment')
                                        && (bool) $get('rental_policy_allows_halves'))
                                    ->visible(fn (Get $get): bool => (bool) $get('rental_policy_requires_payment'))
                                    ->numeric()->minValue(0)
                                    ->helperText('Тариф сохраняется и при временном отключении аренды половин.'),
                                self::rentalSaveAction('prices'),
                            ]),
                        Section::make('Тарифная сетка площадки')
                            ->extraAttributes(['id' => 'venue-rental-tariffs', 'data-venue-rental-section' => 'tariffs'])
                            ->description('Общие тарифы по дням недели наследуются залами без своих цен. Редактор открывается здесь, без перехода на другую страницу.')
                            ->schema([
                                SchemaActions::make([VenueTariffModal::forVenue('venueTariffsFromRental')]),
                            ]),
                        Section::make('Время и ограничения')
                            ->extraAttributes(['id' => 'venue-rental-limits', 'data-venue-rental-section' => 'limits'])
                            ->columns(3)
                            ->schema([
                                TextInput::make('rental_policy_time_step_minutes')
                                    ->live(debounce: 400)
                                    ->label('Шаг аренды, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Минимальная единица тарификации и времени начала: например, при шаге 30 минут возможны слоты 10:00–10:30, 10:30–11:00.')
                                    ->integer()->numeric()->required()->minValue(5)->maxValue(240)->default(30),
                                TextInput::make('rental_policy_minimum_duration_minutes')
                                    ->live(debounce: 400)
                                    ->label('Минимальная длительность, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'На сколько минут минимум можно забронировать зал за одну заявку. Например, 60 минут — минимум два слота по 30 минут.')
                                    ->integer()->numeric()->required()->minValue(15)->maxValue(1440)->default(60),
                                TextInput::make('rental_policy_maximum_duration_minutes')
                                    ->live(debounce: 400)
                                    ->label('Максимальная длительность, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'На сколько минут максимум разрешено забронировать зал одной заявкой. 180 минут — три часа.')
                                    ->integer()->numeric()->required()->minValue(15)->maxValue(1440)->default(180),
                                TextInput::make('rental_policy_minimum_lead_time_minutes')
                                    ->live(debounce: 400)
                                    ->label('Минимальное время до начала, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'За сколько минут до начала аренды нужно подать заявку. При 120 минутах в 12:00 можно бронировать начало не раньше 14:00. Поставьте 0, чтобы разрешить ближайшие слоты.')
                                    ->integer()->numeric()->required()->minValue(0)->maxValue(525600)->default(120),
                                TextInput::make('rental_policy_maximum_advance_days')
                                    ->live(debounce: 400)
                                    ->label('Горизонт бронирования, дней')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Насколько далеко вперёд можно арендовать зал: 90 дней означает возможность выбирать даты в ближайшие 90 дней.')
                                    ->integer()->numeric()->required()->minValue(1)->maxValue(730)->default(90),
                                TextInput::make('rental_policy_quote_validity_minutes')
                                    ->live(debounce: 400)
                                    ->label('Срок действия расчёта, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'На сколько минут фиксируется рассчитанная сервером цена и условия заявки. После истечения срока стоимость нужно пересчитать. Это не удержание свободного слота.')
                                    ->integer()->numeric()->required()->minValue(1)->maxValue(120)->default(15),
                                self::rentalSaveAction('limits'),
                            ]),
                        Section::make('Удержание и оплата')
                            ->extraAttributes(['id' => 'venue-rental-hold', 'data-venue-rental-section' => 'hold'])
                            ->columns(2)
                            ->schema([
                                TextInput::make('rental_policy_hold_duration_minutes')
                                    ->label('Срок резерва, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Время удержания слота с момента подтверждения резерва. Оплата доступна до его окончания и не продлевает резерв. Внешний подтверждённый срок может быть короче.')
                                    ->integer()->numeric()->required()->minValue(1)->maxValue(1440)->default(30),
                                Toggle::make('rental_policy_allows_hold_extension')
                                    ->label('Разрешать продление удержания')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Разрешает одобренное продление временной резервации слота до её истечения.')
                                    ->default(false)->live(),
                                TextInput::make('rental_policy_maximum_hold_extension_minutes')
                                    ->label('Максимальное продление, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'На сколько минут максимум можно дополнительно продлить удержание одной заявки. Поле доступно при разрешённом продлении.')
                                    ->integer()->numeric()->minValue(1)->maxValue(1440)->default(30)
                                    ->visible(fn (Get $get): bool => (bool) $get('rental_policy_allows_hold_extension')),
                                TextInput::make('rental_policy_cancellation_before_minutes')
                                    ->label('Отмена не позднее, чем за, мин')
                                    ->hintIcon('heroicon-o-question-mark-circle', tooltip: 'Минимальный интервал между отменой и началом аренды. Например, 1440 минут — отменить можно не позднее чем за сутки. Пусто — стандартное правило.')
                                    ->integer()->numeric()->minValue(0)->maxValue(525600)
                                    ->helperText('Необязательно; пустое значение означает стандартное правило.'),
                                self::rentalSaveAction('hold'),
                            ]),
                        Section::make('Подтверждение внешнего холда и взаиморасчёты')
                            ->extraAttributes(['id' => 'venue-rental-settlement', 'data-venue-rental-section' => 'settlement'])
                            ->description('Для площадок с внешним расписанием подтверждение реального удержания обязательно перед внутренним холдом MSKBA и выставлением счёта. Срок задаётся одним полем выше.')
                            ->columns(2)
                            ->schema([
                                Toggle::make('rental_policy_external_hold_required')
                                    ->label('Требовать подтверждение внешнего холда')
                                    ->helperText('Счёт покупателю только после подтверждения слота агентом или через интеграцию.')
                                    ->default(false)->live(),
                                Select::make('rental_policy_hold_verification_method')
                                    ->label('Как проверен максимальный срок холда')
                                    ->options([
                                        'phone' => 'Телефон',
                                        'messenger' => 'Мессенджер',
                                        'provider' => 'Агрегатор',
                                        'contract' => 'Контракт',
                                        'other' => 'Другое',
                                    ])
                                    ->placeholder('Не уточнено')
                                    ->required(fn (Get $get): bool => (bool) $get('rental_policy_external_hold_required')),
                                Textarea::make('rental_policy_hold_verification_note')
                                    ->label('Основание и контакт проверки')
                                    ->helperText('Кто подтвердил максимальный срок и на каком основании. Дата и автор сохраняются автоматически при изменении.')
                                    ->rows(2)->maxLength(2000)->columnSpanFull()
                                    ->required(fn (Get $get): bool => (bool) $get('rental_policy_external_hold_required')),
                                Toggle::make('rental_policy_buyer_postpay_allowed')
                                    ->label('Разрешить постоплату покупателя')
                                    ->default(false),
                                Toggle::make('rental_policy_agent_portal_postpay_allowed')
                                    ->label('Разрешить постоплату агента перед MSKBA')
                                    ->default(false),
                                Toggle::make('rental_policy_portal_venue_postpay_allowed')
                                    ->label('Разрешить постоплату MSKBA площадке')
                                    ->default(false),
                                Toggle::make('rental_policy_agent_portal_self_attestation_allowed')
                                    ->label('Доверенное подтверждение оплаты агентом для MSKBA')
                                    ->helperText('Даёт агенту право подтверждать расчёт по согласованным условиям. По умолчанию выключено.')
                                    ->default(false),
                                self::rentalSaveAction('settlement'),
                            ]),
                        self::rentalSaveAction('all'),
                    ]),
                Tab::make('Кешбэк')->icon('heroicon-o-gift')
                    ->visible(fn (?Venue $record): bool => $record !== null
                        && app(VenueRentalCashbackSettings::class)->canManage())
                    ->schema([
                        Section::make('Кешбэк за аренду')
                            ->description(fn (): string => app(VenueRentalCashbackSettings::class)->globalDescription())
                            ->columns(2)
                            ->schema([
                                Select::make('cashback_mode')
                                    ->label('Начисление для этой площадки')
                                    ->options([
                                        'inherit' => 'Наследовать общую ставку',
                                        'disabled' => 'Отключить для площадки',
                                        'custom' => 'Собственная сумма',
                                    ])
                                    ->default('inherit')->required()->native(false)->live()
                                    ->helperText('По умолчанию отдельная запись не создаётся. Глобальное выключение имеет приоритет.'),
                                TextInput::make('cashback_amount_rub')
                                    ->label('Сумма бонусов за аренду, ₽')
                                    ->numeric()->step('0.01')->minValue(0)->maxValue(10000000)
                                    ->required(fn (Get $get): bool => $get('cashback_mode') === 'custom')
                                    ->visible(fn (Get $get): bool => $get('cashback_mode') === 'custom')
                                    ->helperText('0 ₽ — начисление отсутствует; пустое значение не означает наследование.'),
                            ]),
                    ]),
                Tab::make('Контракты')->icon('heroicon-o-document-text')
                    ->visible(fn (?Venue $record): bool => $record !== null
                        && \App\Filament\Backoffice\Resources\Contracts\ContractResource::canViewAny())
                    ->schema([
                        Section::make('Ответственные и авторство')->columns(2)->schema([
                            TextEntry::make('contracts_creator_summary')->label('Кем добавлена')
                                ->state(fn (?Venue $record): string => self::creatorLabel($record)),
                            TextEntry::make('contracts_primary_manager_summary')->label('Главный ответственный')
                                ->state(fn (?Venue $record): string => self::primaryManagerLabel($record)),
                        ]),
                        SchemaActions::make([
                            \Filament\Actions\Action::make('createVenueContract')->label('Добавить контракт')
                                ->icon('heroicon-o-plus')->modalHeading('Новый контракт площадки')
                                ->visible(fn (?Venue $record): bool => $record !== null && self::canEdit($record)
                                    && app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class)->canCreate())
                                ->schema(fn (Venue $record): array => \App\Filament\Backoffice\Resources\Contracts\ContractResource::creationFields($record->id))
                                ->action(function (Venue $record, array $data): void {
                                    abort_unless(self::canEdit($record), 403);
                                    app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class)->create([
                                        ...$data, 'scope_type' => 'venue', 'scope_id' => $record->id,
                                    ]);
                                    \Filament\Notifications\Notification::make()->success()->title('Контракт создан')->send();
                                }),
                            \Filament\Actions\Action::make('assignPrimaryManager')->label('Назначить главного ответственного')
                                ->icon('heroicon-o-user-plus')
                                ->visible(fn (?Venue $record): bool => $record !== null && self::canEdit($record)
                                    && $record->canonical_venue_id === null && $record->allowsOperationalChanges()
                                    && app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class)->canCreate()
                                    && ! app(\App\Modules\Venue\Application\Services\VenueMembershipAccess::class)->hasActivePrimaryManager($record))
                                ->modalDescription('Назначение не подтверждает юридическое владение площадкой. Другому пользователю будет отправлено приглашение.')
                                ->schema([
                                    Select::make('user_id')->label('Подтверждённый пользователь')->required()->searchable()
                                        ->getSearchResultsUsing(fn (string $search): array => \App\Modules\Identity\Domain\Models\User::query()
                                            ->whereNull('canonical_user_id')->where('status', 'confirmed')
                                            ->whereLike('username', '%'.$search.'%')->limit(30)->pluck('username', 'id')->all())
                                        ->getOptionLabelUsing(fn ($value): ?string => \App\Modules\Identity\Domain\Models\User::query()->find($value)?->username),
                                    Textarea::make('change_reason')->label('Основание назначения')->required()->minLength(5)->maxLength(2000),
                                ])
                                ->action(function (Venue $record, array $data): void {
                                    abort_unless(self::canEdit($record)
                                        && app(\App\Modules\Contract\Application\Services\BackofficeContractEditor::class)->canCreate(), 403);
                                    \Illuminate\Support\Facades\DB::transaction(function () use ($record, $data): void {
                                        $venue = Venue::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                                        abort_unless(self::canEdit($venue) && $venue->canonical_venue_id === null && $venue->allowsOperationalChanges(), 403);
                                        $issuer = auth('web')->user()->canonical();
                                        $target = \App\Modules\Identity\Domain\Models\User::query()->findOrFail($data['user_id']);
                                        $member = app(\App\Modules\Contract\Application\Services\EntityContractManager::class)
                                            ->grantOwner(\App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE,
                                                $venue->id, $target, $issuer, 'Главный ответственный за площадку «'.$venue->name.'»');
                                        \Illuminate\Support\Facades\DB::table('contract_change_logs')->insert([
                                            'contract_id' => $member->contract_id, 'changed_by_user_id' => $issuer->id,
                                            'action' => 'created', 'reason' => trim($data['change_reason']),
                                            'before' => json_encode([]),
                                            'after' => json_encode(['scope_type' => 'venue', 'scope_id' => $venue->id,
                                                'user_id' => $member->user_id, 'access_level' => $member->access_level,
                                                'invitation_status' => $member->invitation_status?->value], JSON_UNESCAPED_UNICODE),
                                            'created_at' => now(),
                                        ]);
                                    });
                                    \Filament\Notifications\Notification::make()->success()->title('Назначение оформлено')->send();
                                }),
                        ]),
                        View::make('filament.backoffice.related-contracts')
                            ->viewData(['contractScope' => 'venue']),
                    ]),
                Tab::make('Адрес и метро')->schema([
                    Section::make('Адрес')
                        ->description('Адрес создаётся как отдельная Location/Address. Изменение адреса не переписывает адреса других объектов.')
                        ->columns(2)->schema([
                            Select::make('address_yandex_selection')
                                ->label('Полный адрес')
                                ->live()
                                ->placeholder('Начните вводить адрес')
                                ->searchable()
                                ->searchDebounce(400)
                                ->searchPrompt('Введите хотя бы три символа для поиска через Яндекс')
                                ->getSearchResultsUsing(fn (string $search): array =>
                                    app(VenueAddressAutocomplete::class)->search($search))
                                ->getOptionLabelUsing(fn (?string $value): ?string =>
                                    VenueAddressAutocomplete::label($value))
                                ->afterStateUpdated(function (?string $state, Set $set): void {
                                    foreach (VenueAddressAutocomplete::fields($state) as $name => $value) {
                                        $set($name, $value);
                                    }
                                })
                                ->dehydrated(false)
                                ->helperText('Выберите адрес из подсказок Яндекса — остальные поля заполнятся автоматически.')
                                ->columnSpanFull(),
                            Hidden::make('location_full_address'),
                            TextInput::make('raw_address')->label('Отображаемый адрес')->maxLength(1000)
                                ->helperText('Улица, дом и строение без индекса и города. Можно изменить вручную.')
                                ->columnSpanFull(),
                            TextInput::make('location_city')->label('Город')->maxLength(255),
                            Select::make('location_city_id')->label('Город из справочника')->searchable()
                                ->options(fn (): array => City::query()->orderBy('name')->pluck('name', 'id')->all()),
                            Select::make('location_district_id')->label('Район из справочника')->searchable()
                                ->options(fn (): array => District::query()->orderBy('name')->pluck('name', 'id')->all()),
                            TextInput::make('location_street')->label('Улица')->maxLength(255),
                            TextInput::make('location_building')->label('Дом / корпус')->maxLength(255),
                            TextInput::make('location_postal_code')->label('Индекс')->maxLength(32),
                            TextInput::make('location_latitude')->label('Широта')->numeric()->minValue(-90)->maxValue(90)
                                ->required(fn (Get $get): bool => $get('status') === VenueStatusEnum::CONFIRMED->value)
                                ->helperText('Обязательна для подтверждения площадки.'),
                            TextInput::make('location_longitude')->label('Долгота')->numeric()->minValue(-180)->maxValue(180)
                                ->required(fn (Get $get): bool => $get('status') === VenueStatusEnum::CONFIRMED->value)
                                ->helperText('Обязательна для подтверждения площадки.'),
                            Select::make('location_metro_ids')->label('Станции метро')->multiple()->searchable()
                                ->options(fn (): array => MetroStation::query()->orderBy('name')->pluck('name', 'id')->all())
                                ->columnSpanFull(),
                        ]),
                ]),
                Tab::make('Удобства')->schema([
                    Section::make('Игровые зоны / залы / корты')
                        ->description('Для каждой зоны выберите крытый зал или уличный корт и его оснащение.')
                        ->visible(fn (?Venue $record): bool => $record === null)
                        ->schema([
                            Repeater::make('initial_courts')->label('Залы и корты')
                                ->default([[
                                    'name' => 'Игровая зона 1',
                                    'environment' => null,
                                    'hoops_count' => 2,
                                    'amenity_ids' => [],
                                ]])->minItems(1)->maxItems(10)
                                ->addActionLabel('Добавить зал / корт')
                                ->schema([
                                    TextInput::make('name')->label('Название')->required()->minLength(2)->maxLength(120),
                                    Select::make('environment')->label('Тип игровой зоны')->required()
                                        ->options([
                                            VenueCourtEnvironmentEnum::INDOOR->value => 'Крытый зал',
                                            VenueCourtEnvironmentEnum::OUTDOOR->value => 'Уличный корт',
                                        ])->live()
                                        ->afterStateUpdated(fn (Set $set) => $set('amenity_ids', [])),
                                    Select::make('hoops_count')->label('Количество колец')->required()
                                        ->options([1 => '1', 2 => '2'])->default(2),
                                    Select::make('surface_type')->label('Покрытие')
                                        ->options(self::options(VenueSurfaceTypeEnum::class)),
                                    CheckboxList::make('amenity_ids')->label('Оснащение зоны')->columns(2)
                                        ->options(function (Get $get): array {
                                            $environment = $get('environment');
                                            if (! in_array($environment, ['indoor', 'outdoor'], true)) {
                                                return [];
                                            }

                                            return Amenity::query()->where('is_active', true)
                                                ->where('scope', 'court')
                                                ->whereIn('applies_to', ['all', $environment])
                                                ->orderBy('sort_order')->pluck('name', 'id')->all();
                                        })->columnSpanFull(),
                                ])->columns(2)->columnSpanFull(),
                        ]),
                    Section::make('Характеристики')->columns(2)->schema([
                        Select::make('characteristics.hoops_count')->label('Количество колец')
                            ->options([1 => '1', 2 => '2']),
                        Select::make('characteristics.hoops_condition')->label('Состояние колец')
                            ->options([1 => '1 — очень плохое', 2 => '2', 3 => '3', 4 => '4', 5 => '5 — отличное']),
                        Select::make('characteristics.surface_condition')->label('Состояние покрытия')
                            ->options([1 => '1 — очень плохое', 2 => '2', 3 => '3', 4 => '4', 5 => '5 — отличное']),
                        Select::make('characteristics.marking_condition')->label('Разметка')
                            ->options(self::options(VenueMarkingConditionEnum::class)),
                    ]),
                    Section::make('Общие удобства площадки')->schema([
                        CheckboxList::make('amenity_ids')->label('Общие удобства')->columns(2)
                            ->options(fn (): array => Amenity::query()->where('is_active', true)
                                ->where('scope', 'venue')
                                ->orderBy('sort_order')->pluck('name', 'id')->all()),
                    ]),
                ]),
                Tab::make('Расписание')->schema([
                    SchemaActions::make([\Filament\Actions\Action::make('scheduleStudio')
                        ->label('Расписание по датам')->icon('heroicon-o-calendar-days')
                        ->visible(fn (?Venue $record): bool => $record !== null && auth('web')->user() instanceof User
                            && app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows(auth('web')->user(), $record))
                        ->url(fn (Venue $record): string => self::getUrl('schedule-studio', ['record' => $record->id], panel: 'backoffice'))
                        ->openUrlInNewTab()]),

                    Section::make('На всю неделю')->schema([
                        TextInput::make('schedule_timezone')->label('Часовой пояс')
                            ->default(fn (): string => config('app.timezone'))->disabled()->dehydrated(false),
                        Repeater::make('weekly_default_intervals')->label('Интервалы работы')
                            ->defaultItems(0)->addActionLabel('Добавить интервал')
                            ->columns(2)->schema([
                                TimePicker::make('starts_at')->label('С')->seconds(false)->required(),
                                TimePicker::make('ends_at')->label('До')->seconds(false)->required()
                                    ->helperText('00:00 — конец текущего дня (24:00).'),
                            ])->columnSpanFull(),
                    ]),
                    Section::make('Исключения по дням недели')->schema([
                        Repeater::make('weekday_overrides')->label('Исключения')
                            ->defaultItems(0)->addActionLabel('Добавить день')
                            ->columns(2)->schema([
                                Select::make('day_of_week')->label('День недели')->required()
                                    ->options([1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс']),
                                Toggle::make('is_closed')->label('Выходной')->default(false)->live(),
                                Repeater::make('intervals')->label('Часы работы в этот день')
                                    ->defaultItems(0)->addActionLabel('Добавить интервал')
                                    ->visible(fn (Get $get): bool => ! (bool) $get('is_closed'))
                                    ->columns(2)->schema([
                                        TimePicker::make('starts_at')->label('С')->seconds(false)->required(),
                                        TimePicker::make('ends_at')->label('До')->seconds(false)->required()
                                    ->helperText('00:00 — конец текущего дня (24:00).'),
                                    ])->columnSpanFull(),
                            ])->columnSpanFull(),
                    ]),
                    Section::make('Исключения по датам')->schema([
                        Repeater::make('schedule_exceptions')->label('Исключения')->defaultItems(0)->addActionLabel('Добавить дату')
                            ->schema([
                                DatePicker::make('date')->label('Дата')->required(),
                                Toggle::make('is_closed')->label('Закрыта весь день')->default(false),
                                Repeater::make('intervals')->label('Часы работы в этот день')->defaultItems(0)->columns(2)
                                    ->schema([
                                        TimePicker::make('starts_at')->label('С')->seconds(false)->required(),
                                        TimePicker::make('ends_at')->label('До')->seconds(false)->required()
                                    ->helperText('00:00 — конец текущего дня (24:00).'),
                                    ]),
                            ]),
                    ]),
                    Section::make('Тарифы площадки по времени')
                        ->description('Общая тарифная сетка площадки. Залы наследуют её цены до собственных переопределений. Настройка открывается в попапе.')
                        ->schema([
                            SchemaActions::make([VenueTariffModal::forVenue('venueTariffsFromSchedule')]),
                        ]),
                ]),
            ]),
        ]);
    }

    private static function primaryManagerLabel(?Venue $venue): string
    {
        if ($venue === null) {
            return 'Не назначен';
        }
        $membership = app(\App\Modules\Venue\Application\Services\VenueMembershipAccess::class)
            ->primaryManagerMembership($venue);
        if ($membership === null) {
            return 'Не назначен';
        }
        $user = $membership->user;
        $name = $user?->username ?: 'Пользователь #'.$membership->user_id;
        $status = match ($membership->invitation_status?->value) {
            'accepted' => $user !== null && app(\App\Modules\Contract\Application\Services\EntityContractManager::class)
                ->isOwner($user, \App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum::VENUE, $venue->id)
                    ? null : 'нет действующих полномочий',
            'pending' => 'ожидает подтверждения',
            'declined' => 'приглашение отклонено',
            'revoked' => 'приглашение отозвано',
            default => 'статус подтверждения не указан',
        };

        return $name.($status ? ' · '.$status : '');
    }

    private static function creatorLabel(?Venue $venue): string
    {
        $actor = $venue?->creatorActor;
        if ($actor === null) {
            return 'Не указан';
        }

        return match ($actor->type) {
            \App\Modules\Identity\Domain\Enums\ActorTypeEnum::USER => $actor->user?->username
                ?: ('Пользователь #'.($actor->user_id ?? '—')),
            \App\Modules\Identity\Domain\Enums\ActorTypeEnum::GUEST => 'Гость',
            \App\Modules\Identity\Domain\Enums\ActorTypeEnum::SYSTEM => 'Система',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->with('creatorActor.user'))->columns([
            TextColumn::make('id')->label('ID')->sortable(),
            TextColumn::make('name')->label('Площадка')->searchable()->sortable(),
            TextColumn::make('type')->label('Тип')->formatStateUsing(
                fn ($state): string => $state instanceof VenueTypeEnum ? $state->label() : (VenueTypeEnum::tryFrom((string) $state)?->label() ?? '—')),
            TextColumn::make('status')->label('Статус')->badge()->formatStateUsing(
                fn ($state): string => $state instanceof VenueStatusEnum ? $state->label() : (VenueStatusEnum::tryFrom((string) $state)?->label() ?? '—')),
            TextColumn::make('is_published')->label('Публикация')->badge()
                ->formatStateUsing(fn ($state): string => $state ? 'Опубликована' : 'Скрыта')
                ->color(fn ($state): string => $state ? 'success' : 'gray'),
            TextColumn::make('raw_address')->label('Адрес')->limit(65)->searchable(),
            TextColumn::make('creatorActor.user.username')->label('Кем добавлена')
                ->state(fn (Venue $record): string => self::creatorLabel($record)),
            TextColumn::make('created_at')->label('Добавлена')->dateTime('d.m.Y H:i')->sortable()->toggleable(),
            TextColumn::make('updated_at')->label('Изменена')->dateTime('d.m.Y H:i')->sortable(),
        ])->filters([
            SelectFilter::make('type')->label('Тип')->options(self::options(VenueTypeEnum::class)),
            SelectFilter::make('status')->label('Статус')->options(self::options(VenueStatusEnum::class)),
            SelectFilter::make('is_published')->label('Публикация')->options([
                '1' => 'Опубликованные', '0' => 'Скрытые',
            ]),
            TrashedFilter::make()->label('Удалённые'),
            Filter::make('pending_moderation')->label('На модерации')
                ->query(fn (Builder $query): Builder => $query->whereHas('moderationRequests',
                    fn (Builder $requests): Builder => $requests->where(
                        'status', ModerationRequestStatusEnum::PENDING->value))),
        ])->defaultSort('id', 'desc')->recordActions([
            EditAction::make(),
            Action::make('approve_now')->label('Подтвердить')->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (Venue $record): bool => $record->status === VenueStatusEnum::UNCONFIRMED
                    && app(BackofficeVenueModerationHandler::class)->canApproveImmediately(auth('web')->user()))
                ->requiresConfirmation()
                ->action(function (Venue $record): void {
                    abort_unless(app(BackofficeVenueModerationHandler::class)
                        ->canApproveImmediately(auth('web')->user()), 403);
                    try {
                        app(BackofficeVenueModerationHandler::class)->approveImmediately($record, auth('web')->user());
                        Notification::make()->success()->title('Площадка подтверждена через модерацию')->send();
                    } catch (\InvalidArgumentException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
            Action::make('block')->label('Заблокировать')->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (Venue $record): bool => self::canEdit($record)
                    && $record->status !== VenueStatusEnum::BLOCKED)
                ->schema([Textarea::make('message')->label('Причина блокировки')->required()->maxLength(5000)])
                ->requiresConfirmation()
                ->action(function (Venue $record, array $data): void {
                    abort_unless(self::canEdit($record), 403);
                    app(UpdateVenueStatusHandler::class)->handle(
                        $record, VenueStatusEnum::BLOCKED, (string) $data['message']);
                    Notification::make()->success()->title('Площадка заблокирована')->send();
                }),
            Action::make('unblock')->label('Разблокировать')->icon('heroicon-o-lock-open')
                ->visible(fn (Venue $record): bool => self::canEdit($record)
                    && $record->status === VenueStatusEnum::BLOCKED)
                ->requiresConfirmation()
                ->action(function (Venue $record): void {
                    abort_unless(self::canEdit($record), 403);
                    app(UpdateVenueStatusHandler::class)->handle(
                        $record, VenueStatusEnum::UNCONFIRMED);
                    Notification::make()->success()->title('Площадка разблокирована')->send();
                }),
            DeleteAction::make()->requiresConfirmation(),
            RestoreAction::make(),
        ])->toolbarActions([
            BulkActionGroup::make([
                BulkAction::make('block_selected')->label('Заблокировать выбранные')
                    ->color('danger')->icon('heroicon-o-no-symbol')
                    ->schema([Textarea::make('message')->label('Причина')->required()->maxLength(5000)])
                    ->requiresConfirmation()
                    ->action(function (Collection $records, array $data): void {
                        abort_unless(self::authorized(), 403);
                        app(BulkUpdateVenueStatusHandler::class)->handle(
                            $records->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                            VenueStatusEnum::BLOCKED, (string) $data['message']);
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('unblock_selected')->label('Разблокировать выбранные')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        abort_unless(self::authorized(), 403);
                        app(BulkUpdateVenueStatusHandler::class)->handle(
                            $records->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                            VenueStatusEnum::UNCONFIRMED);
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('delete_selected')->label('Удалить выбранные')
                    ->color('danger')->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        abort_unless(self::authorized(), 403);
                        app(BulkChangeVenueDeletionStateHandler::class)->delete(
                            $records->pluck('id')->map(fn ($id): int => (int) $id)->all());
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('restore_selected')->label('Восстановить выбранные')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        abort_unless(self::authorized(), 403);
                        app(BulkChangeVenueDeletionStateHandler::class)->restore(
                            $records->pluck('id')->map(fn ($id): int => (int) $id)->all());
                    })->deselectRecordsAfterCompletion(),
            ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            CourtsRelationManager::class,
            ContactsRelationManager::class,
            PricingRulesRelationManager::class,
            SpecialTermsRelationManager::class,
            // A single first-level tab. EditVenue renders its three members
            // as native Filament second-level tabs (like Users → Roles & Rights).
            RelationGroup::make('Интеграции', [
                VenueIntegrationsRelationManager::class,
                VenueIntegrationSourcesRelationManager::class,
                VenueIntegrationAuditRelationManager::class,
            ])->icon('heroicon-o-arrow-path'),
            RelationGroup::make('Заявки', [
                VenueRentalBookingsRelationManager::class,
                VenueRentalInterestsRelationManager::class,
                \App\Filament\Backoffice\Resources\Venues\RelationManagers\VenueRentalPreRequestsRelationManager::class,
            ])->icon('heroicon-o-chat-bubble-left-right'),
            CommissionAgentsRelationManager::class,
            RelationGroup::make('Контракты', [
                \App\Filament\Backoffice\Resources\Venues\RelationManagers\ContractHistoryRelationManager::class,
                CommercialMembershipsRelationManager::class,
                \App\Filament\Backoffice\Resources\Venues\RelationManagers\AgentAgreementsRelationManager::class,
                \App\Filament\Backoffice\Resources\Venues\RelationManagers\AssignedManagersRelationManager::class,
            ])->icon('heroicon-o-document-text'),
            CourtCommissionsRelationManager::class,
            PhotosRelationManager::class,
            \App\Filament\Backoffice\Resources\Venues\RelationManagers\ReviewsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVenues::route('/'),
            'create' => CreateVenue::route('/create'),
            'edit' => EditVenue::route('/{record}/edit'),
            'tariffs' => EditVenueTariffs::route('/{record}/tariffs'),
            'schedule-studio' => EditVenueScheduleStudio::route('/{record}/schedule-studio'),
            'court-visual' => EditVenueCourtVisual::route('/{record}/court-visual'),
        ];
    }
}
