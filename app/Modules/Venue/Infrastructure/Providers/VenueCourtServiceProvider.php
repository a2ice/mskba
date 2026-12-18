<?php

namespace App\Modules\Venue\Infrastructure\Providers;

use App\Modules\Venue\Presentation\Http\Controllers\VenueCourtController;
use App\Modules\Venue\Presentation\Http\Controllers\ManagementScheduleController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueCourtSettingsController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueCourtPhotoController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueCourtPublicController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueTariffGridController;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;

final class VenueCourtServiceProvider extends RouteServiceProvider
{
    public function boot(): void
    {
        parent::boot();
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class,
            [\App\Modules\Venue\Application\Services\CourtVisits::class, 'onLogin']);

        $this->routes(function (): void {
            Route::middleware('web')->group(function (): void {
                Route::get('/venues/{venue}/courts/{court}', VenueCourtPublicController::class)
                    ->name('venues.courts.show');
                Route::get('/venues/{venue}/courts/{court}/3d', VenueCourtPublicController::class)
                    ->name('venues.courts.3d');
                Route::prefix('/court-games/{court}')->whereNumber('court')->group(function (): void {
                    Route::post('/visits', \App\Modules\Venue\Presentation\Http\Controllers\CourtVisitController::class)
                        ->block(10, 5)->middleware('throttle:90,1')->name('court-games.visits');
                    Route::get('/desk', \App\Modules\Venue\Presentation\Http\Controllers\CourtDeskController::class)
                        ->middleware('throttle:60,1')->name('court-games.desk');
                    Route::get('/', [\App\Modules\Venue\Presentation\Http\Controllers\CourtGameController::class, 'show'])->middleware('throttle:600,1')->name('court-games.show');
                    Route::post('/command', [\App\Modules\Venue\Presentation\Http\Controllers\CourtGameController::class, 'command'])->middleware('throttle:600,1')->name('court-games.command');
                    Route::post('/shots', [\App\Modules\Venue\Presentation\Http\Controllers\CourtGameController::class, 'shots'])->middleware('throttle:30,1')->name('court-games.shots');
                    Route::post('/register', [\App\Modules\Venue\Presentation\Http\Controllers\CourtGameController::class, 'register'])->middleware('throttle:5,1')->name('court-games.register');
                });

            });

            Route::middleware(['web', 'auth'])->prefix('backoffice/venues/{venue}/schedule-studio-data')
                ->where(['venue' => '[0-9]+'])->name('backoffice.venues.schedule-studio.')->group(function (): void {
                    Route::get('/', ManagementScheduleController::class)->middleware('throttle:30,1')->name('read');
                    Route::post('/tariffs', [ManagementScheduleController::class, 'applyTariff'])->middleware('throttle:15,1')->name('tariffs');
                    Route::post('/hours', [ManagementScheduleController::class, 'applyHours'])->middleware('throttle:15,1')->name('hours');
                    Route::post('/occupancy', [ManagementScheduleController::class, 'applyOccupancy'])->middleware('throttle:15,1')->name('occupancy');
                    Route::get('/requests', \App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioRequestsController::class)->middleware('venue-rental-feature:rental_flow')->middleware('throttle:30,1')->name('requests');
                    Route::get('/external-rentals', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'index'])->middleware('venue-rental-feature:rental_flow')->middleware('throttle:30,1')->name('external-rentals');
                    Route::post('/external-rentals', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'store'])->middleware('venue-rental-feature:rental_flow')->middleware('throttle:20,1')->name('external-rentals.store');
                    Route::post('/integration-preview', [ManagementScheduleController::class, 'previewIntegration'])->middleware('throttle:10,1')->name('integration-preview');
                    Route::post('/integration-apply', [ManagementScheduleController::class, 'applyIntegration'])->middleware('throttle:10,1')->name('integration-apply');
                });

            Route::middleware(['web', 'auth'])->get('/backoffice/venues/{venue}/courts/{court}/visual', [VenueCourtController::class, 'visualEditor'])
                ->name('backoffice.venues.courts.visual.edit');

            Route::middleware(['web', 'auth'])->put('/backoffice/venues/{venue}/courts/{court}/visual', [VenueCourtController::class, 'update'])
                ->name('backoffice.venues.courts.visual.update');

            Route::middleware(['web', 'auth'])->group(function (): void {
                Route::get('/account/venues/{venue}/booking-schedule', [ManagementScheduleController::class, 'bookingWorkspace'])
                    ->whereNumber('venue')->name('account.venues.booking-schedule');
                Route::get('/account/venues/{venue}/schedule-studio', ManagementScheduleController::class)
                    ->middleware('throttle:30,1')->whereNumber('venue')->name('account.venues.schedule-studio.read');
                Route::post('/account/venues/{venue}/schedule-studio/tariffs', [ManagementScheduleController::class, 'applyTariff'])
                    ->middleware('throttle:15,1')->whereNumber('venue')->name('account.venues.schedule-studio.tariffs');
                Route::post('/account/venues/{venue}/schedule-studio/hours', [ManagementScheduleController::class, 'applyHours'])
                    ->middleware('throttle:15,1')->whereNumber('venue')->name('account.venues.schedule-studio.hours');
                Route::post('/account/venues/{venue}/schedule-studio/occupancy', [ManagementScheduleController::class, 'applyOccupancy'])
                    ->middleware('throttle:15,1')->whereNumber('venue')->name('account.venues.schedule-studio.occupancy');
                Route::post('/account/venues/{venue}/schedule-studio/integration-preview', [ManagementScheduleController::class, 'previewIntegration'])
                    ->middleware('throttle:10,1')->whereNumber('venue')->name('account.venues.schedule-studio.integration-preview');
                Route::post('/account/venues/{venue}/schedule-studio/integration-apply', [ManagementScheduleController::class, 'applyIntegration'])
                    ->middleware('throttle:10,1')->whereNumber('venue')->name('account.venues.schedule-studio.integration-apply');
                Route::get('/account/venues/{venue}/tariff-grid', [VenueTariffGridController::class, 'edit'])
                    ->whereNumber('venue')->name('account.venues.tariff-grid.edit');
                Route::post('/account/venues/{venue}/tariff-grid', [VenueTariffGridController::class, 'store'])
                    ->middleware('throttle:30,1')->whereNumber('venue')->name('account.venues.tariff-grid.store');
                Route::get('/account/venues/{venue}/courts', [VenueCourtController::class, 'index'])
                    ->name('account.venues.courts.index');
                Route::post('/account/venues/{venue}/courts', [VenueCourtController::class, 'store'])
                    ->name('account.venues.courts.store');
                Route::put('/account/venues/{venue}/courts/{court}', [VenueCourtController::class, 'update'])
                    ->name('account.venues.courts.update');
                Route::put('/account/venues/{venue}/courts/{court}/settings', [VenueCourtSettingsController::class, 'updatePolicy'])
                    ->name('account.venues.courts.settings.update');
                Route::put('/account/venues/{venue}/courts/{court}/schedule', [VenueCourtSettingsController::class, 'updateSchedule'])
                    ->name('account.venues.courts.schedule.update');
                Route::post('/account/venues/{venue}/courts/{court}/prices', [VenueCourtSettingsController::class, 'storePrice'])
                    ->name('account.venues.courts.prices.store');
                Route::delete('/account/venues/{venue}/courts/{court}/prices/{price}', [VenueCourtSettingsController::class, 'destroyPrice'])
                    ->whereNumber('price')->name('account.venues.courts.prices.destroy');
                Route::post('/account/venues/{venue}/courts/{court}/calendar-prices', [VenueCourtSettingsController::class, 'storeCalendarPrice'])
                    ->name('account.venues.courts.calendar-prices.store');
                Route::delete('/account/venues/{venue}/courts/{court}/calendar-prices/{price}', [VenueCourtSettingsController::class, 'destroyCalendarPrice'])
                    ->whereNumber('price')->name('account.venues.courts.calendar-prices.destroy');
                Route::post('/account/venues/{venue}/courts/{court}/primary', [VenueCourtController::class, 'makePrimary'])
                    ->name('account.venues.courts.primary');
                Route::delete('/account/venues/{venue}/courts/{court}', [VenueCourtController::class, 'destroy'])
                    ->name('account.venues.courts.destroy');

                Route::post('/account/venues/{venue}/courts/{court}/photos', [VenueCourtPhotoController::class, 'store'])
                    ->middleware('throttle:10,1')
                    ->name('account.venues.courts.photos.store');
                Route::patch('/account/venues/{venue}/courts/{court}/photos/{photo}/activate', [VenueCourtPhotoController::class, 'activate'])
                    ->middleware('throttle:20,1')
                    ->whereNumber('photo')
                    ->name('account.venues.courts.photos.activate');
                Route::delete('/account/venues/{venue}/courts/{court}/photos/{photo}', [VenueCourtPhotoController::class, 'destroy'])
                    ->middleware('throttle:20,1')
                    ->whereNumber('photo')
                    ->name('account.venues.courts.photos.destroy');
            });
        });
    }
}
