<?php

namespace App\Modules\Content\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Content\Application\Services\VenueCatalogLandingIndexPolicy;
use App\Modules\Content\Application\Services\VenueCatalogLandingNavigation;
use App\Modules\Content\Domain\Models\VenueCatalogLanding;
use App\Modules\Venue\Application\UseCases\ListVenuesHandler;
use App\Modules\Content\Domain\Models\ContentItem;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Enums\EventVisibilityEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\SportsSection\Domain\Enums\SportsSectionStatusEnum;
use App\Modules\SportsSection\Domain\Models\SportsSection;
use App\Modules\Team\Domain\Models\Team;
use App\Modules\Tournament\Domain\Enums\TournamentStatusEnum;
use App\Modules\Tournament\Domain\Models\Tournament;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\Venue\Domain\Models\VenueCourt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SeoSitemapController extends Controller
{
    public function __invoke(): Response
    {
        $urls = collect([
            $this->entry(route('welcome')),
            $this->entry(route('news.index')),
            $this->entry(route('venues')),
            $this->entry(route('events.index')),
            $this->entry(route('events.index', ['type' => 'game'])),
            $this->entry(route('events.index', ['type' => 'training'])),
            $this->entry(route('teams.index')),
            $this->entry(route('tournaments.index')),
            $this->entry(route('sports-sections.index')),
            $this->entry(route('participants.players')),
            $this->entry(route('participants.coaches')),
            $this->entry(route('participants.index')),
        ]);

        $this->appendSource(
            $urls,
            'content',
            ContentItem::query()
                ->publishedInFeed()
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (ContentItem $content): string => route('news.show', $content->alias),
        );

        $this->appendSource(
            $urls,
            'venues',
            Venue::query()
                ->where('status', VenueStatusEnum::CONFIRMED->value)
                ->where('is_published', true)
                ->whereHas('courts', fn ($courts) => $courts->published())
                ->whereNull('canonical_venue_id')
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (Venue $venue): string => route('venues.show', $venue->routeIdentifier()),
        );

        $this->appendSource(
            $urls,
            'courts',
            VenueCourt::query()->published()
                ->join('venues', 'venues.id', '=', 'venue_courts.venue_id')
                ->whereNull('venues.deleted_at')
                ->where('venues.status', VenueStatusEnum::CONFIRMED->value)
                ->where('venues.is_published', true)
                ->whereNull('venues.canonical_venue_id')
                ->select(['venue_courts.id', 'venue_courts.alias', 'venue_courts.venue_id', 'venue_courts.updated_at', 'venues.alias as venue_alias'])
                ->orderBy('venue_courts.id'),
            fn (VenueCourt $court): string => route('venues.courts.show', [$court->venue_id.'-'.$court->venue_alias, $court->routeIdentifier()]),
        );

        $this->appendSource(
            $urls,
            'events',
            Event::query()
                ->where('visibility', EventVisibilityEnum::PUBLIC->value)
                ->whereIn('status', [EventStatusEnum::PUBLISHED->value, EventStatusEnum::COMPLETED->value])
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (Event $event): string => route('events.show', $event->routeIdentifier()),
        );

        $this->appendSource(
            $urls,
            'teams',
            Team::query()
                ->competitionEligible()
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (Team $team): string => route('teams.show', $team->routeIdentifier()),
        );

        $this->appendSource(
            $urls,
            'tournaments',
            Tournament::query()
                ->where('status', TournamentStatusEnum::CONFIRMED->value)
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (Tournament $tournament): string => route('tournaments.show', $tournament->routeIdentifier()),
        );

        $this->appendSource(
            $urls,
            'sports_sections',
            SportsSection::query()
                ->where('status', SportsSectionStatusEnum::ACTIVE->value)
                ->select(['id', 'alias', 'updated_at'])
                ->orderBy('id'),
            fn (SportsSection $section): string => route('sports-sections.show', $section->alias),
        );

        $policy = app(VenueCatalogLandingIndexPolicy::class);
        if ($policy->enabled(request())) {
            $this->appendSource(
                $urls,
                'venue_catalog_landings',
                VenueCatalogLanding::query()->where('is_active', true)
                    ->where('allow_indexing', true)->where('include_in_sitemap', true)->orderBy('id'),
                function (VenueCatalogLanding $landing) use ($policy): ?string {
                    $criteria = $landing->criteria();
                    $matches = app(ListVenuesHandler::class)->handle(null, null, $criteria,
                        configuredRentalOnly: (bool) ($criteria['rental_configured'] ?? false));

                    return $policy->eligible($landing, count($matches))
                        ? app(VenueCatalogLandingNavigation::class)->url($landing)
                        : null;
                },
            );
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .view('seo.sitemap', ['urls' => $urls->unique('loc')->sortBy('loc')->values()])->render();

        return response($xml)
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    /**
     * Dynamic sitemap sources are isolated from one another so one malformed
     * production record cannot turn the whole sitemap into a 500 response.
     *
     * @param Collection<int, array{loc: string, lastmod: string|null}> $urls
     */
    private function appendSource(Collection $urls, string $source, Builder $query, callable $urlResolver): void
    {
        try {
            foreach ($query->cursor() as $model) {
                try {
                    $url = $urlResolver($model);
                    if ($url === null) {
                        continue;
                    }
                    $urls->push($this->entry(
                        $url,
                        $model->updated_at?->toAtomString(),
                    ));
                } catch (Throwable $exception) {
                    Log::warning('Sitemap entry skipped because it could not be rendered.', [
                        'source' => $source,
                        'model_id' => $model->getKey(),
                        'exception' => $exception,
                    ]);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Sitemap source could not be loaded.', [
                'source' => $source,
                'exception' => $exception,
            ]);
        }
    }

    /** @return array{loc: string, lastmod: string|null} */
    private function entry(string $loc, ?string $lastmod = null): array
    {
        return compact('loc', 'lastmod');
    }
}
