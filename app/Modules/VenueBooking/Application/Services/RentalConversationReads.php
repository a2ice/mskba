<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\VenueBooking\Domain\Exceptions\VenueBookingTransitionException;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Domain\Models\RentalConversationMessage;
use App\Modules\VenueBooking\Infrastructure\Jobs\PublishRentalConversationChange;
use Illuminate\Support\Facades\DB;

final readonly class RentalConversationReads
{
    public function __construct(private RentalConversationAccess $access) {}

    /** @return array{unread_count:int,last_read_message_id:?string} */
    public function summary(RentalConversationEdge $edge, Actor $actor): array
    {
        $user = $this->viewer($edge, $actor);
        $marker = DB::table('rental_conversation_reads')
            ->where('edge_id', $edge->id)->where('user_id', $user->id)->value('last_read_message_id');
        $ownActors = Actor::query()->whereIn('user_id', $user->identityIds())->select('id');

        return [
            'unread_count' => RentalConversationMessage::query()->where('edge_id', $edge->id)
                ->where('id', '>', $marker ?? 0)->whereNotIn('author_actor_id', $ownActors)->count(),
            'last_read_message_id' => $marker === null ? null : RentalConversationMessage::query()
                ->where('edge_id', $edge->id)->whereKey($marker)->value('public_id'),
        ];
    }

    public function mark(RentalConversationEdge $reference, Actor $actor, string $messageId): array
    {
        return DB::transaction(function () use ($reference, $actor, $messageId): array {
            $edge = RentalConversationEdge::query()->lockForUpdate()->findOrFail($reference->id);
            $user = $this->viewer($edge, $actor);
            // Never resolve a message by UUID outside the authorized edge.
            $message = RentalConversationMessage::query()->where('edge_id', $edge->id)
                ->where('public_id', $messageId)->firstOrFail();
            $key = ['edge_id' => $edge->id, 'user_id' => $user->id];
            $row = DB::table('rental_conversation_reads')->where($key)->first();
            $advanced = $row === null || (int) $row->last_read_message_id < (int) $message->id;
            if ($row === null) {
                DB::table('rental_conversation_reads')->insert([
                    ...$key, 'last_read_message_id' => $message->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ((int) $row->last_read_message_id < (int) $message->id) {
                DB::table('rental_conversation_reads')->where($key)->update([
                    'last_read_message_id' => $message->id, 'updated_at' => now(),
                ]);
            }

            if ($advanced && config('features.venue_rental.private_conversations')) {
                PublishRentalConversationChange::dispatch($edge->id, (int) $user->id)->afterCommit();
            }

            return $this->summary($edge, $actor);
        });
    }

    private function viewer(RentalConversationEdge $edge, Actor $actor): User
    {
        $user = $actor->user;
        if ($user === null) {
            throw new VenueBookingTransitionException('Нет доступа к этому диалогу аренды.', 'RENTAL_CONVERSATION_FORBIDDEN');
        }
        $this->access->assertCanRead($edge, $user);

        return $user->canonical();
    }
}
