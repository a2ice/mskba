<?php

namespace App\Modules\Event\Infrastructure\Providers;

use App\Modules\Admin\Presentation\Http\Controllers\AdminEventsController;
use App\Modules\Event\Domain\Events\EventChanged;
use App\Modules\Event\Domain\Models\GameRosterEntry;
use App\Modules\Event\Infrastructure\Http\Middleware\EnsureGameLifecycleState;
use App\Modules\Event\Infrastructure\Listeners\BroadcastChangedGames;
use App\Modules\Event\Infrastructure\Listeners\FinalizeGameInvitationTrust;
use App\Modules\Event\Infrastructure\Listeners\NotifyEventInvitationReconfirmation;
use App\Modules\Event\Infrastructure\Observers\GameRosterEntryObserver;
use App\Modules\Event\Presentation\Http\Controllers\EventDeletionController;
use App\Modules\Event\Presentation\Http\Controllers\EventManagementController;
use App\Modules\Event\Presentation\Http\Controllers\EventPublicationController;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

final class EventLifecycleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        GameRosterEntry::observe(GameRosterEntryObserver::class);
        Event::listen(EventChanged::class, BroadcastChangedGames::class);
        Event::listen(EventChanged::class, FinalizeGameInvitationTrust::class);
        Event::listen(EventChanged::class, NotifyEventInvitationReconfirmation::class);
        Event::listen(EventChanged::class, static function (EventChanged $event): void {
            if (config('features.invitations.event_participation')) {
                app(\App\Modules\Invitation\Application\Services\EventInvitationHistoryInvalidator::class)->event($event->eventId);
            }
        });
        $this->app['router']->pushMiddlewareToGroup('web', EnsureGameLifecycleState::class);

        Route::middleware(['web', 'auth'])
            ->get('/events/{event}/management', EventManagementController::class)
            ->name('events.management')
            ->defaults('breadcrumb', 'Управление мероприятием');

        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::get('/events/{event}/publications', [EventPublicationController::class, 'show'])->name('events.publications.show')->defaults('breadcrumb', 'Публикации');
            Route::post('/events/{event}/publications', [EventPublicationController::class, 'update'])->name('events.publications.update')->middleware('throttle:10,1');
            Route::get('/account/deleted-events', [EventDeletionController::class, 'index'])->name('account.events.deleted');
            Route::get('/events/{event}/lifecycle', [EventDeletionController::class, 'show'])->name('events.lifecycle.show');
            Route::post('/events/{event}/lifecycle/delete', [EventDeletionController::class, 'destroy'])->name('events.lifecycle.delete')->middleware('throttle:10,1');
            Route::post('/events/{event}/lifecycle/restore', [EventDeletionController::class, 'restore'])->name('events.lifecycle.restore')->middleware('throttle:10,1');
        });

        Route::middleware(['web', 'auth', 'can:access-admin-panel'])
            ->get('/admin/events/{event}', [AdminEventsController::class, 'show'])
            ->name('admin.events.show')
            ->defaults('breadcrumb', 'Мероприятие');

        View::composer([
            'theme::pages.events.show',
            'theme::pages.events.game-show',
        ], function ($view): void {
            $data = $view->getData();
            $event = $data['event'] ?? null;
            $game = $data['game']
                ?? ($event?->type->value === 'game' ? $event->primaryGame : null);

            // Public pages keep personal contextual actions, but never expose
            // forms that mutate the event or other participants. The explicit
            // game management route preserves the permissions resolved by its
            // controller and renders the operational controls.
            if (! ($data['managementMode'] ?? false)) {
                $view->with('effectivePermissions', collect());
            }

            if (($data['canManage'] ?? false) && $event !== null) {
                $view->with(
                    'contextManagementUrl',
                    $game !== null
                        ? route('events.games.manage', [$event->routeIdentifier(), $game->id])
                        : route('events.management', $event->routeIdentifier()),
                );
                $view->with(
                    'contextManagementLabel',
                    $game !== null ? 'Управление игрой' : 'Управление мероприятием',
                );
            }
        });
    }
}
