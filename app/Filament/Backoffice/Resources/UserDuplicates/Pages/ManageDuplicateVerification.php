<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates\Pages;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\UserDuplicateVerificationConversation as Conversation;
use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum as Status;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Identity\Domain\Models\UserDuplicateVerification;
use App\Modules\Notification\Domain\Models\RequestThread;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

final class ManageDuplicateVerification extends Page
{
    protected static string $resource = UserDuplicateResource::class;

    protected string $view = 'filament.backoffice.resources.user-duplicates.pages.manage-verification';

    protected static ?string $title = 'Проверка владения аккаунтами';

    #[Locked]
    public int $candidateId;

    public function mount(string|int $record): void
    {
        $this->candidateId = (int) UserDuplicateResource::getEloquentQuery()->findOrFail($record)->id;
        $this->candidate();
    }

    public function candidate(): UserDuplicate
    {
        $candidate = UserDuplicateResource::getEloquentQuery()->findOrFail($this->candidateId);
        abort_unless(UserDuplicateResource::canView($candidate), 403);

        return $candidate;
    }

    public function verification(): ?UserDuplicateVerification
    {
        return UserDuplicateVerification::query()->where('user_duplicate_id', $this->candidate()->id)->first();
    }

    public function dialogs()
    {
        $candidate = $this->candidate();

        return RequestThread::query()->where('subject_id', $candidate->id)
            ->whereIn('type', [Conversation::PRIMARY, Conversation::SOURCE])->orderBy('type')->get()
            ->filter(fn (RequestThread $thread): bool => app(Conversation::class)->canRead(auth('web')->user(), $thread));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestVerification')->label(fn (): string => $this->verification() ? 'Запросить повторно' : 'Запросить подтверждение')
                ->visible(fn (): bool => $this->candidate()->status === Status::PENDING && UserDuplicateResource::mergeAvailable($this->candidate()))
                ->modalDescription('В обоих аккаунтах появятся отдельные обсуждения. Проверка не объединяет аккаунты автоматически.')
                ->schema([
                    Radio::make('primary_user_id')->label('Основной аккаунт / заявитель')->required()
                        ->options(function (): array {
                            $candidate = $this->candidate();
                            $check = $this->verification();
                            $options = [
                                $candidate->user_id => UserDuplicateResource::label($candidate->user, $candidate->user_id),
                                $candidate->duplicate_user_id => UserDuplicateResource::label($candidate->duplicateUser, $candidate->duplicate_user_id),
                            ];

                            return $check ? array_intersect_key($options, [$check->primary_user_id => true]) : $options;
                        }),
                ])->action(function (array $data): void {
                    $candidate = $this->candidate();
                    app(Conversation::class)->start(auth('web')->user(), $candidate, (int) $data['primary_user_id']);
                    Notification::make()->success()->title('Запросы отправлены обоим аккаунтам')->send();
                    $this->redirect(UserDuplicateResource::getUrl('verification', ['record' => $candidate]));
                }),
            Action::make('cancelVerification')->label('Отменить проверку')->color('gray')->requiresConfirmation()
                ->visible(fn (): bool => $this->candidate()->status === Status::PENDING
                    && $this->verification() !== null && $this->verification()->status !== 'cancelled')
                ->action(function (): void {
                    app(Conversation::class)->cancel(auth('web')->user(), $this->candidate());
                    Notification::make()->success()->title('Проверка отменена')->send();
                }),
        ];
    }
}
