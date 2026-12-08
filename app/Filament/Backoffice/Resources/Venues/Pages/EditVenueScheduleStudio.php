<?php

namespace App\Filament\Backoffice\Resources\Venues\Pages;

use App\Filament\Backoffice\Resources\Venues\VenueResource;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Application\Services\BackofficeScheduleAccess;
use App\Modules\Venue\Domain\Models\Venue;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

final class EditVenueScheduleStudio extends Page
{
    protected static string $resource = VenueResource::class;

    protected string $view = 'filament.backoffice.resources.venues.pages.edit-venue-schedule-studio';

    protected static ?string $title = 'Расписание';

    #[Locked]
    public int $venueId;

    #[Locked]
    public ?int $initialCourtId = null;

    #[Locked]
    public string $initialField = 'hours';

    public function mount(string|int $record): void
    {
        $this->venueId = (int) VenueResource::getEloquentQuery()->findOrFail($record)->getKey();
        $venue = $this->venue();
        $court = request()->query('court');
        if ($court !== null) {
            abort_unless(is_string($court) && ctype_digit($court) && (int) $court > 0, 404);
            $this->initialCourtId = (int) $venue->courts()->findOrFail((int) $court)->id;
        }
        $field = request()->query('field');
        if (in_array($field, ['hours', 'price', 'occupancy'], true)) {
            $this->initialField = $field;
        }
    }

    public function venue(): Venue
    {
        $venue = VenueResource::getEloquentQuery()->findOrFail($this->venueId);
        $user = auth('web')->user();
        abort_unless($user instanceof User && VenueResource::canEdit($venue)
            && app(BackofficeScheduleAccess::class)->allows($user, $venue), 403);

        return $venue;
    }

    public function targets(): array
    {
        $venue = $this->venue();
        $targets = [['id' => '', 'label' => 'Площадка · общие параметры']];
        foreach ($venue->courts()->get() as $court) {
            $targets[] = ['id' => (string) $court->id, 'label' => $court->publicName()];
        }
        if ($this->initialCourtId !== null) {
            // Stable ordering, with the contextual court first.
            foreach ($targets as $index => $target) {
                if ($target['id'] === (string) $this->initialCourtId) {
                    unset($targets[$index]);
                    array_unshift($targets, $target);
                    break;
                }
            }
        }

        return array_values($targets);
    }

    public function getTitle(): string
    {
        return 'Расписание — '.$this->venue()->name;
    }

    public function getBreadcrumbs(): array
    {
        $venue = $this->venue();

        return [
            VenueResource::getUrl('index') => 'Площадки',
            VenueResource::getUrl('edit', ['record' => $venue->id]) => $venue->name,
            'Расписание',
        ];
    }
}
