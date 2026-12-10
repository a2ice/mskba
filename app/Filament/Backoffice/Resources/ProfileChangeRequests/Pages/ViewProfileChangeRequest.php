<?php

namespace App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages;

use App\Filament\Backoffice\Resources\ProfileChangeRequests\ProfileChangeRequestResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewProfileChangeRequest extends ViewRecord
{
    protected static string $resource = ProfileChangeRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [ProfileChangeRequestResource::discussionAction(), ...ProfileChangeRequestResource::decisionActions()];
    }
}
