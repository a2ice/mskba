<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Domain\Models\RentalConversationMessage;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use App\Modules\VenueBooking\Infrastructure\Jobs\PublishRentalConversationChange;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Private text exchange; never dispatch legacy conversation events. */
final readonly class RentalConversationMessages
{
    public function __construct(private RentalConversationAccess $access) {}

    public function recent(RentalConversationEdge $edge, Actor $actor, ?int $before = null): Collection
    {
        $user = $actor->user;
        if ($user === null) {
            throw new VenueBookingTransitionException('Нет доступа к этому диалогу аренды.', 'RENTAL_CONVERSATION_FORBIDDEN');
        }
        $this->access->assertCanRead($edge, $user);

        return RentalConversationMessage::query()->where('edge_id', $edge->id)
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->latest('id')->limit(50)->get()->reverse()->values();
    }

    public function send(RentalConversationEdge $reference, Actor $actor, string $clientId, string $body): RentalConversationMessage
    {
        $body = trim($body);
        if (! Str::isUuid($clientId) || mb_strlen($body) < 1 || mb_strlen($body) > 4000) {
            throw new VenueBookingTransitionException('Некорректное сообщение.', 'RENTAL_MESSAGE_INVALID');
        }

        return DB::transaction(function () use ($reference, $actor, $clientId, $body): RentalConversationMessage {
            $chain = $reference->chain()->firstOrFail();
            $root = $chain->external_claim_id !== null
                ? \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->findOrFail($chain->external_claim_id)
                : ($chain->pre_request_id !== null
                ? VenueRentalPreRequest::query()->findOrFail($chain->pre_request_id)
                : VenueBooking::query()->findOrFail($chain->venue_booking_id));
            Venue::query()->whereKey($root->venue_id)->lockForUpdate()->firstOrFail();
            $edge = RentalConversationEdge::query()->lockForUpdate()->findOrFail($reference->id);
            $user = $actor->user;
            if ($user === null) {
                throw new VenueBookingTransitionException('Нет доступа к этому диалогу аренды.', 'RENTAL_CONVERSATION_FORBIDDEN');
            }
            $side = $this->access->assertCanRead($edge, $user);
            $existing = RentalConversationMessage::query()->where([
                'edge_id' => $edge->id, 'author_actor_id' => $actor->id, 'client_id' => $clientId,
            ])->first();
            if ($existing !== null) {
                if ($existing->body !== $body) {
                    throw new VenueBookingTransitionException('Ключ сообщения уже использован.', 'RENTAL_MESSAGE_CONFLICT');
                }

                return $existing;
            }

            if ($chain->external_claim_id !== null && $root->fresh()->status === \App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus::BLOCKED) {
                throw new VenueBookingTransitionException('Переписка по заявке заблокирована.', 'RENTAL_CONVERSATION_BLOCKED');
            }

            $participants = $this->access->currentParticipants($edge);
            if ($participants[$side === 'from' ? 'to' : 'from'] === []) {
                throw new VenueBookingTransitionException('Нет доступного получателя. Обратитесь в поддержку.', 'RENTAL_CONVERSATION_UNAVAILABLE');
            }

            $message = RentalConversationMessage::query()->create([
                'public_id' => (string) Str::uuid(),
                'edge_id' => $edge->id,
                'author_actor_id' => $actor->id,
                'client_id' => $clientId,
                'body' => $body,
            ]);
            if (config('features.venue_rental.private_conversations')) {
                PublishRentalConversationChange::dispatch($edge->id)->afterCommit();
            }

            return $message;
        }, 3);
    }
}
