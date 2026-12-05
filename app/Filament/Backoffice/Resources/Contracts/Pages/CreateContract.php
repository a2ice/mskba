<?php

namespace App\Filament\Backoffice\Resources\Contracts\Pages;

use App\Filament\Backoffice\Resources\Contracts\ContractResource;
use App\Modules\Contract\Application\Services\BackofficeContractEditor;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateContract extends CreateRecord
{
    protected static string $resource = ContractResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(BackofficeContractEditor::class)->create($data);
    }
}
