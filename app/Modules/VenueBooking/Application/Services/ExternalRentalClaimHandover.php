<?php

namespace App\Modules\VenueBooking\Application\Services;

use App\Modules\Audit\Domain\Models\AuditLog;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Venue\Domain\Models\Venue;
use App\Modules\VenueBooking\Domain\Enums\ExternalRentalClaimStatus as Status;
use App\Modules\VenueBooking\Domain\Models\RentalConversationChain;
use App\Modules\VenueBooking\Domain\Models\VenueExternalRentalClaim as Claim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Recovery of private review access, never a global permission over claim content. */
final class ExternalRentalClaimHandover
{
    public function __construct(private VenueExternalRentalClaims $claims, private RentalConversationRouting $routing) {}

    public function allowed(?User $reference): bool
    {
        $user = $reference?->canonical()->fresh();
        return $this->claims->available() && $user !== null && $user->isConfirmed()
            && ! $user->isBlocked() && ! $user->trashed() && ! $user->isAnonymized()
            && $user->system_role === UserSystemRoleEnum::SUPERADMIN;
    }

    private function candidates(User $customer): array
    {
        return $this->routing->planExternalClaim($customer)['nodes'][1]['user_ids'];
    }

    public function listing(Actor $actor): array
    {
        abort_unless($this->allowed($actor->user), 403);
        $claims = Claim::query()->where('status', Status::PENDING->value)
            ->where('ends_at', '>', now())->with(['venue', 'court', 'chain'])
            ->orderBy('id')->paginate(15);
        $rows = [];
        foreach ($claims as $claim) {
            $customer = User::query()->find($claim->requester_user_id);
            if (! $customer || $customer->canonical_user_id !== null || ! $customer->isConfirmed() || $customer->isBlocked() || $customer->isAnonymized() || ! $claim->chain) continue;
            $eligible = $this->candidates($customer);
            $previous = array_column($claim->chain->nodes, 'user_ids', 'role')['portal'] ?? [];
            $staff = User::query()->whereIn('id', $eligible)->orderBy('id')->get()->map(fn ($user) => [
                'id' => $user->id, 'label' => $user->username ?: $user->nickname ?: 'ID '.$user->id,
                'current' => in_array((int) $user->id, $previous, true),
            ])->all();
            $rows[] = [
                'id' => $claim->public_id, 'version' => $claim->version, 'venue' => $claim->venue?->name,
                'court' => $claim->court?->publicName(), 'starts_at' => $claim->starts_at->toIso8601String(),
                'staff' => $staff, 'active_count' => count(array_intersect($eligible, $previous)),
                'assigned_count' => count($previous),
            ];
        }
        // Never project claimant identity, comments, documents or message links.
        return ['rows' => $rows, 'pagination' => $claims];
    }

    public function transfer(Claim $reference, Actor $actor, array $input): void
    {
        abort_unless($this->allowed($actor->user), 403);
        $data = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'],
            'moderator_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($reference, $actor, $data): void {
            $customer = User::query()->lockForUpdate()->findOrFail($reference->requester_user_id);
            abort_unless($customer->isConfirmed() && ! $customer->isBlocked() && ! $customer->isAnonymized() && $customer->canonical_user_id === null, 409);
            Venue::query()->lockForUpdate()->findOrFail($reference->venue_id);
            $claim = Claim::query()->lockForUpdate()->findOrFail($reference->id);
            abort_unless($this->allowed($actor->user) && $claim->status === Status::PENDING
                && $claim->ends_at->isFuture() && $claim->version === (int) $data['version'], 409, 'Заявка изменилась.');
            // Check live authority and disallow self-review by the claimant.
            $next = (int) $data['moderator_id'];
            abort_unless(in_array($next, $this->candidates($customer), true), 422, 'Сотрудник не имеет действующих полномочий.');
            $chain = RentalConversationChain::query()->where('external_claim_id', $claim->id)->lockForUpdate()->firstOrFail();
            $chain->edges()->lockForUpdate()->firstOrFail();
            $nodes = $chain->nodes;
            $old = array_column($nodes, 'user_ids', 'role')['portal'] ?? [];
            if ($old === [$next]) return;
            foreach ($nodes as &$node) {
                if ($node['role'] === 'portal') $node['user_ids'] = [$next];
            }
            unset($node);
            $chain->update(['nodes' => $nodes, 'ready' => true]);
            $claim->version++;
            $claim->save();
            AuditLog::query()->create([
                'actor_id' => $actor->id, 'auditable_type' => Claim::class, 'auditable_id' => $claim->id,
                'event' => 'external_claim_moderator_transferred', 'old_values' => ['moderator_ids' => $old],
                'new_values' => ['moderator_ids' => [$next], 'version' => $claim->version],
                'metadata' => ['reason' => trim($data['reason']), 'venue_id' => $claim->venue_id],
            ]);
            $this->claims->recordModeratorChange($claim, $actor);
        }, 3);
    }
}
