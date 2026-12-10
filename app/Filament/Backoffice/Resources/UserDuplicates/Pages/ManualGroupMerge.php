<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates\Pages;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Application\Services\ManualIdentityGroupMerge;
use Filament\Resources\Pages\Page;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

final class ManualGroupMerge extends Page
{
    protected static string $resource = UserDuplicateResource::class;

    protected string $view = 'filament.backoffice.resources.user-duplicates.pages.manual-group-merge';

    protected static ?string $title = 'Ручное объединение аккаунтов';

    #[Locked]
    public array $userIds = [];

    #[Locked]
    public ?int $primaryId = null;

    public function mount(): void
    {
        abort_unless(UserDuplicateResource::canViewAny(), 403);
        $ids = request()->query('users', []);
        abort_unless(is_array($ids), 422);
        try {
            $this->userIds = app(ManualIdentityGroupMerge::class)->normalizeIds($ids);
            $primary = request()->query('primary');
            if ($primary !== null && (! is_scalar($primary) || ! filter_var($primary, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
                throw new InvalidArgumentException('Некорректный основной аккаунт.');
            }
            $this->primaryId = $primary === null ? null : (int) $primary;
        } catch (InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }
    }

    protected function getViewData(): array
    {
        abort_unless(UserDuplicateResource::canViewAny(), 403);
        try {
            $service = app(ManualIdentityGroupMerge::class);
            $review = $service->review(auth('web')->user(), $this->userIds, $this->primaryId);

            return [
                'review' => $review,
                'confirmationToken' => $review['primary'] ? $service->token(auth('web')->user(), $review) : null,
                'reviewError' => null,
            ];
        } catch (InvalidArgumentException $exception) {
            return ['review' => null, 'confirmationToken' => null, 'reviewError' => $exception->getMessage()];
        }
    }
}
