<?php

namespace App\Modules\Venue\Application\Services;

use App\Modules\Contact\Domain\Enums\ContactTypeEnum;
use App\Modules\Contact\Domain\ValueObjects\ContactValue;
use App\Modules\Identity\Application\Services\UserPrivacyAccessService;
use App\Modules\Identity\Domain\Enums\UserPrivacySettingTypeEnum as Privacy;
use App\Modules\Venue\Domain\Models\Venue;
use InvalidArgumentException;

final readonly class PublicVenueManagerContacts
{
    public function __construct(private VenueAssignedManagerService $assignments, private UserPrivacyAccessService $privacy) {}

    /** Only contacts intentionally published to everyone, never identity fallback. */
    public function forVenue(Venue $venue): ?array
    {
        if (! $venue->isPubliclyVisible() || $venue->trashed()) {
            return null;
        }
        $user = $this->assignments->current($venue)?->user;
        if ($user === null || ! $this->privacy->allows($user, null, Privacy::CONTACTS)) {
            return null;
        }
        $contacts = [];
        foreach ($user->contacts()->where('is_public', true)->whereNotNull('verified_at')
            ->whereIn('type', [ContactTypeEnum::EMAIL->value, ContactTypeEnum::PHONE->value])
            ->orderByDesc('is_primary')->orderBy('id')->get() as $contact) {
            try {
                $value = (new ContactValue($contact->type, $contact->value))->value();
            } catch (InvalidArgumentException) {
                continue;
            }
            $contacts[] = ['value' => $value, 'href' => $contact->type === ContactTypeEnum::EMAIL
                ? 'mailto:'.str_replace('%40', '@', rawurlencode($value)) : 'tel:'.$value];
        }
        if ($contacts === []) {
            return null;
        }
        return ['name' => $this->privacy->allows($user, null, Privacy::PROFILE)
            ? $user->getFilamentName() : null, 'contacts' => $contacts];
    }
}
