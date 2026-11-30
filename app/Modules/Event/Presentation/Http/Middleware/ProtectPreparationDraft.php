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
            abort_if($draft, 404);
        }

        return $next($request);
    }
}
