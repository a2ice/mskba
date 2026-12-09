<?php

namespace App\Modules\PlayInterest\Application\Services;

use App\Modules\Favorites\Domain\Models\Favorite;
use App\Modules\PlayInterest\Domain\Models\PlayIntent;
use App\Modules\Identity\Domain\Models\Participation\PlayerSelfAssessment;
use App\Modules\Venue\Domain\Models\Venue;

final class VenueSubscriptionAudience
{
    public function __construct(private readonly RecommendVenuesForIntent $matcher) {}

    /** @return array{total:int,direct_count:int,matched_count:int,direct:array,matched:array} */
    public function forVenue(Venue $venue): array
    {
        $venue->loadMissing(['location.address', 'amenities']);
        $viewer = auth()->user()?->canonical();
        $viewerId = $viewer?->id;
        $profiles = app(\App\Modules\Identity\Application\Services\PublicUserProfileService::class);
        $subscriptions = PlayIntent::query()
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($query) use ($venue): void {
                $query->where('venue_id', $venue->id)
                    ->orWhereNull('venue_id')
                    ->orWhere('include_similar_venues', true);
            })
            ->with(['user.profile.activeAvatar', 'user.telegramAccount', 'user.vkAccount', 'user.playerProfile.positions', 'user.playerProfile.selfAssessment'])
            ->get();

        $byUser = [];
        foreach ($subscriptions as $subscription) {
            $user = $subscription->user;
            if ($user === null || $user->isBlocked()) {
                continue;
            }
            $direct = $subscription->venue_id !== null && (int) $subscription->venue_id === (int) $venue->id;
            if (! $direct && ! $this->matcher->matchesVenue($subscription, $venue)) {
                continue;
            }
            $id = (int) $user->canonical()->id;
            $byUser[$id] ??= ['direct' => false, 'public' => false, 'user' => $user];
            $byUser[$id]['direct'] = $byUser[$id]['direct'] || $direct;
            // Publicity is consented per subscription, not globally per user.
            // Any *matching active* subscription with opt-in permits displaying
            // the player's profile for this venue; private subscriptions remain
            // counted but must not veto a different explicit public opt-in.
            $byUser[$id]['public'] = $byUser[$id]['public'] || (bool) $subscription->show_on_venue;
        }

        // A favorite is a direct venue interest in its own right. It does not
        // require a PlayIntent, which represents a separate game-preference search.
        // Preserve direct historical subscriptions for backward compatibility,
        // and deduplicate both kinds by the canonical user.
        $favorites = Favorite::query()
            ->where('entity_type', 'venue')
            ->where('entity_id', $venue->id)
            ->whereNull('trashed_at')
            ->whereNotNull('user_id')
            ->with(['user.profile.activeAvatar', 'user.telegramAccount', 'user.vkAccount', 'user.playerProfile.positions', 'user.playerProfile.selfAssessment'])
            ->get();
        foreach ($favorites as $favorite) {
            $user = $favorite->user;
            if ($user === null || $user->isBlocked() || $user->canonical()->isBlocked()) {
                continue;
            }
            $id = (int) $user->canonical()->id;
            $byUser[$id] ??= ['direct' => false, 'public' => false, 'user' => $user];
            $byUser[$id]['direct'] = true;
            // Saving a favorite is not consent to reveal the player's avatar
            // or sporting characteristics to others.
        }

        $directUsers = [];
        $matchedUsers = [];
        foreach ($byUser as $row) {
            $user = $row['user'];
            $isSelf = $viewerId !== null && (int) $viewerId === (int) $user->canonical()->id;
            $public = $row['public'];
            $canViewDetails = $public || $isSelf;
            $player = $canViewDetails ? $user->playerProfile : null;
            $positions = $player?->positions?->map(fn ($position) => $position->position?->label())
                ->filter()->values()->all() ?? [];
            $experience = $player?->experience_started_year
                ? max(0, now()->year - (int) $player->experience_started_year) : null;
            $skills = [];
            if ($player?->selfAssessment) {
                foreach (PlayerSelfAssessment::SKILLS as $attribute => $label) {
                    $score = $player->selfAssessment->{$attribute};
                    if ($score !== null) {
                        $skills[] = ['label' => $label, 'value' => (int) $score];
                    }
                }
            }
            $data = [
                // Username remains public in a venue audience; opt-out hides
                // the avatar and game characteristics, not the account login.
                'name' => $public
                    ? ($user->username ?: (trim(($user->profile?->first_name ?? '').' '.($user->profile?->last_name ?? '')) ?: 'Игрок'))
                    : ($user->username ?: 'Игрок'),
                'avatar' => $canViewDetails
                    ? $profiles->avatarProjection($user, $viewer)['avatar_url']
                    : null,
                'positions' => $positions,
                'experience_years' => $canViewDetails ? $experience : null,
                'height_cm' => $canViewDetails ? $player?->height_cm : null,
                'weight_kg' => $canViewDetails ? $player?->weight_kg : null,
                'body_type' => $canViewDetails ? $player?->body_type?->label() : null,
                'skills' => $canViewDetails ? $skills : [],
                'is_self' => $isSelf,
                'can_view_details' => $canViewDetails,
                'public' => $public,
            ];
            if ($row['direct']) {
                $directUsers[] = $data;
            } else {
                $matchedUsers[] = $data;
            }
        }

        return [
            'total' => count($byUser),
            'direct_count' => count($directUsers),
            'matched_count' => count($matchedUsers),
            'direct' => $directUsers,
            'matched' => $matchedUsers,
        ];
    }
}
