<?php

namespace App\Modules\Notification\Application\UseCases;

use App\Modules\Identity\Domain\Models\User;
use App\Modules\Notification\Application\Services\UserNotificationCounterStore;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Models\UserNotification;
use App\Modules\Notification\Infrastructure\Broadcasting\UserNotificationCountUpdatedBroadcast;

final class MarkConversationNotificationsReadHandler
{
    public function __construct(private readonly UserNotificationCounterStore $counts) {}

    public function handle(User $user, ?int $joinRequestId = null, ?int $directConversationId = null,
        ?int $profileChangeRequestId = null, ?int $supportTicketId = null,
        ?int $operatorConversationId = null, ?string $bookingPublicId = null, ?int $preRequestId = null, ?int $gameInvitationThreadId = null, ?int $userInvitationId = null, ?int $duplicateVerificationThreadId = null): int
    {
        $canonical = $user->canonical();
        $query = UserNotification::query()
            ->whereIn('user_id', $canonical->identityIds())
            ->where('status', UserNotificationStatusEnum::NEW);

        if ($duplicateVerificationThreadId !== null) {
            $query->where('user_id', $user->id)->where('payload->duplicate_verification_thread_id', $duplicateVerificationThreadId);
        } elseif ($joinRequestId !== null) {
            $query->where('payload->join_request_id', $joinRequestId);
        } elseif ($directConversationId !== null) {
            $query->where('payload->direct_conversation_id', $directConversationId);
        } elseif ($profileChangeRequestId !== null) {
            $query->where('payload->profile_change_request_id', $profileChangeRequestId);
        } elseif ($supportTicketId !== null) {
            $query->where('payload->support_ticket_id', $supportTicketId);
        } elseif ($operatorConversationId !== null) {
            $query->where('payload->operator_conversation_id', $operatorConversationId);
        } elseif ($bookingPublicId !== null) {
            $query->where('payload->booking_id', $bookingPublicId);
        } elseif ($preRequestId !== null) {
            $query->where('payload->pre_request_id', $preRequestId);
        } elseif ($gameInvitationThreadId !== null) {
            $query->where('payload->game_invitation_thread_id', $gameInvitationThreadId);
        } elseif ($userInvitationId !== null) {
            $query->where('payload->source', 'user.invitation.message')
                ->where('payload->invitation_id', $userInvitationId);
        } else {
            $query->where(fn ($q) => $q->whereNull('payload->source')
                ->orWhere('payload->source', '!=', 'user.invitation.message'));
            $query->whereNull('payload->duplicate_verification_thread_id')->whereNull('payload->game_invitation_thread_id')->whereNull('payload->join_request_id')->whereNull('payload->direct_conversation_id')
                ->whereNull('payload->profile_change_request_id')->whereNull('payload->support_ticket_id')
                ->whereNull('payload->operator_conversation_id');
            if (config('features.venue_rental.rental_flow') && config('features.venue_rental.conversations')) {
                $query->whereNull('payload->booking_id')->whereNull('payload->pre_request_id');
            }
        }

        $updated = $query->update([
            'status' => UserNotificationStatusEnum::READ,
            'read_at' => now(),
        ]);

        if ($updated > 0) {
            $this->counts->forget((int) $canonical->id);
            try {
                UserNotificationCountUpdatedBroadcast::dispatch(
                    (int) $canonical->id,
                    $this->counts->get((int) $canonical->id),
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->counts->get((int) $canonical->id);
    }
}
