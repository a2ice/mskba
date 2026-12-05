<?php

namespace App\Filament\Backoffice\Resources\Venues\Pages;

use App\Filament\Backoffice\Resources\Venues\VenueModerationResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewVenueModeration extends ViewRecord
{
    protected static string $resource = VenueModerationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('preview')->label('Предпросмотр площадки')
                ->icon('heroicon-o-eye')
                ->visible(fn (): bool => $this->getRecord()->venue !== null && $this->getRecord()->venue_revision_id === null)
                ->url(fn (): ?string => $this->getRecord()->venue === null ? null : route('venues.show', [
                    'alias' => $this->getRecord()->venue->routeIdentifier(), 'backoffice_preview' => 1,
                ]))->openUrlInNewTab(),
            ...VenueModerationResource::decisionActions(),
        ];
    }
}
