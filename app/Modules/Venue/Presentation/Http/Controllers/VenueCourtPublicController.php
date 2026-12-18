<?php

namespace App\Modules\Venue\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Content\Application\Services\PageSeoResolver;
use App\Modules\Content\Domain\Enums\SeoEntityTypeEnum;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Venue\Application\UseCases\ShowVenueHandler;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class VenueCourtPublicController extends Controller
{
    public function __invoke(
        Request $request,
        string $venue,
        string $court,
        ShowVenueHandler $showVenue,
        CurrentActorResolver $actors,
        PageSeoResolver $pageSeo,
    ): Response|RedirectResponse|\Illuminate\Http\JsonResponse {
        try {
            $details = $showVenue->handle(
                $venue,
                $request->user(),
                $actors->resolveForRequest($request),
                $court,
            );
        } catch (\Exception $exception) {
            if ($request->routeIs('venues.courts.3d')) abort(404);
            return ThemeResolver::page('venues.show', ['error' => [
                'message' => $exception->getMessage(),
                'code' => $exception->getCode(),
            ]]);
        }

        if ($request->routeIs('venues.courts.3d')) {
            abort_unless(app(ThemeResolver::class)->active() === 'mskba_app', 404);
            $courtData = $details->selectedCourt;
            $preview = $courtData['scenePreview'] ?? null;
            abort_unless($preview, 404);
            if ($request->boolean('court_statistic')) {
                $courtModel = \App\Modules\Venue\Domain\Models\VenueCourt::query()->published()
                    ->where('venue_id',$details->id)->findOrFail($courtData['id']);
                return response()->json(\App\Modules\Venue\Application\Services\CourtStatisticContent::forCourt($courtModel,$request->user()))
                    ->header('Cache-Control','private, no-store')->header('X-Robots-Tag','noindex');
            }

            $schedule = collect($details->courtSchedules)->firstWhere('id', $courtData['id']);
            $preview['config'] = \App\Modules\Venue\Application\Services\Court3dPage::withOpeningHours($preview['config'], $schedule['weeklyHours'] ?? []);
            $canonical = route('venues.courts.3d', [$details->routeIdentifier(), $courtData['routeIdentifier']]);
            $returnUrl = route('venues.courts.show', [$details->routeIdentifier(), $courtData['routeIdentifier']]);
            $seo = \App\Modules\Venue\Application\Services\Court3dPage::seo($details->name, $courtData, $preview, $details->amenities, $details->address?->display ?: $details->rawAddress);
            $response = ThemeResolver::page('venues.court-3d', [
                'venue' => $details, 'court' => $courtData, 'preview' => $preview, 'returnUrl' => $returnUrl,
                'canonicalUrl' => $canonical, 'metaTitle' => $seo['title'], 'metaDescription' => $seo['description'], 'overviewText' => $seo['text'],
                'metaImage' => $details->featuredMedia[0]['url'] ?? null,
                'metaRobots' => 'noindex, follow',
                'structuredData' => ['@context'=>'https://schema.org','@type'=>'WebPage','name'=>$seo['title'],'description'=>$seo['description'],'url'=>$canonical,'inLanguage'=>'ru'],
            ]);
            // Viewer data and invitation tokens are private. Versioned JS and images retain browser caching.
            return $response->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, follow');
        }

        if ($request->boolean('venue_events_fragment')) {
            abort_unless(app(ThemeResolver::class)->active() === 'mskba_app', 404);
            $venueUpcomingEvents = app(\App\Modules\Venue\Application\Queries\VenueUpcomingEvents::class)->page($details);

            return response()->view('theme::pages.venues.partials.upcoming-event-items', compact('venueUpcomingEvents'))
                ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex');
        }

        $refreshFragment = $request->boolean('schedule_refresh_fragment');
        $scheduleRefresh = app(\App\Modules\VenueIntegration\Application\Services\VisitScheduleRefresh::class)
            ->forVenue($details->id, (int) $details->selectedCourt['id'], ! $refreshFragment && $request->isMethod('GET'));
        if ($refreshFragment) {
            return response()->view('theme::pages.venues.schedule-fragment', ['venue' => $details, 'scheduleRefresh' => $scheduleRefresh])
                ->header('Cache-Control', 'no-store');
        }

        $canonicalUrl = route('venues.courts.show', [
            $details->routeIdentifier(),
            $details->selectedCourt['routeIdentifier'],
        ]);

        $venueAddress = $details->address?->display ?: $details->rawAddress;
        $areaNoun = ($details->selectedCourt['environment'] ?? null) === 'outdoor' ? 'Корт' : 'Зал';
        $generatedDescription = $areaNoun.' «'.$details->selectedCourt['name'].'» площадки «'.$details->name.'»'
            .($venueAddress ? ' по адресу '.$venueAddress : '')
            .'. Характеристики, расписание и условия доступа на MSKBA.';
        $seoDescription = $details->shortDescription ?: $generatedDescription;

        $response = ThemeResolver::page('venues.show', [
            'venue' => $details,
            'scheduleRefresh' => $scheduleRefresh,
            ...$pageSeo->resolve(
                SeoEntityTypeEnum::VENUE,
                $details->id,
                $details->name.' · '.$details->selectedCourt['name'],
                $seoDescription,
                $canonicalUrl,
            ),
        ]);
        if ($request->has('game_invite') || $request->has('game_id')) {
            $response->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'private, no-store');
        }
        return $response;
    }
}
