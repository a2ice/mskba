<?php

namespace App\Filament\Backoffice\Resources\ProfileChangeRequests\Pages;

use App\Filament\Backoffice\Resources\ProfileChangeRequests\ProfileChangeRequestResource;
use Filament\Resources\Pages\ListRecords;

final class ListProfileChangeRequests extends ListRecords
{
    protected static string $resource = ProfileChangeRequestResource::class;
}
