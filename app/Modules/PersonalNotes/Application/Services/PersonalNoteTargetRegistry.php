<?php

namespace App\Modules\PersonalNotes\Application\Services;

use App\Modules\Content\Domain\Enums\ContentStatusEnum;
use App\Modules\Content\Domain\Enums\ContentTypeEnum;
use App\Modules\Content\Domain\Models\ContentItem;
use App\Modules\Event\Application\UseCases\ShowEventHandler;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Event\Domain\Models\Game;
use App\Modules\Identity\Application\Services\PublicUserProfileService;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\League\Domain\Models\League;
use App\Modules\League\Domain\Models\LeagueSeason;
use App\Modules\Shop\Application\Services\ShopCatalogService;
use App\Modules\Shop\Domain\Models\ShopProduct;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Application\Services\TeamManagementAccess;
use App\Modules\Team\Domain\Enums\TeamStatusEnum;
use App\Modules\Team\Domain\Models\Team;
use App\Modules\Tournament\Application\Services\TournamentAccess;
use App\Modules\Tournament\Domain\Enums\TournamentStatusEnum;
use App\Modules\Tournament\Domain\Models\Tournament;
use App\Modules\Venue\Application\Services\VenueAccessResolver;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use App\Modules\VenueBooking\Application\Services\VenueBookingAuthorization;
use App\Modules\VenueBooking\Application\Services\VenueRentalPreRequests;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Support\Features\FeatureFlags;
use App\Support\Features\VenueRentalFeature;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Stable type aliases only; a client cannot instantiate arbitrary model classes.
 * Reuses existing domain access checks rather than treating a note as a grant.
 */
final class PersonalNoteTargetRegistry
{
    public const TYPES = [
        'user' => 'Участники',
        'venue' => 'Площадки',
        'court' => 'Залы и корты',
        'event' => 'Мероприятия',
        'game' => 'Игры',
        'team' => 'Команды',
        'tournament' => 'Турниры',
        'league' => 'Лиги',
        'season' => 'Сезоны',
        'sports_section' => 'Спортивные секции',
        'product' => 'Товары',
        'content' => 'Материалы',
        'venue_booking' => 'Бронирования',
        'venue_pre_request' => 'Заявки на аренду',
    ];

    /** @return array{type: string, id: int, title: string, url: string}|null */
    public function describe(User $viewer, ?Actor $actor, string $type, int $id): ?array
    {
        return $this->describeMany($viewer, $actor, $type, [$id])[$id] ?? null;
    }

    /**
     * Fetch target models in a batch per type. Context-sensitive access still
     * uses the corresponding domain policy (not a public-only fallback).
     *
     * @param  list<int>  $ids
     * @return array<int, array{type: string, id: int, title: string, url: string}>
     */
    public function describeMany(User $viewer, ?Actor $actor, string $type, array $ids): array
    {
        if ($ids === [] || ! isset(self::TYPES[$type])) {
            return [];
        }

        $result = [];
        foreach ($this->targets($type, $ids) as $target) {
            $description = $this->project($viewer, $actor, $type, $target);
            if ($description !== null) {
                $result[(int) $target->getKey()] = $description;
            }
        }

        return $result;
    }

    /** @return Collection<int, Model> */
    private function targets(string $type, array $ids): Collection
    {
        return match ($type) {
            'user' => User::query()->whereKey($ids)->with('profile')->get(),
            'venue' => Venue::query()->whereKey($ids)->get(),
            'court' => VenueCourt::query()->whereKey($ids)->published()->with('venue')->get(),
            'event' => Event::query()->whereKey($ids)->get(),
            'game' => Game::query()->whereKey($ids)->with('event')->get(),
            'team' => Team::query()->whereKey($ids)->get(),
            'tournament' => Tournament::query()->whereKey($ids)->get(),
            'league' => League::query()->whereKey($ids)->whereIn('status', ['active', 'archived'])->get(),
            'season' => LeagueSeason::query()->whereKey($ids)->whereIn('status', ['active', 'archived'])
                ->whereHas('league', fn ($query) => $query->whereIn('status', ['active', 'archived']))->with('league')->get(),
            'sports_section' => config('features.sports_sections.enabled')
                ? SportsSection::query()->whereKey($ids)->where('status', SportsSectionStatusEnum::ACTIVE)->get() : collect(),
            'product' => ShopProduct::query()->whereKey($ids)->where('status', 'published')
                ->whereHas('categories', fn ($query) => $query->whereIn(
                    'shop_categories.id', app(ShopCatalogService::class)->visibleCategoryIds(),
                ))->get(),
            'content' => ContentItem::query()->whereKey($ids)->where('status', ContentStatusEnum::PUBLISHED)
                ->where(fn ($query) => $query->where('type', ContentTypeEnum::FAQ)->orWhere(
                    fn ($feed) => $feed->publishedInFeed(),
                ))->get(),
            'venue_booking' => $this->rentalEnabled()
                ? VenueBooking::query()->whereKey($ids)->with(['venue', 'preRequest'])->get() : collect(),
            'venue_pre_request' => $this->rentalEnabled()
                ? VenueRentalPreRequest::query()->whereKey($ids)->with(['venue', 'court'])->get() : collect(),
            default => collect(),
        };
    }

    /** @return array{type: string, id: int, title: string, url: string}|null */
    private function project(User $viewer, ?Actor $actor, string $type, Model $target): ?array
    {
        $title = $target->name ?? $target->title ?? '';
        $url = null;
        switch ($type) {
            case 'user':
                $subject = $target->canonical();
                $profiles = app(PublicUserProfileService::class);
                if ($target->isBlocked() || ! $profiles->canPreview($subject, $viewer)) {
                    return null;
                }
                $profile = $profiles->preview($subject, $viewer);
                $target = $subject;
                $title = $profile['name'];
                $url = $profile['url'];
                break;
            case 'venue':
                if (! app(VenueAccessResolver::class)->canView($viewer, $target, $actor)) {
                    return null;
                }
                $url = route('venues.show', $target->routeIdentifier());
                break;
            case 'court':
                if ($target->venue === null || ! app(VenueAccessResolver::class)->canView($viewer, $target->venue, $actor)) {
                    return null;
                }
                $title = $target->venue->name.' · '.$target->publicName();
                $url = route('venues.courts.show', [$target->venue->routeIdentifier(), $target->routeIdentifier()]);
                break;
            case 'event':
                if (! $this->canViewEvent($target, $actor)) {
                    return null;
                }
                $url = route('events.show', $target->routeIdentifier());
                break;
            case 'game':
                $event = $target->event;
                if ($event === null || ! $this->canViewEvent($event, $actor) || ! $target->hasSportConfiguration()
                    || (! $target->uses_event_planning && $event->type->value === 'game')) {
                    return null;
                }
                $title = $target->title ?: $event->title;
                $url = route('events.games.show', [$event->routeIdentifier(), $target->id]);
                break;
            case 'team':
                $public = $target->temporary_for_event_id === null
                    && in_array($target->status, [TeamStatusEnum::ACTIVE, TeamStatusEnum::ARCHIVED], true);
                if (! $public && ($actor === null || ! app(TeamManagementAccess::class)->canManage($target, $actor))) {
                    return null;
                }
                $url = route('teams.show', $target->routeIdentifier());
                break;
            case 'tournament':
                if ($target->status === TournamentStatusEnum::UNCONFIRMED
                    && ($actor === null || ! app(TournamentAccess::class)->canManage($target, $actor))) {
                    return null;
                }
                $url = route('tournaments.show', $target->routeIdentifier());
                break;
            case 'league':
                $url = route('leagues.show', $target->alias);
                break;
            case 'season':
                $title = $target->league->name.' · '.$target->name;
                $url = route('leagues.seasons.show', [$target->league->alias, $target->id]);
                break;
            case 'sports_section':
                $url = route('sports-sections.show', $target);
                break;
            case 'product':
                $url = route('shop.product', $target->slug);
                break;
            case 'content':
                // Explicit internal destination, never an editor-provided external link.
                $url = $target->type === ContentTypeEnum::FAQ
                    ? route('faq.show', $target->alias) : route('news.show', $target->alias);
                break;
            case 'venue_booking':
                if ($actor === null || $target->venue === null) {
                    return null;
                }
                try {
                    app(VenueBookingAuthorization::class)->assertCanView($actor, $target, $target->venue);
                } catch (VenueBookingTransitionException) {
                    return null;
                } catch (HttpExceptionInterface $exception) {
                    if (in_array($exception->getStatusCode(), [403, 404], true)) {
                        return null;
                    }
                    throw $exception;
                }
                $title = 'Бронирование · '.$target->venue->name;
                $url = route('account.venue-bookings.show', $target);
                break;
            case 'venue_pre_request':
                if (! app(VenueRentalPreRequests::class)->can($viewer, $target)) {
                    return null;
                }
                $title = 'Заявка на аренду · '.($target->venue?->name ?? 'Площадка');
                $url = route('account.venue-pre-requests.show', $target);
                break;
        }

        return $url === null ? null : [
            'type' => $type, 'id' => (int) $target->getKey(), 'title' => (string) $title, 'url' => $url,
        ];
    }

    private function canViewEvent(Event $event, ?Actor $actor): bool
    {
        // The preparation-draft page has an additional organizer-only guard.
        if ($event->isPreparationDraft()
            && ($actor?->user === null || $actor->user->canonical()->id !== $event->organizerActor?->user?->canonical()->id)) {
            return false;
        }

        return app(ShowEventHandler::class)->canView($event, $actor);
    }

    private function rentalEnabled(): bool
    {
        return app(FeatureFlags::class)->enabled(VenueRentalFeature::RENTAL_FLOW);
    }
}
