<?php

namespace App\Modules\VenueBooking\Presentation\Http\Support;

use App\Modules\Identity\Application\Services\PersonalDataDistributionConsentService;
use App\Modules\Identity\Domain\Models\User;
use Illuminate\Http\Request;

final class RentalInquiryIntentSession
{
    public const KEY = 'rental.inquiry_intent';

    public function ready(User $user): bool
    {
        $user = $user->canonical();
        return app(\App\Modules\VenueBooking\Application\Services\RentalInquiryCustomerAccess::class)->allows($user) && $user->hasVerifiedPrimaryContact()
            && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && ! app(PersonalDataDistributionConsentService::class)->requiresSetup($user);
    }

    /** Bind only after the visitor returns to the staged question while authenticated. */
    public function bind(Request $request, User $user, array $draft): void
    {
        $user = $user->canonical();
        abort_unless(! isset($draft['user_id']) || (int) $draft['user_id'] === (int) $user->id, 403);
        $request->session()->put(self::KEY.'.user_id', $user->id);
    }

    /** Return to a fixed internal page, not a mutating action or arbitrary URL. */
    public function confirmationReturn(Request $request, User $user): ?string
    {
        $draft = $request->session()->get(self::KEY);
        if (! config('features.venue_rental.rental_flow') || ! is_array($draft)
            || ($draft['expires_at'] ?? 0) < now()->timestamp
            || (int) ($draft['user_id'] ?? 0) !== (int) $user->canonical()->id
            || ! $this->ready($user->fresh())) {
            return null;
        }
        return route('venues.pre-requests.resume', [$draft['venue_id'], $draft['token']]);
    }
}
