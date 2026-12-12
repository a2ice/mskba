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
    ): Response|RedirectResponse {
        try {
            $details = $showVenue->handle(
                $venue,
                $request->user(),
                $actors->resolveForRequest($request),
                $court,
            );
        } catch (\Exception $exception) {
            return ThemeResolver::page('venues.show', ['error' => [
                'message' => $exception->getMessage(),
                'code' => $exception->getCode(),
            ]]);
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
