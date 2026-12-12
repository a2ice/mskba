<?php

namespace App\Filament\Backoffice\Resources\Venues\Pages;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

final class EditVenueCourtVisual extends Page
{
    protected static string $resource = VenueResource::class;
    protected string $view = 'filament.backoffice.resources.venues.pages.edit-venue-court-visual';
    protected static ?string $title = '3D-модель';

    #[Locked]
    public int $venueId;

    #[Locked]
    public int $courtId;

    public function mount(string|int $record): void
    {
        $this->venueId = (int) VenueResource::getEloquentQuery()->findOrFail($record)->id;
        $venue = $this->venue();
        $court = request()->query('court');
        abort_unless(is_string($court) && ctype_digit($court) && (int) $court > 0, 404);
        $this->courtId = (int) $venue->courts()->findOrFail((int) $court)->id;
    }

    public function venue(): Venue
    {
        $venue = VenueResource::getEloquentQuery()->findOrFail($this->venueId);
        abort_unless(VenueResource::canEdit($venue), 403);

        return $venue;
    }

    public function court(): VenueCourt
    {
        return $this->venue()->courts()->with('amenities')->findOrFail($this->courtId);
    }

    public function getTitle(): string
    {
        return '3D-модель — '.$this->court()->publicName();
    }

    public function getBreadcrumbs(): array
    {
        $venue = $this->venue();

        return [
            VenueResource::getUrl('index') => 'Площадки',
            VenueResource::getUrl('edit', ['record' => $venue->id]) => $venue->name,
            '3D-модель',
        ];
    }
}
