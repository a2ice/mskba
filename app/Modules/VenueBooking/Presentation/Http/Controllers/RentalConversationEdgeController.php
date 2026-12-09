<?php

namespace App\Modules\VenueBooking\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\CurrentActorResolver;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\VenueBooking\Application\Services\RentalConversationAccess;
use App\Modules\VenueBooking\Application\Services\RentalConversationCards;
use App\Modules\Notification\Application\Services\AccountConversationRail;
use App\Presentation\Theming\ThemeResolver;
use App\Modules\VenueBooking\Application\Services\RentalConversationMessages;
use App\Modules\VenueBooking\Application\Services\RentalConversationReads;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Domain\Models\RentalConversationMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\RedirectResponse;

final class RentalConversationEdgeController extends Controller
{
    public function show(Request $request, RentalConversationEdge $edge, CurrentActorResolver $actors,
        RentalConversationCards $cards, RentalConversationMessages $messages, AccountConversationRail $rail): Response
    {
        $actor = $this->actor($request, $actors);
        $card = $cards->card($edge, $actor);
        abort_if($card === null, 403);
        $data = $request->validate(['before_id' => ['nullable', 'integer', 'min:1']]);
        $page = $messages->recent($edge, $actor, isset($data['before_id']) ? (int) $data['before_id'] : null);
        $first = $page->first();
        $claimId = $edge->chain()->firstOrFail()->external_claim_id;
        $claim = $claimId === null ? null : app(\App\Modules\VenueBooking\Application\Services\VenueExternalRentalClaims::class)->describe(\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->findOrFail($claimId), $actor);

        return ThemeResolver::page('account.rental-conversation', [
            'edge' => $edge,
            'card' => $card,
            'externalClaim' => $claim,
            'messages' => $page->map(fn (RentalConversationMessage $message): array => $this->payload($message, $actor)),
            'hasMore' => $first !== null && RentalConversationMessage::query()->where('edge_id', $edge->id)
                ->where('id', '<', $first->id)->exists(),
            'conversationCards' => $rail->items($actor->user, $request),
            'activeConversationId' => $card['id'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, RentalConversationEdge $edge, CurrentActorResolver $actors,
        RentalConversationMessages $messages, RentalConversationReads $reads, RentalConversationAccess $access): JsonResponse
    {
        $actor = $this->actor($request, $actors);
        return $this->respond(function () use ($request, $edge, $actor, $messages, $reads, $access): array {
            $side = $access->assertCanRead($edge, $actor->user);
            $data = $request->validate(['before_id' => ['nullable', 'integer', 'min:1']]);
            $page = $messages->recent($edge, $actor, isset($data['before_id']) ? (int) $data['before_id'] : null);
            $first = $page->first();
            return [
                'conversation_id' => $edge->public_id,
                'direction' => $side === 'from' ? 'outgoing' : 'incoming',
                'other_role' => $side === 'from' ? $edge->to_role : $edge->from_role,
                'messages' => $page->map(fn (RentalConversationMessage $message): array => $this->payload($message, $actor))->all(),
                'has_more' => $first !== null && RentalConversationMessage::query()->where('edge_id', $edge->id)
                    ->where('id', '<', $first->id)->exists(),
                ...$reads->summary($edge, $actor),
            ];
        });
    }

    public function store(Request $request, RentalConversationEdge $edge, CurrentActorResolver $actors,
        RentalConversationMessages $messages, RentalConversationAccess $access): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request, $actors);
        $response = $this->respond(function () use ($request, $edge, $actor, $messages, $access): array {
            $access->assertCanRead($edge, $actor->user);
            $data = $request->validate(['client_id' => ['required', 'uuid'], 'body' => ['required', 'string', 'max:4000']]);
            return $this->payload($messages->send($edge, $actor, $data['client_id'], $data['body']), $actor);
        }, 201);

        return $this->formResponse($request, $edge, $response);
    }

    public function read(Request $request, RentalConversationEdge $edge, CurrentActorResolver $actors,
        RentalConversationReads $reads, RentalConversationAccess $access): JsonResponse|RedirectResponse
    {
        $actor = $this->actor($request, $actors);
        $response = $this->respond(function () use ($request, $edge, $actor, $reads, $access): array {
            $access->assertCanRead($edge, $actor->user);
            $data = $request->validate(['message_id' => ['required', 'uuid']]);
            return $reads->mark($edge, $actor, $data['message_id']);
        });

        return $this->formResponse($request, $edge, $response);
    }

    private function formResponse(Request $request, RentalConversationEdge $edge, JsonResponse $response): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return $response;
        }
        abort_if($response->getStatusCode() === 403, 403);
        $redirect = redirect()->route('account.rental-conversations.show', $edge);
        if ($response->getStatusCode() >= 400) {
            return $redirect->withInput()->with('rental_error', $response->getData()->message);
        }

        return $redirect;
    }

    private function actor(Request $request, CurrentActorResolver $actors): Actor
    {
        // Keep the staging API disabled until all legacy delivery paths are migrated.
        abort_unless(config('features.venue_rental.private_conversations'), 404);
        $actor = $actors->resolveForRequest($request);
        abort_if($actor === null || $actor->user === null, 403);
        return $actor;
    }

    private function payload(RentalConversationMessage $message, Actor $actor): array
    {
        $author = Actor::query()->with('user')->find($message->author_actor_id)?->user;
        $own = $author !== null && $actor->user->isSameIdentity($author);
        $document = \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaimFile::query()->where('message_id', $message->id)->first();
        return [
            'attachment' => $document === null ? null : ['name' => $document->name, 'url' => route('account.external-rental-claims.files', [\App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->findOrFail($document->claim_id), $document->public_id])],
            'id' => $message->id,
            'message_id' => $message->public_id,
            'client_id' => $own ? $message->client_id : null,
            'body' => $message->body,
            'is_own' => $own,
            'created_at' => $message->created_at->utc()->toIso8601String(),
        ];
    }

    private function respond(callable $action, int $status = 200): JsonResponse
    {
        try {
            return response()->json($action(), $status)->header('Cache-Control', 'private, no-store');
        } catch (VenueBookingTransitionException $exception) {
            return response()->json([
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'RENTAL_CONVERSATION_FORBIDDEN' ? 403 : 409)
                ->header('Cache-Control', 'private, no-store');
        }
    }
}
