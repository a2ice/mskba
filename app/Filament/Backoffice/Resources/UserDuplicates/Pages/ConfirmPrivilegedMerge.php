<?php

namespace App\Filament\Backoffice\Resources\UserDuplicates\Pages;

use App\Filament\Backoffice\Resources\UserDuplicates\UserDuplicateResource;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

final class ConfirmPrivilegedMerge extends Page
{
    protected static string $resource = UserDuplicateResource::class;

    protected string $view = 'filament.backoffice.resources.user-duplicates.pages.confirm-privileged-merge';

    protected static ?string $title = 'Защищённое присоединение аккаунта';

    #[Locked]
    public int $candidateId;

    public function mount(string|int $record): void
    {
        $this->candidateId = (int) $record;
        $this->candidate();
    }

    public function candidate(): UserDuplicate
    {
        $candidate = UserDuplicateResource::getEloquentQuery()->findOrFail($this->candidateId);
        abort_unless(UserDuplicateResource::canView($candidate) && UserDuplicateResource::privilegedPrimaryId($candidate) !== null, 403);

        return $candidate;
    }
}
