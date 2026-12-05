<?php

namespace App\Filament\Backoffice\Resources\Contracts\Pages;

use App\Filament\Backoffice\Resources\Contracts\ContractResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Actions\CreateAction;

final class ListContracts extends ListRecords
{
    protected static string $resource = ContractResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Добавить контракт')];
    }
}
