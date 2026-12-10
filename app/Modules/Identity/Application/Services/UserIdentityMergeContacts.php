<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\Enums\ContactVerificationStatusEnum;
use App\Modules\Contact\Domain\Models\Contact;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Vk\Domain\Models\VkAccount;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class UserIdentityMergeContacts
{
    /** Preserve contact IDs and history; the canonical contact query joins the two families. */
    public function combineLocked(User $primary, array $primaryIds, array $sourceIds): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Contact consolidation requires a merge transaction.');
        }

        $contacts = Contact::query()->where('contactable_type', 'user')
            ->whereIn('contactable_id', [...$primaryIds, ...$sourceIds])
            ->orderBy('id')->lockForUpdate()->get();
        $rank = static fn (Contact $contact): array => [
            $contact->hasBeenVerified() ? 0 : 1,
            in_array((int) $contact->contactable_id, $primaryIds, true) ? 0 : 1,
            $contact->is_primary ? 0 : 1,
            (int) $contact->id,
        ];

        // Old codes must not become proofs for a different account. Confirmed
        // contact ownership is preserved; unfinished verification is not.
        foreach ($contacts->whereIn('contactable_id', $sourceIds) as $contact) {
            $this->cancelPending($contact);
        }

        $preferredPrimary = $contacts->filter(fn (Contact $contact): bool => $contact->is_primary
            && $contact->hasBeenVerified() && in_array((int) $contact->contactable_id, $primaryIds, true))
            ->sortBy(fn (Contact $contact): array => [(int) $contact->contactable_id === (int) $primary->id ? 0 : 1, (int) $contact->id])
            ->first();
        $preferredKey = $preferredPrimary ? $this->contactKey($preferredPrimary) : null;

        $retained = collect();
        foreach ($contacts->groupBy(fn (Contact $contact): string => $this->contactKey($contact)) as $group) {
            $ordered = $group->sortBy($rank)->values();
            $winner = $ordered->first();
            $wasPrimary = $group->contains('is_primary', true);
            foreach ($ordered->skip(1) as $duplicate) {
                $this->cancelPending($duplicate);
                // Keep historical verified/reserved ownership. For email there
                // can only be one reserved row because of the database key.
                $duplicate->forceFill(['is_primary' => false, 'is_public' => false, 'is_rental_contact' => false])->save();
                $duplicate->delete();
            }
            $winner->forceFill(['is_primary' => $wasPrimary])->save();
            $retained->push($winner);
        }

        // The current model has one global primary contact, not one per type.
        $main = ($preferredKey === null ? null : $retained->first(fn (Contact $contact): bool => $this->contactKey($contact) === $preferredKey))
            ?? $retained->sortBy($rank)->first();
        if ($main !== null) {
            foreach ($retained as $contact) {
                $contact->forceFill(['is_primary' => $contact->id === $main->id])->save();
            }
        }

        // Provider bindings carry unique external IDs; distinct bindings are
        // retained. Move only the binding, not the physical source identity.
        foreach ([TelegramAccount::class, VkAccount::class] as $model) {
            $model::query()->whereIn('user_id', $sourceIds)->update([
                'user_id' => $primary->id,
                'identity_merged_at' => now(),
            ]);
        }
    }

    private function cancelPending(Contact $contact): void
    {
        $contact->verifications()->where('status', ContactVerificationStatusEnum::PENDING->value)
            ->update(['status' => ContactVerificationStatusEnum::CANCELLED->value]);
    }

    public function contactKey(Contact $contact): string
    {
        $value = (string) $contact->value;
        // A provider numeric ID is not a mutable username. Never infer
        // equivalence between a username and a different verified provider ID.
        if (in_array($contact->type, [ContactTypeEnum::TELEGRAM, ContactTypeEnum::VK], true) && ctype_digit($value)) {
            return $contact->type->value.':id:'.$value;
        }
        try {
            $value = (new ContactValue($contact->type, $value))->value();
        } catch (InvalidArgumentException) {
            $value = trim($value);
        }

        return $contact->type->value.':'.$value;
    }
}
