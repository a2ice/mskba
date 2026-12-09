<?php

namespace App\Modules\Invitation\Application\Services;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Domain\Models\EventInvitationLink;
use App\Modules\Invitation\Infrastructure\Broadcasting\EventInvitationHistoryChanged;
use Illuminate\Support\Facades\DB;

final class EventInvitationHistoryInvalidator
{
    public function changed(int $eventId, ?int $issuerId = null): void
    {
        DB::afterCommit(static function () use ($eventId, $issuerId): void {
            try {
                $canonical = $issuerId === null ? null : User::query()->find($issuerId)?->canonical()->id;
                EventInvitationHistoryChanged::dispatch($eventId, $canonical);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    public function invitation(AccountInvitation $record): void
    {
        if ($record->isEventParticipation()) {
            $this->changed((int) $record->scope_id, (int) $record->created_by_user_id);
        }
    }

    public function event(int $eventId): void
    {
        try {
            $issuers = EventInvitationLink::query()->where('event_id', $eventId)->distinct()->pluck('created_by_user_id')
                ->merge(AccountInvitation::query()->eventParticipation()->where('scope_id', $eventId)->distinct()->pluck('created_by_user_id'))
                ->unique();
            foreach ($issuers as $issuer) {
                $this->changed($eventId, (int) $issuer);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
