<?php

namespace App\Modules\VenueBooking\Application\Queries;

use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Application\Services\VenueMembershipAccess;
use App\Modules\Venue\Domain\Enums\VenuePermissionEnum;
use App\Modules\VenueBooking\Application\Services\VenueBookingActionState;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;

final readonly class ListOwnerBookingInbox
{
    public function __construct(private VenueMembershipAccess $memberships, private VenueBookingActionState $actions, private GetBookingDetails $details) {}

    /** @param list<string> $statuses
     * @return array<string, mixed>
     */
    public function handle(Actor $actor, array $statuses = [], ?int $venueId = null, int $page = 1, int $perPage = 20, ?\Illuminate\Database\Query\Builder $personalIds = null): array
    {
        abort_if($actor->user === null, 403);
        $user = $actor->user->canonical();
        $superadmin = $user->hasSystemRole(UserSystemRoleEnum::SUPERADMIN);
        $venueIds = $superadmin ? null : $this->memberships->allowedVenueIdsFor($user, VenuePermissionEnum::VIEW_BOOKING_REQUESTS);
        $paymentVenueIds = $superadmin ? null : $this->memberships->allowedVenueIdsFor($user, VenuePermissionEnum::VIEW_PAYMENTS);
        $courtIds = $superadmin ? null : $this->memberships->allowedCourtIdsFor($user, VenuePermissionEnum::VIEW_BOOKING_REQUESTS);
        $paymentCourtIds = $superadmin ? null : $this->memberships->allowedCourtIdsFor($user, VenuePermissionEnum::VIEW_PAYMENTS);
        if (! $superadmin && $venueIds === [] && $courtIds === []) {
            abort(403);
        }

        $paginator = VenueBooking::query()->with(['venue', 'requester', 'event', 'paymentAttempt', 'extensionRequests', 'latestTransition'])->where('flow', 'rental')
            ->when($venueIds !== null, fn ($query) => $query->where(
                fn ($query) => $query->whereIn('venue_id', $venueIds)
                    ->orWhereIn('venue_court_id', $courtIds)
            ))
            ->when($personalIds !== null, fn ($query) => $query->whereIn('venue_bookings.id', $personalIds))
            ->when($venueId !== null, fn ($query) => $query->where('venue_id', $venueId))
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->latest('updated_at')->paginate(min(50, max(1, $perPage)), ['*'], 'page', max(1, $page));

        $data = collect($paginator->items())->map(function (VenueBooking $booking) use ($actor, $paymentVenueIds, $paymentCourtIds): array {
            $canViewPayment = $paymentVenueIds === null || in_array($booking->venue_id, $paymentVenueIds, true)
                || ($booking->venue_court_id !== null && in_array($booking->venue_court_id, $paymentCourtIds, true));
            $actions = $this->actions->for($booking, $actor);

            return $this->details->serialize($booking, $actions, $this->actions->primary($actions, false), $canViewPayment) + [
                'venue_timezone' => config('app.timezone'),
                'schedule_url' => $actor->user === null ? null : app(\App\Modules\Venue\Application\Services\ScheduleStudioLink::class)
                    ->forRecord($actor->user, $booking, actor: $actor),
            ];
        })->all();

        return ['data' => $data, 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]];
    }
}
