<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contract\Domain\Models\ContractMembership;
use App\Modules\Coordination\Domain\Models\VenueRentalCoordination;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Enums\AccountDeletionBlockReason;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Venue\Domain\Models\VenueOwnership;
use App\Modules\VenueBooking\Domain\Models\BookingContributionCommitment;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Do not silently strand an active obligation or transfer ownership when a
 * user deletes their account. The same guard applies to all deletion surfaces.
 */
final class UserDeletionObligationGuard
{
    /** @param list<int> $identityIds */
    public function assertMayDelete(array $identityIds): void
    {
        if (DB::table('wallets')->where('owner_type', 'user')->whereIn('owner_id', $identityIds)
            ->where(fn ($query) => $query->where('real_balance_minor', '!=', 0)
                ->orWhere('bonus_balance_minor', '!=', 0))->exists()) {
            $this->deny(AccountDeletionBlockReason::WALLET_BALANCE, 'На кошельке остались средства. Обратитесь в поддержку.');
        }

        if (VenueRentalPreRequest::query()->whereIn('requester_user_id', $identityIds)
            ->where('status', 'active')->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_RENTAL_PRE_REQUEST, 'Есть активная заявка на уточнение аренды.');
        }

        if (\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->whereIn('requester_user_id', $identityIds)
            ->where('status', 'pending')->where('ends_at', '>', now())->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_RENTAL_PRE_REQUEST, 'Есть заявка на подтверждение внешней аренды.');
        }

        if (\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalRecord::query()->where('renter_kind', 'user')
            ->whereIn('renter_user_id', $identityIds)->whereHas('booking', fn (Builder $query) => $query
                ->where('status', 'confirmed')->where('ends_at', '>', now()))->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_RENTAL, 'Есть действующая внешняя аренда.');
        }

        if (VenueBooking::query()->whereIn('requester_user_id', $identityIds)
            ->where(fn (Builder $query) => $query
                ->whereIn('status', ['pending', 'requested', 'held'])
                ->orWhere(fn (Builder $confirmed) => $confirmed->where('status', 'confirmed')
                    ->where('ends_at', '>', now()))
                ->orWhereIn('payment_state', ['window_open', 'claimed', 'disputed']))->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_RENTAL, 'Есть незавершённая аренда или расчёты по ней.');
        }

        if (BookingContributionCommitment::query()->whereIn('user_id', $identityIds)
            ->where('status', 'active')->whereHas('booking', fn (Builder $query) => $query
                ->whereIn('status', ['pending', 'requested', 'held', 'confirmed'])
                ->where('ends_at', '>', now()))->exists()) {
            $this->deny(AccountDeletionBlockReason::RENTAL_PAYMENT_COMMITMENT, 'Есть действующее обязательство по оплате аренды.');
        }

        if (VenueRentalCoordination::query()->whereIn('organizer_user_id', $identityIds)
            ->where('status', 'open')->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_RENTAL_COORDINATION, 'Вы организуете активный сбор на аренду.');
        }

        if (Event::query()->where('status', 'published')
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->whereHas('organizerActor', fn (Builder $query) => $query->whereIn('user_id', $identityIds))
            ->exists()) {
            $this->deny(AccountDeletionBlockReason::ACTIVE_EVENT_ORGANIZER, 'Сначала завершите или отмените организуемые мероприятия.');
        }

        if (VenueOwnership::query()->whereIn('owner_user_id', $identityIds)
            ->whereIn('status', ['active', 'under_review'])->exists()) {
            $this->deny(AccountDeletionBlockReason::VENUE_OWNER, 'За аккаунтом закреплены права владельца площадки.');
        }

        $memberships = ContractMembership::query()->whereIn('user_id', $identityIds)
            ->where('access_level', 'owner')->whereIn('invitation_status', ['pending', 'accepted'])
            ->whereHas('contract', fn (Builder $query) => $query->where('status', 'active')
                ->where(fn (Builder $date) => $date->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->get();
        foreach ($memberships as $membership) {
            $model = $membership->scope_type->modelClass();
            if ($model !== null) {
                $entity = $model::query()->find($membership->scope_id);
                if ($entity === null) {
                    continue;
                }
                if ($entity instanceof Event && ($entity->hasEnded()
                    || in_array($entity->status->value, ['draft', 'cancelled'], true))) {
                    continue;
                }
            }

            // Only another accepted, non-deleted owner of the same scope can
            // keep ownership valid. Do not assign new rights as a side effect.
            $anotherOwner = ContractMembership::query()
                ->where('scope_type', $membership->scope_type->value)
                ->where('scope_id', $membership->scope_id)
                ->where('access_level', 'owner')->where('invitation_status', 'accepted')
                ->whereNotIn('user_id', $identityIds)
                ->whereHas('user', fn (Builder $query) => $query->where('status', 'confirmed'))
                ->whereHas('contract', fn (Builder $query) => $query->where('status', 'active')
                    ->where(fn (Builder $date) => $date->whereNull('expires_at')->orWhere('expires_at', '>', now())))
                ->exists();
            if (! $anotherOwner) {
                $this->deny(AccountDeletionBlockReason::SOLE_ENTITY_OWNER, 'Аккаунт является единственным владельцем: '.$membership->scope_type->label().' #'.$membership->scope_id.'.');
            }
        }
    }

    private function deny(AccountDeletionBlockReason $reason, string $message): never
    {
        throw new UserCannotBeChangedException('Удаление недоступно. '.$message, 409, $reason);
    }
}
