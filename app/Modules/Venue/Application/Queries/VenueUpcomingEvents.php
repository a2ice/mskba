<?php

namespace App\Modules\Venue\Application\Queries;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Venue\Application\DTO\VenueDetailsDTO;
use Illuminate\Pagination\CursorPaginator;

final class VenueUpcomingEvents
{
    public function page(VenueDetailsDTO $venue): CursorPaginator
    {
        return $this->query($venue)
            ->when($venue->isCourtPage, fn ($query) => $query->where(fn ($scope) => $scope
                ->whereNull('venue_court_id')->orWhere('venue_court_id', $venue->selectedCourt['id'])))
            ->with('organizerActor.user')
            ->orderBy('starts_at')->orderBy('id')
            ->cursorPaginate(7, ['*'], 'venue_events_cursor')
            ->appends(['venue_events_fragment' => 1]);
    }

    public function sidebar(VenueDetailsDTO $venue): \Illuminate\Support\Collection
    {
        return $this->query($venue)
            ->orderByRaw('CASE WHEN venue_court_id = ? THEN 0 ELSE 1 END', [(int) $venue->selectedCourt['id']])
            ->orderBy('starts_at')->orderBy('id')->limit(4)->get();
    }

    private function query(VenueDetailsDTO $venue): \Illuminate\Database\Eloquent\Builder
    {
        return Event::query()
            ->where('venue_id', $venue->id)
            ->where('status', EventStatusEnum::PUBLISHED->value)
            ->where('visibility', EventVisibilityEnum::PUBLIC->value)
            ->whereNotNull('starts_at')
            ->where('ends_at', '>', now());
    }
}
