<?php

namespace App\Filament\Backoffice\Resources\ProfileChangeRequests;

use App\Filament\Backoffice\Resources\BackofficeUsers\BackofficeUserResource;
use App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages\ListProfileChangeRequests;
use App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages\ViewProfileChangeRequest;
use App\Modules\Identity\Application\Services\ProfileChangeRequestNotificationService;
use App\Modules\Identity\Application\Services\ProfileChangeRequestService;
use App\Modules\Identity\Domain\Enums\UserGenderEnum;
use App\Modules\Identity\Domain\Models\ProfileChangeRequest;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\ProfileRequestThreadAccess;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ProfileChangeRequestResource extends Resource
{
    protected static ?string $model = ProfileChangeRequest::class;

    protected static ?string $slug = 'profile-change-requests';

    protected static string|\UnitEnum|null $navigationGroup = 'Пользователи и доступ';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return 'Модерация профилей';
    }

    public static function getModelLabel(): string
    {
        return 'заявка на изменение данных';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Модерация профилей';
    }

    private static function reviewer(): ?User
    {
        $actor = auth('web')->user()?->canonical()->fresh();

        return $actor instanceof User && $actor->isConfirmed() && ! $actor->isBlocked()
            && ! $actor->trashed() && ! $actor->isAnonymized()
            && $actor->canAccessPanel(Filament::getPanel('backoffice'))
            && app(ProfileRequestThreadAccess::class)->isReviewer($actor) ? $actor : null;
    }

    public static function canViewAny(): bool
    {
        return self::reviewer() !== null;
    }

    // Same visibility contract as the existing administrative queue. The cursor
    // and explicit membership are not interchangeable with a global staff role.
    private static function visibleQuery(): Builder
    {
        $actor = self::reviewer();
        if ($actor === null) {
            return ProfileChangeRequest::query()->whereRaw('1 = 0');
        }

        return app(ProfileRequestThreadAccess::class)->visibleRequests($actor)
            ->where('user_id', '<>', $actor->id)
            ->whereDoesntHave('thread.memberships', fn (Builder $query) => $query
                ->where('user_id', $actor->id)->whereNotNull('removed_at'));
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof ProfileChangeRequest
            && self::visibleQuery()->whereKey($record->id)->exists();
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
        $count = self::visibleQuery()->where('status', ProfileChangeRequest::PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return self::visibleQuery()->with(['user.profile', 'reviewedBy', 'thread.lead']);
    }

    private const STATUSES = [
        ProfileChangeRequest::PENDING => 'На рассмотрении',
        ProfileChangeRequest::APPROVED => 'Одобрена',
        ProfileChangeRequest::REJECTED => 'Отклонена',
        ProfileChangeRequest::BLOCKED => 'Заблокирована',
        ProfileChangeRequest::CANCELLED => 'Отменена',
    ];

    private const EVENTS = [
        'submit' => 'Подана',
        'approve' => 'Одобрена',
        'reject' => 'Отклонена',
        'block' => 'Заблокирована',
        'unblock' => 'Разблокирована',
        'cancel' => 'Отменена',
    ];

    private static function statusLabel(?string $status): string
    {
        return self::STATUSES[$status] ?? '—';
    }

    private static function displayValue(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Не указано';
        }

        if ($key === 'gender') {
            return UserGenderEnum::tryFrom((string) $value)?->label() ?? (string) $value;
        }

        return (string) $value;
    }

    public static function changes(ProfileChangeRequest $record): array
    {
        $lines = [];
        foreach ($record->fieldLabels() as $key => $label) {
            if (! array_key_exists($key, $record->proposed_data ?? [])) {
                continue;
            }

            $before = $record->original_data[$key] ?? null;
            $after = $record->proposed_data[$key];
            if ($before !== $after) {
                $lines[] = $label.': '.self::displayValue($key, $before).' → '.self::displayValue($key, $after);
            }
        }

        return $lines;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Заявка')->columns(2)->schema([
                TextEntry::make('id')->label('Номер'),
                TextEntry::make('scope')->label('Область')->formatStateUsing(fn (ProfileChangeRequest $record): string => $record->scopeLabel()),
                TextEntry::make('user.username')->label('Пользователь')
                    ->placeholder('Недоступен')
                    ->url(fn (ProfileChangeRequest $record): ?string => $record->user !== null && BackofficeUserResource::canEdit($record->user)
                        ? BackofficeUserResource::getUrl('edit', ['record' => $record->user]) : null),
                TextEntry::make('status')->label('Статус')->badge()->formatStateUsing(fn (string $state): string => self::statusLabel($state)),
                TextEntry::make('created_at')->label('Подана')->dateTime('d.m.Y H:i'),
                TextEntry::make('thread.lead.username')->label('Ответственный')->placeholder('Не назначен'),
                TextEntry::make('reviewedBy.username')->label('Рассмотрел')->placeholder('Не рассмотрена'),
                TextEntry::make('reviewed_at')->label('Рассмотрена')->dateTime('d.m.Y H:i')->placeholder('—'),
            ]),
            Section::make('Предлагаемые изменения')->schema([
                TextEntry::make('changes')->label('Было → стало')->state(fn (ProfileChangeRequest $record): array => self::changes($record))
                    ->listWithLineBreaks()->placeholder('Нет изменений')->columnSpanFull(),
                TextEntry::make('reason')->label('Причина изменения')->columnSpanFull(),
                TextEntry::make('review_reason')->label('Причина решения')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('История решений')->schema([
                TextEntry::make('history')->label('Действия')->state(fn (ProfileChangeRequest $record): array => $record->events()->orderBy('id')->get()
                    ->map(fn ($event): string => ($event->created_at?->format('d.m.Y H:i') ?? '—').' · '
                        .(self::EVENTS[$event->action] ?? $event->action).' · #'.$event->actor_user_id
                        .(filled($event->reason) ? ' · '.$event->reason : ''))->all())
                    ->listWithLineBreaks()->placeholder('Нет записей')->columnSpanFull(),
            ]),
        ]);
    }

    public static function discussionAction(): Action
    {
        return Action::make('discussion')->label('Открыть обсуждение')->icon('heroicon-o-chat-bubble-left-right')
            ->visible(fn (ProfileChangeRequest $record): bool => self::canView($record))
            ->url(fn (ProfileChangeRequest $record): string => route('account.notifications.threads.profile', $record->id))
            ->openUrlInNewTab();
    }

    private static function decide(ProfileChangeRequest $record, string $decision, array $data, Action $action): void
    {
        $actor = self::reviewer();
        abort_unless($actor !== null && self::canView($record), 403);
        $validated = Validator::make($data, ['review_reason' => [
            in_array($decision, ['reject', 'block'], true) ? 'required' : 'nullable', 'string', 'max:2000',
        ]])->validate();
        try {
            $service = app(ProfileChangeRequestService::class);
            if ($decision === 'unblock') {
                $service->unblock($actor, $record);
            } else {
                $service->review($actor, $record, $decision, trim((string) ($validated['review_reason'] ?? '')) ?: null);
            }
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title($exception->validator->errors()->first())->send();
            $action->halt();
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }
            Notification::make()->danger()->title($exception->getMessage() ?: 'Заявка уже недоступна для этого решения.')->send();
            $action->halt();
        }

        $record->refresh();
        app(ProfileChangeRequestNotificationService::class)->reviewed($record, $decision);
        Notification::make()->success()->title('Решение по заявке сохранено')->send();
    }

    public static function decisionActions(): array
    {
        $actions = [];
        foreach ([
            'approve' => ['Одобрить', 'success', 'heroicon-o-check-circle'],
            'reject' => ['Отклонить', 'danger', 'heroicon-o-x-circle'],
            'block' => ['Заблокировать повторную подачу', 'danger', 'heroicon-o-lock-closed'],
            'unblock' => ['Разблокировать подачу', 'warning', 'heroicon-o-lock-open'],
        ] as $decision => [$label, $color, $icon]) {
            $action = Action::make($decision)->label($label)->color($color)->icon($icon)
                ->requiresConfirmation()
                ->visible(fn (ProfileChangeRequest $record): bool => self::canView($record)
                    && $record->status === ($decision === 'unblock' ? ProfileChangeRequest::BLOCKED : ProfileChangeRequest::PENDING))
                ->action(fn (ProfileChangeRequest $record, array $data, Action $action) => self::decide($record, $decision, $data, $action));
            if (in_array($decision, ['reject', 'block'], true)) {
                $action->schema([Textarea::make('review_reason')->label('Причина решения')->required()->maxLength(2000)]);
            }
            if ($decision === 'approve') {
                $action->modalDescription('Подтверждённые данные изменятся только если исходный профиль не менялся после подачи заявки.');
            }
            if ($decision === 'unblock') {
                $action->modalDescription('Пользователь сможет подать новую заявку. Данные профиля не изменятся.');
            }
            $actions[] = $action;
        }

        return $actions;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('№')->sortable()->searchable(),
            TextColumn::make('user.username')->label('Пользователь')->searchable()->placeholder('Недоступен'),
            TextColumn::make('scope')->label('Область')->formatStateUsing(fn (ProfileChangeRequest $record): string => $record->scopeLabel()),
            TextColumn::make('status')->label('Статус')->badge()->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                ->color(fn (string $state): string => match ($state) {
                    ProfileChangeRequest::PENDING => 'warning',
                    ProfileChangeRequest::APPROVED => 'success',
                    ProfileChangeRequest::BLOCKED, ProfileChangeRequest::REJECTED => 'danger',
                    default => 'gray',
                }),
            TextColumn::make('created_at')->label('Подана')->dateTime('d.m.Y H:i')->sortable(),
            TextColumn::make('thread.lead.username')->label('Ответственный')->placeholder('—'),
            TextColumn::make('reviewedBy.username')->label('Рассмотрел')->placeholder('—'),
        ])->filters([
            SelectFilter::make('status')->label('Статус')->options(self::STATUSES),
            SelectFilter::make('scope')->label('Область')->options([
                ProfileChangeRequest::SCOPE_ACCOUNT => 'Профиль',
                ProfileChangeRequest::SCOPE_PLAYER => 'Игрок',
            ]),
        ])->defaultSort('id', 'desc')->recordActions([
            ViewAction::make()->label('Рассмотреть'),
            self::discussionAction(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProfileChangeRequests::route('/'),
            'view' => ViewProfileChangeRequest::route('/{record}'),
        ];
    }
}
