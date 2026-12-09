<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\VenueBooking\Domain\Models\RentalConversationChain;
use App\Modules\VenueBooking\Domain\Models\RentalConversationEdge;
use App\Modules\VenueBooking\Domain\Models\RentalConversationMessage;
use App\Modules\VenueBooking\Domain\Models\VenueBooking;
use App\Modules\VenueBooking\Domain\Models\VenueRentalPreRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class RentalConversationCards
{
    private const ROLES = ['customer' => 'Заказчик', 'agent' => 'Агент', 'portal' => 'MSKBA', 'venue' => 'Площадка'];

    public function __construct(private RentalConversationAccess $access, private RentalConversationReads $reads) {}

    public function handle(User $viewer, ?Actor $actor): Collection
    {
        if ($actor === null || $actor->user === null || ! $viewer->isSameIdentity($actor->user)
            || ! config('features.venue_rental.private_conversations')
            || ! config('features.venue_rental.rental_flow') || ! config('features.venue_rental.conversations')) {
            return collect();
        }
        $id = (int) $viewer->canonical()->id;
        $query = RentalConversationChain::query();
        if (DB::getDriverName() === 'sqlite') {
            $query->whereRaw("exists (select 1 from json_each(nodes) as n, json_each(json_extract(n.value, '$.user_ids')) as u where u.value = ?)", [$id]);
        } else {
            $query->whereJsonContains('nodes', [['user_ids' => [$id]]]);
        }

        $cards = collect();
        foreach ($query->with('edges')->latest('updated_at')->limit(100)->get() as $chain) {
            foreach ($chain->edges as $edge) {
                $card = $this->card($edge, $actor);
                if ($card !== null) {
                    $cards->push($card);
                }
            }
        }

        return $cards;
    }

    public function card(RentalConversationEdge $edge, Actor $actor): ?array
    {
        $side = $actor->user === null ? null : $this->access->side($edge, $actor->user);
        if ($side === null) {
            return null;
        }
        $chain = $edge->chain()->firstOrFail();
        $root = $chain->external_claim_id !== null
            ? \App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim::query()->with(['venue', 'court'])->find($chain->external_claim_id)
            : ($chain->pre_request_id !== null
            ? VenueRentalPreRequest::query()->with(['venue', 'court'])->find($chain->pre_request_id)
            : VenueBooking::query()->with(['venue', 'court'])->find($chain->venue_booking_id));
        if ($root === null) {
            return null;
        }
        $role = $side === 'from' ? $edge->to_role : $edge->from_role;
        $name = self::ROLES[$role] ?? 'Участник';
        $title = ($chain->external_claim_id !== null ? 'Подтверждение внешней аренды' : ($chain->pre_request_id !== null ? 'Уточнение аренды' : 'Заявка на аренду'))
            .' №'.$root->id.' · '.$root->starts_at->setTimezone(config('app.timezone'))->format('d.m.Y H:i')
            .' · '.($root->venue?->name ?? 'Площадка').' · '.($root->court?->name ?? 'Зал');
        $latest = RentalConversationMessage::query()->where('edge_id', $edge->id)->latest('id')->first();

        return [
            'id' => 'rental-edge-'.$edge->public_id,
            'name' => $name.' · '.($side === 'from' ? 'Исходящий' : 'Входящий'),
            'preview' => $latest?->body ?? $root->status->label(),
            'date' => $latest?->created_at ?? $root->updated_at,
            'status' => $title,
            'unread_count' => $this->reads->summary($edge, $actor)['unread_count'],
            'url' => route('account.rental-conversations.show', $edge),
            'rental_group' => $chain->public_id,
            'rental_title' => $title,
            'other_role_label' => $name,
            'external_claim_url' => $chain->external_claim_id !== null ? route('account.external-rental-claims.show', $root) : null,
        ];
    }
}
