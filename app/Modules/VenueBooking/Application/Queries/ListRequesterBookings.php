<?php

namespace App\Modules\VenueBooking\Application\Queries;

use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Builder;
use App\Modules\VenueBooking\Application\Services\VenueBookingActionState;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;

final readonly class ListRequesterBookings
{
    public function __construct(private VenueBookingActionState $actions, private GetBookingDetails $details) {}

    /** @return Builder<VenueBooking> */
    public function forUser(User $user): Builder
    {
        return VenueBooking::query()->where('flow', 'rental')
            ->whereIn('requester_user_id', $user->canonical()->identityIds());
    }

    /** @return array<string, mixed> */
    public function handle(Actor $actor, int $page = 1, int $perPage = 20, ?\Illuminate\Database\Query\Builder $personalIds = null): array
    {
        abort_if($actor->user === null, 403);
        $paginator = $this->forUser($actor->user)
            ->when($personalIds !== null, fn ($query) => $query->whereIn('venue_bookings.id', $personalIds))
            ->with(['venue', 'requester', 'event', 'paymentAttempt', 'extensionRequests'])
            ->latest('updated_at')->paginate(min(50, max(1, $perPage)), ['*'], 'page', max(1, $page));
        $data = collect($paginator->items())->map(function (VenueBooking $booking) use ($actor): array {
            $actions = $this->actions->for($booking, $actor, false);

            return $this->details->serialize($booking, $actions, $this->actions->primary($actions, true), true) + [
                'venue_timezone' => config('app.timezone'),
                'schedule_url' => $actor->user === null ? null : app(\App\Modules\Venue\Application\Services\ScheduleStudioLink::class)
                    ->forRecord($actor->user, $booking, actor: $actor),
            ];
        })->all();

        return ['data' => $data, 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]];
    }
}
