<?php

namespace App\Modules\Event\Presentation\Http\Middleware;

use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProtectPreparationDraft
{
    public function handle(Request $request, Closure $next): Response
    {
        $identifier = $request->route('event');
        if (is_string($identifier) && ! $request->routeIs('events.show', 'events.drafts.save', 'events.drafts.check', 'events.drafts.publish', 'events.booking.quote', 'events.booking.store', 'events.booking.link', 'events.booking.attach')) {
            $draft = Event::query()->whereRouteIdentifier($identifier)
                ->where('draft_first', true)->where('status', EventStatusEnum::DRAFT->value)->exists();
            if ($draft && $request->routeIs('events.participation-invitations.index', 'events.participation-invitations.store')) {
                // A narrow exception to the draft barrier: only the invitation
                // workspace, and only while the domain grants access. All
                // other event routes remain protected.
                $record = Event::query()->whereRouteIdentifier($identifier)->firstOrFail();
                abort_unless(app(\App\Modules\Invitation\Application\Services\EventParticipationInvitationService::class)
                    ->canOpenInvitationWorkspace($record, $request->user()), 404);
            } else {
                abort_if($draft, 404);
            }
        }

        return $next($request);
    }
}
