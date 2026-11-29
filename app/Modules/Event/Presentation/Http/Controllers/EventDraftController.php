<?php

namespace App\Modules\Event\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Event\Application\Services\EventDraftEditor;
use App\Modules\Event\Domain\Enums\EventStatusEnum;
use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EventDraftController extends Controller
{
    public function index(Request $request): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('account.my-events', ['status' => 'draft']);
    }

    public function save(Request $request, string $event, string $section, CurrentActorResolver $actors, EventDraftEditor $editor): JsonResponse
    {
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $result = DB::transaction(function () use ($event, $section, $actor, $request, $editor): array {
            $draft = $this->owned($event, $actor);
            abort_unless($draft->isPreparationDraft(), 409);
            $before = $draft->draft_applied_sections ?? [];
            $summary = $editor->apply($draft, $actor, $section, $request->all());
            return ['summary' => $summary, 'invalidated' => array_values(array_diff($before, $draft->draft_applied_sections ?? [])),
                'version' => $draft->participation_confirmation_version];
        }, 3);

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, string $event, CurrentActorResolver $actors, EventDraftEditor $editor): JsonResponse
    {
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $published = DB::transaction(function () use ($event, $actor, $request, $editor): Event {
            $draft = $this->owned($event, $actor);
            if ($draft->status === EventStatusEnum::PUBLISHED) {
                return $draft;
            }
            abort_unless($draft->isPreparationDraft(), 409);
            $sections = $request->validate(['sections' => ['sometimes', 'array:base,schedule,participants,pricing,rental,settings'],
                'sections.*' => ['array']])['sections'] ?? [];
            $editor->publish($draft, $actor, $sections);
            return $draft;
        }, 3);

        return response()->json(['event_url' => route('events.show', $published->routeIdentifier())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function check(Request $request, string $event, CurrentActorResolver $actors, EventDraftEditor $editor): JsonResponse
    {
        $actor = $actors->resolveForRequest($request) ?? abort(403);
        $sections = $request->validate(['sections' => ['sometimes', 'array:base,schedule,participants,pricing,settings'], 'sections.*' => ['array']])['sections'] ?? [];
        // Simulate the same section application, roll back every write, never publish.
        DB::beginTransaction();
        try {
            $draft = $this->owned($event, $actor);
            abort_unless($draft->isPreparationDraft(), 409);
            $errors = $editor->publicationErrors($draft, $editor->applySections($draft, $actor, $sections));
        } finally {
            DB::rollBack();
        }
        return response()->json(['errors' => $errors], $errors === [] ? 200 : 422)->header('Cache-Control', 'private, no-store');
    }

    private function owned(string $identifier, Actor $actor): Event
    {
        $draft = Event::query()->whereRouteIdentifier($identifier)->where('draft_first', true)->lockForUpdate()->firstOrFail();
        $user = $actor->user?->canonical();
        abort_unless($user !== null && ! $user->isBlocked() && ! $user->trashed()
            && $draft->organizerActor?->user?->canonical()->id === $user->id, 404);
        abort_unless(app(\App\Modules\Identity\Application\Services\VerifiedContactOperationalPermissionGranter::class)->hasVerifiedContact($user)
            && app(\App\Modules\Identity\Application\Services\UserOperationalPermissionChecker::class)->allows($user, \App\Modules\Identity\Domain\Enums\UserOperationalPermissionEnum::CREATE_EVENT), 403);
        return $draft;
    }
}
