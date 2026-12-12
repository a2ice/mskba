<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Application\Services\ContactOwnership;
use App\Modules\Contact\Domain\Enums\ContactVerificationStatusEnum;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contact\Domain\Models\ContactVerification;
use App\Modules\Identity\Domain\Enums\AccountDeletionBlockReason;
use App\Modules\Identity\Domain\Exceptions\UserCannotBeChangedException;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Explicit exception to historical contact ownership reservation.
 *
 * The caller must acquire the ownership locks before locking user rows, then
 * release only contacts belonging to the locked identity in the same transaction.
 */
final class UserDeletionContactRelease
{
    /** @param list<int> $identityIds
     *  @return list<array{id: int, type: string, value: string, owner: int, owner_type: string}>
     */
    public function lockOwnership(array $identityIds): array
    {
        $this->assertTransaction();
        $contacts = $this->contacts($identityIds)->orderBy('id')->get();
        app(ContactOwnership::class)->lockMany(
            $contacts->map(fn (Contact $contact): array => [$contact->type, $contact->value])->all(),
        );

        // Social authentication resolves these rows before locking users.
        // Match that order when detaching an existing social account.
        TelegramAccount::query()->whereIn('user_id', $identityIds)->orderBy('id')->lockForUpdate()->get();
        VkAccount::query()->whereIn('user_id', $identityIds)->orderBy('id')->lockForUpdate()->get();

        return $this->snapshot($contacts);
    }

    /**
     * @param list<int> $identityIds
     * @param list<array{id: int, type: string, value: string, owner: int, owner_type: string}> $snapshot
     */
    public function releaseLocked(array $identityIds, array $snapshot): void
    {
        $this->assertTransaction();
        $contacts = $this->contacts($identityIds)->orderBy('id')->lockForUpdate()->get();
        if ($this->snapshot($contacts) !== $snapshot) {
            // A new/changed contact may require an advisory lock that we did not
            // acquire. Fail closed rather than taking locks out of order.
            throw new UserCannotBeChangedException('Контакты аккаунта изменились. Повторите удаление.', 409, AccountDeletionBlockReason::CONTACTS_CHANGED);
        }

        $ids = $contacts->modelKeys();
        ContactVerification::query()->whereIn('contact_id', $ids)
            ->where('status', ContactVerificationStatusEnum::PENDING->value)
            ->update(['status' => ContactVerificationStatusEnum::CANCELLED->value]);

        // Intentionally bypass Contact::saving here: ordinary contact edits
        // reserve historically verified addresses, account deletion releases them.
        // Leave the stored values and completed verification history intact.
        $this->contacts($identityIds)->whereKey($ids)->update([
            'verified_at' => null,
            'ownership_reserved' => false,
            'is_primary' => false,
            'is_public' => false,
            'is_rental_contact' => false,
        ]);

        // Retained votes must not silently recreate a released poll identity.
        // Mark every currently retained vote, not only the original poll.
        // The markers carry no new personal identifier and cascade with votes.
        $telegramIds = TelegramAccount::query()->whereIn('user_id', $identityIds)
            ->pluck('telegram_user_id');
        if ($telegramIds->isNotEmpty()) {
            DB::table('telegram_event_poll_votes')->whereIn('telegram_user_id', $telegramIds)
                ->orderBy('id')->chunkById(500, function ($votes): void {
                    DB::table('telegram_poll_identity_provisions')->insertOrIgnore(
                        $votes->map(fn ($vote) => ['vote_id' => $vote->id, 'created_at' => now()])->all(),
                    );
                });
        }

        TelegramAccount::query()->whereIn('user_id', $identityIds)->delete();
        VkAccount::query()->whereIn('user_id', $identityIds)->delete();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->whereIn('user_id', $identityIds)->delete();
        }
    }

    private function contacts(array $identityIds): Builder
    {
        return Contact::query()->withTrashed()
            ->whereIn('contactable_type', ['user', User::class])
            ->whereIn('contactable_id', $identityIds);
    }

    private function snapshot(iterable $contacts): array
    {
        $result = [];
        foreach ($contacts as $contact) {
            $result[] = [
                'id' => (int) $contact->id,
                'type' => $contact->type->value,
                'value' => (string) $contact->value,
                'owner' => (int) $contact->contactable_id,
                'owner_type' => (string) $contact->contactable_type,
            ];
        }

        return $result;
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Account contact release requires a database transaction.');
        }
    }
}
