<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Event\Domain\Models\Event;
use App\Modules\Identity\Domain\Models\Actor;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use Illuminate\Support\Facades\DB;
use LogicException;

final class EventClosureInvitationRevoker
{
    public function __construct(private readonly InvitationLifecycle $lifecycle) {}

    /** Caller holds the event lock; a later reopen must not revive distributed links. */
    public function handle(Event $event, Actor $actor): void
    {
        if (DB::transactionLevel() === 0 || ! $event->isClosed()) {
            throw new LogicException('Event closure requires a locked, closed event transaction.');
        }

        EventInvitationLink::query()->where('event_id', $event->id)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update(['revoked_at' => now()]);

        AccountInvitation::query()->where('category', 'user')
            ->where('scope_type', 'event')->where('scope_id', $event->id)
            ->whereIn('purpose', ['event_participation', 'event_attendance'])
            ->where('status', 'pending')->whereNull('accepted_user_id')
            ->unexpired()
            ->orderBy('id')->lockForUpdate()->chunkById(100, function ($records) use ($actor): void {
                foreach ($records as $record) {
                    $record->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
                    $this->lifecycle->event($record, 'revoked', [
                        'reason' => 'event_closed', 'actor_id' => $actor->id,
                    ]);
                }
            });
    }
}
