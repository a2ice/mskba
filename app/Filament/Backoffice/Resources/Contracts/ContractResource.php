<?php

namespace App\Filament\Backoffice\Resources\Contracts;

use App\Filament\Backoffice\Resources\Contracts\Pages\EditContract;
use App\Filament\Backoffice\Resources\Contracts\Pages\CreateContract;
use App\Filament\Backoffice\Resources\Contracts\Pages\ListContracts;
use App\Modules\Contract\Application\Services\BackofficeContractEditor;
use App\Modules\Contract\Application\Services\ContractMembershipPresenter;
use App\Modules\Contract\Domain\Enums\ContractFamilyEnum;
use App\Modules\Contract\Domain\Enums\ContractMembershipScopeTypeEnum as Scope;
use App\Modules\Contract\Domain\Enums\ContractStatusEnum;
use App\Modules\Contract\Domain\Models\Contract;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ContractResource extends Resource
{
    protected static ?string $model = Contract::class;
    protected static ?string $recordTitleAttribute = 'name';
    protected static string|\UnitEnum|null $navigationGroup = 'Аренда и документы';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';
    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string { return 'Контракты'; }
    public static function getModelLabel(): string { return 'контракт'; }
    public static function getPluralModelLabel(): string { return 'контракты'; }

    public static function canViewAny(): bool
    {
        return app(BackofficeContractEditor::class)->canView();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Contract && self::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Contract && app(BackofficeContractEditor::class)->canManage();
    }

    public static function canCreate(): bool { return app(BackofficeContractEditor::class)->canCreate(); }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['membership.user', 'permissions']);
    }

    public static function form(Schema $schema): Schema
    {
        if ($schema->getOperation() === 'create') {
            return self::creationForm($schema);
        }

        return $schema->columns(1)->components([
            Tabs::make('Контракт')->persistTabInQueryString()->tabs([
                Tab::make('Условия')->icon('heroicon-o-document-text')->schema([
                    Section::make('Стороны')->columns(2)->schema([
                        Placeholder::make('recipient')->label('Пользователь')
                            ->content(fn (?Contract $record): string => $record?->membership?->user?->username ?? '—'),
                        Placeholder::make('scope')->label('Объект')
                            ->content(fn (?Contract $record): string =>
                                $record?->membership === null ? 'Связь между объектами'
                                    : $record->membership->scope_type->label().' #'.$record->membership->scope_id),
                        Placeholder::make('level')->label('Роль')
                            ->content(fn (?Contract $record): string =>
                                app(ContractMembershipPresenter::class)->accessLevelLabelFor($record?->membership) ?? '—'),
                        Placeholder::make('invitation')->label('Подтверждение')
                            ->content(fn (?Contract $record): string => match ($record?->membership?->invitation_status?->value) {
                                'accepted' => 'Принят', 'pending' => 'Ожидает подтверждения',
                                'declined' => 'Отклонён', 'revoked' => 'Отозван', default => '—',
                            }),
                    ]),
                    Section::make('Условия договора')->columns(2)->schema([
                        TextInput::make('name')->label('Название')->required()->minLength(2)->maxLength(150)->columnSpanFull(),
                        Select::make('status')->label('Статус')->required()
                            ->options(collect(ContractStatusEnum::cases())->mapWithKeys(
                                fn ($v): array => [$v->value => $v->label()])->all())
                            ->disabled(fn (?Contract $record): bool => $record === null
                                || app(BackofficeContractEditor::class)->isOwnerContract($record))
                            ->dehydrated(),
                        DateTimePicker::make('expires_at')->label('Действует до')
                            ->seconds(false)->native(false)
                            ->disabled(fn (?Contract $record): bool => $record === null
                                || app(BackofficeContractEditor::class)->isOwnerContract($record)),
                        Textarea::make('notes')->label('Комментарий')->maxLength(2000)->rows(3)->columnSpanFull(),
                        Textarea::make('change_reason')->label('Причина изменения')
                            ->required()->minLength(5)->maxLength(2000)->rows(2)
                            ->helperText('Сохраняется в истории изменений и не заменяет комментарий к контракту.')
                            ->columnSpanFull(),
                    ]),
                ]),
                Tab::make('Полномочия')->icon('heroicon-o-shield-check')->schema([
                    Section::make('Разрешения')->schema([
                        CheckboxList::make('permissions')->label('Доступные действия')
                            ->options(fn (?Contract $record): array => $record === null
                                ? [] : app(BackofficeContractEditor::class)->permissionOptions($record))
                            ->columns(2)
                            ->disabled(fn (?Contract $record): bool => $record === null
                                || ! app(BackofficeContractEditor::class)->mayEditRights($record))
                            ->dehydrated(fn (?Contract $record): bool => $record !== null
                                && app(BackofficeContractEditor::class)->mayEditRights($record)),
                        CheckboxList::make('contextual_permissions')->label('Полный каталог контекстных прав')
                            ->options(fn (?Contract $record): array => $record === null
                                ? [] : app(BackofficeContractEditor::class)->contextualPermissionOptions($record))
                            ->columns(2)->disabled()->dehydrated(false)
                            ->visible(fn (?Contract $record): bool => $record !== null
                                && (! app(BackofficeContractEditor::class)->mayEditRights($record)
                                    || in_array($record->membership?->scope_type, [Scope::VENUE, Scope::VENUE_COURT], true)))
                            ->helperText('Отмечены фактически выданные права. Специальные полномочия изменяются в профильных разделах.'),
                        Placeholder::make('pending_revision_hint')->label('Новая редакция')
                            ->content(fn (?Contract $record): string => $record?->pendingRevision === null
                                ? 'Нет ожидающих редакций'
                                : 'Версия '.$record->pendingRevision->version.' ожидает принятия; действующие полномочия сохранены.')
                            ->visible(fn (?Contract $record): bool => $record?->pendingRevision !== null),
                        Checkbox::make('cancel_pending_revision')->label('Отменить ожидающую редакцию')
                            ->default(false)
                            ->visible(fn (?Contract $record): bool => $record?->pendingRevision !== null),
                        Placeholder::make('rights_hint')->label('')
                            ->content(fn (?Contract $record): string =>
                                $record !== null && app(BackofficeContractEditor::class)->mayEditRights($record)
                                ? 'Расширение прав создаёт новую редакцию. До принятия сохраняются ранее согласованные полномочия; отзыв прав действует сразу.'
                                : 'Права владельца и специальные договоры изменяются в профильном порядке.'),
                    ]),
                ]),
                Tab::make('Подтверждение')->icon('heroicon-o-check-badge')->schema([
                    View::make('filament.backoffice.contract-verification'),
                ]),
                Tab::make('История изменений')->icon('heroicon-o-clock')->schema([
                    View::make('filament.backoffice.contract-history'),
                ]),
            ]),
        ]);
    }

    private static function creationForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::creationFields());
    }

    /** The same creation form can be scoped to a venue in its record page. */
    public static function creationFields(?int $venueId = null): array
    {
        $editor = app(BackofficeContractEditor::class);

        return [
            Section::make('Стороны')->columns(2)->schema([
                ...($venueId !== null ? [\Filament\Forms\Components\Hidden::make('scope_type')->default('venue'), \Filament\Forms\Components\Hidden::make('scope_id')->default($venueId)] : [
                Select::make('scope_type')->label('Тип объекта')->required()
                    ->options($editor->creationScopes())->live()
                    ->afterStateUpdated(function (\Filament\Schemas\Components\Utilities\Set $set): void {
                        $set('scope_id', null);
                        $set('permissions', []);
                    }),
                Select::make('scope_id')->label('Объект')->required()->searchable()
                    ->getSearchResultsUsing(function (string $search, \Filament\Schemas\Components\Utilities\Get $get): array {
                        $scope = Scope::tryFrom((string) $get('scope_type'));
                        $model = $scope?->modelClass();
                        if ($model === null || ! array_key_exists($scope->value, app(BackofficeContractEditor::class)->creationScopes())) return [];

                        return $model::query()->whereLike($scope->titleAttribute(), '%'.$search.'%')
                            ->limit(30)->pluck($scope->titleAttribute(), 'id')->all();
                    })
                    ->getOptionLabelUsing(function ($value, \Filament\Schemas\Components\Utilities\Get $get): ?string {
                        $scope = Scope::tryFrom((string) $get('scope_type'));
                        $model = $scope?->modelClass();
                        if ($model === null) return null;

                        return $model::query()->find($value)?->{$scope->titleAttribute()};
                    }),
                ]),
                Select::make('user_id')->label('Пользователь')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array =>
                        \App\Modules\Identity\Domain\Models\User::query()
                            ->whereLike('username', '%'.$search.'%')->limit(30)->pluck('username', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string =>
                        \App\Modules\Identity\Domain\Models\User::query()->find($value)?->username)
                    ->columnSpanFull(),
            ]),
            Section::make('Условия')->columns(2)->schema([
                TextInput::make('name')->label('Название')->required()->minLength(2)->maxLength(150)->columnSpanFull(),
                DateTimePicker::make('expires_at')->label('Действует до')->seconds(false)->native(false),
                Textarea::make('notes')->label('Комментарий')->maxLength(2000)->rows(3)->columnSpanFull(),
                Textarea::make('change_reason')->label('Основание назначения')->required()->minLength(5)->maxLength(2000)->columnSpanFull(),
            ]),
            Section::make('Контекстные полномочия')->schema([
                CheckboxList::make('permissions')->label('Доступные действия')->required()->columns(2)
                    ->options(fn (\Filament\Schemas\Components\Utilities\Get $get): array =>
                        app(BackofficeContractEditor::class)->scopePermissionOptions(Scope::tryFrom((string) $get('scope_type'))))
                    ->helperText('Полномочия вступят в силу после подтверждения пользователем.'),
            ]),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('№')->sortable(),
            TextColumn::make('name')->label('Контракт')->searchable()->sortable(),
            TextColumn::make('membership.user.username')->label('Пользователь')->searchable(),
            TextColumn::make('membership.scope_type')->label('Сущность')
                ->state(fn (Contract $record): string => $record->membership?->scope_type?->label() ?? 'Другой тип'),
            TextColumn::make('membership.scope_id')->label('ID объекта'),
            TextColumn::make('membership.access_level')->label('Роль')
                ->state(fn (Contract $record): string =>
                    app(ContractMembershipPresenter::class)->accessLevelLabelFor($record->membership) ?? '—'),
            TextColumn::make('status')->label('Статус')->badge()
                ->formatStateUsing(fn (ContractStatusEnum $state): string => $state->label()),
            TextColumn::make('expires_at')->label('Действует до')->dateTime('d.m.Y H:i')->placeholder('Бессрочно'),
            TextColumn::make('created_at')->label('Создан')->dateTime('d.m.Y')->sortable(),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('status')->label('Статус')
                ->options(collect(ContractStatusEnum::cases())->mapWithKeys(
                    fn ($v): array => [$v->value => $v->label()])->all()),
            SelectFilter::make('family')->label('Тип')
                ->options([
                    ContractFamilyEnum::MEMBERSHIP->value => 'С пользователем',
                    ContractFamilyEnum::RELATION->value => 'Между объектами',
                ]),
            SelectFilter::make('scope_type')->label('Сущность')
                ->options(collect(Scope::cases())->mapWithKeys(
                    fn (Scope $v): array => [$v->value => $v->label()])->all())
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['value'] ?? null, fn (Builder $q, string $scope) =>
                        $q->whereHas('membership', fn (Builder $m) => $m->where('scope_type', $scope)))),
            Filter::make('user')->label('Пользователь')->form([
                TextInput::make('username')->label('Логин'),
            ])->query(fn (Builder $query, array $data): Builder =>
                $query->when($data['username'] ?? null, fn (Builder $q, string $username) =>
                    $q->whereHas('membership.user', fn (Builder $u) =>
                        $u->whereLike('username', '%'.$username.'%')))),
            Filter::make('entity')->label('ID объекта')->form([
                TextInput::make('scope_id')->label('ID объекта')->integer()->minValue(1),
            ])->query(fn (Builder $query, array $data): Builder =>
                $query->when($data['scope_id'] ?? null, fn (Builder $q, $id) =>
                    $q->whereHas('membership', fn (Builder $m) =>
                        $m->where('scope_id', (int) $id)))),
        ])->recordActions([
            EditAction::make()->label('Открыть')
                ->visible(fn (Contract $record): bool => self::canEdit($record)),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContracts::route('/'),
            'create' => CreateContract::route('/create'),
            'edit' => EditContract::route('/{record}/edit'),
        ];
    }
}
