<?php

namespace App\Modules\Event\Application\UseCases;

use App\Modules\Event\Application\Services\EventIdentityParticipationService;
use App\Modules\Event\Application\Services\EventManagementAccess;
use App\Modules\Event\Application\Services\EventVenueInterestService;
use App\Modules\Event\Domain\Enums\EventResponsibilityPermissionEnum;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\GameStatisticsStatusEnum;
use App\Modules\Event\Domain\Enums\GameStatusEnum;
use App\Modules\Event\Domain\Enums\VenueBookingStatusEnum;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Application\Services\BackofficePermissionManager;
use App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum as Permission;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Application\UseCases\CancelVenueBookingHandler;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CancelEventHandler
{
    public function __construct(private readonly EventManagementAccess $access) {}

    /** @param array{booking_id:int, version:int, reason:string}|null $rentalWithdrawal Internal command; not a public request contract yet. */
    public function handle(string $identifier, Actor $actor, ?string $reason = null, bool $asBackoffice = false, ?array $rentalWithdrawal = null): Event
    {
        $reference = Event::query()->whereRouteIdentifier($identifier)->firstOrFail(['id', 'venue_id']);

        $event = DB::transaction(function () use ($reference, $actor, $reason, $asBackoffice, $rentalWithdrawal): Event {
            // Соблюдаем общий порядок блокировок бронирования: venue -> event -> booking.
            Venue::query()->whereKey($reference->venue_id)->lockForUpdate()->firstOrFail();
            $event = Event::query()->whereKey($reference->id)->lockForUpdate()->firstOrFail();
            if (! $asBackoffice) {
                $this->access->assertAllows($event, $actor, EventResponsibilityPermissionEnum::CANCEL_EVENT);
            } else {
                $this->assertBackofficeEventManage($actor);
            }
            if ($event->trainingSession()->exists()) {
                throw new InvalidArgumentException('Связанное с секцией мероприятие отменяется через занятие.');
            }
            // The independently linked draft-first rental has its own lifecycle.
            // Keep the older booking-first contract until its explicit migration.
            $independentRental = $event->booking_id !== null
                && ($event->draft_first || (bool) data_get($event->booking_snapshot, 'independent_link'));
            if ($event->booking_id !== null && ! $independentRental) {
                throw new InvalidArgumentException('Связанное мероприятие отменяется только через отмену брони.');
            }

            if ($event->status === EventStatusEnum::CANCELLED) {
                if ($rentalWithdrawal !== null) {
                    throw new VenueBookingTransitionException('Мероприятие уже отменено. Обновите данные.', 'EVENT_ALREADY_CANCELLED');
                }

                return $event;
            }

            if ($event->isClosed() || $event->status === EventStatusEnum::COMPLETED) {
                throw new InvalidArgumentException('Завершившееся мероприятие нельзя отменить.');
            }
            $reason = trim((string) $reason);
            $requiresReason = app(EventIdentityParticipationService::class)->requiresCancellationReason($event);
            if (($requiresReason || $reason !== '') && (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000)) {
                throw new InvalidArgumentException('Укажите причину отмены мероприятия (от 10 до 1000 символов).');
            }

            $activeGames = $event->games()
                ->whereNotIn('status', [GameStatusEnum::CANCELLED->value, GameStatusEnum::COMPLETED->value])
                ->lockForUpdate();
            $hasActiveGameData = (clone $activeGames)->where(function ($query): void {
                $query
                    ->whereIn('status', [GameStatusEnum::IN_PROGRESS->value, GameStatusEnum::AWAITING_RESULT->value])
                    ->orWhere('statistics_status', '!=', GameStatisticsStatusEnum::NOT_STARTED->value)
                    ->orWhereHas('playerStatistics')
                    ->orWhereHas('sides', fn ($side) => $side->where('score', '>', 0));
            })->exists();
            if ($hasActiveGameData) {
                throw new InvalidArgumentException('Сначала завершите активные мини-игры, в которых уже есть счёт или статистика.');
            }

            if ($rentalWithdrawal !== null) {
                // Both records must still be the exact pair the caller reviewed.
                if (! $independentRental || (int) $event->booking_id !== $rentalWithdrawal['booking_id']
                    || (int) $event->venue_id !== (int) $reference->venue_id) {
                    throw new VenueBookingTransitionException('Связь аренды с мероприятием изменилась.', 'EVENT_BOOKING_LINK_CHANGED');
                }
                $rental = VenueBooking::query()->whereKey($event->booking_id)->lockForUpdate()->firstOrFail();
                if ((int) $rental->event_id !== (int) $event->id || (int) $rental->venue_id !== (int) $event->venue_id) {
                    throw new VenueBookingTransitionException('Связь или площадка аренды изменилась.', 'EVENT_BOOKING_LINK_CHANGED');
                }
                if ($rental->flow === 'external') {
                    throw new VenueBookingTransitionException('Внешняя аренда отменяется отдельно.', 'EXTERNAL_RENTAL_CANCELLATION_REQUIRED');
                }
                // All writes and outbox messages stay inside the outer transaction.
                app(CancelVenueBookingHandler::class)->handle(
                    $rental->id, $actor, $rentalWithdrawal['reason'], $rentalWithdrawal['version'], withdrawOnly: true,
                );
            }

            (clone $activeGames)->update([
                'status' => GameStatusEnum::CANCELLED->value,
                'cancelled_at' => now(),
                'cancelled_by_actor_id' => $actor->id,
                'cancellation_reason' => 'Родительское мероприятие отменено.',
                'updated_at' => now(),
            ]);

            // The legacy relation also sees commercial rows through event_id.
            // Never mutate an independent rental using the legacy model.
            if (! $independentRental) {
                $event->booking()->lockForUpdate()->first()?->update([
                    'status' => VenueBookingStatusEnum::CANCELLED,
                ]);
            }
            $event->forceFill([
                'status' => EventStatusEnum::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by_actor_id' => $actor->id,
                'cancellation_reason' => $reason ?: null,
            ])->save();
            app(EventVenueInterestService::class)->withdraw($event);

            return $event->refresh()->load('booking');
        });

        DB::afterCommit(static fn () => event(new EventChanged($event->id)));

        return $event;
    }

    private function assertBackofficeEventManage(Actor $actor): void
    {
        $user = $actor->user?->canonical();
        $permissions = app(BackofficePermissionManager::class);
        abort_unless($user !== null
            && $permissions->allows($user, Permission::BACKOFFICE_ACCESS)
            && $permissions->allows($user, Permission::BACKOFFICE_EVENT_MANAGE), 403);
    }
}
