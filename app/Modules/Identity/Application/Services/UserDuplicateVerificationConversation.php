<?php

namespace App\Modules\Identity\Application\Services;

use App\Modules\Identity\Domain\Enums\UserDuplicateStatusEnum as CandidateStatus;
use App\Modules\Identity\Domain\Enums\UserSystemRoleEnum as Role;
use App\Modules\Identity\Domain\Models\User;
use App\Modules\Identity\Domain\Models\UserDuplicate;
use App\Modules\Identity\Domain\Models\UserDuplicateVerification;
use App\Modules\Notification\Application\DTO\CreateUserNotificationDTO;
use App\Modules\Notification\Application\UseCases\CreateUserNotificationHandler;
use App\Modules\Notification\Domain\Enums\UserNotificationStatusEnum;
use App\Modules\Notification\Domain\Enums\UserNotificationTypeEnum;
use App\Modules\Notification\Domain\Models\RequestThread;
use App\Modules\Notification\Domain\Models\UserNotification;
use App\Modules\Notification\Infrastructure\Broadcasting\ConversationChangedBroadcast;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Independent optional administrative verification. Proof is informational:
 * it never links identities or grants authentication/authorization.
 */
final class UserDuplicateVerificationConversation
{
    public const PRIMARY = 'duplicate_primary';

    public const SOURCE = 'duplicate_source';

    private const MAX_ATTEMPTS = 5;

    private function active(User $user): bool
    {
        return ! $user->trashed() && ! $user->isBlocked() && ! $user->isAnonymized()
            && $user->canonical_user_id === null;
    }

    private function staff(User $user): bool
    {
        return $this->active($user) && $user->isConfirmed() && $user->system_role === Role::SUPERADMIN;
    }

    private function actor(User $user): ?User
    {
        return User::query()->find($user->id);
    }

    private function threads(int $candidateId): array
    {
        return [
            self::PRIMARY => RequestThread::query()->where('type', self::PRIMARY)->where('subject_id', $candidateId)->firstOrFail(),
            self::SOURCE => RequestThread::query()->where('type', self::SOURCE)->where('subject_id', $candidateId)->firstOrFail(),
        ];
    }

    public function verification(RequestThread $thread): ?UserDuplicateVerification
    {
        if (! in_array($thread->type, [self::PRIMARY, self::SOURCE], true)) {
            return null;
        }

        return UserDuplicateVerification::query()->where('user_duplicate_id', $thread->subject_id)->first();
    }

    public function canRead(User $viewer, RequestThread $thread): bool
    {
        $actor = $this->actor($viewer);
        $check = $this->verification($thread);
        if (! $actor || ! $check || ! $this->active($actor)) {
            return false;
        }
        if ($this->staff($actor)) {
            return true;
        }

        return $actor->id === ($thread->type === self::PRIMARY ? $check->primary_user_id : $check->source_user_id);
    }

    public function canWrite(User $viewer, RequestThread $thread): bool
    {
        return $this->canRead($viewer, $thread)
            && UserDuplicate::query()->whereKey($thread->subject_id)->where('status', CandidateStatus::PENDING)->exists();
    }

    public function start(User $reviewer, UserDuplicate $candidate, int $primaryId): UserDuplicateVerification
    {
        return DB::transaction(function () use ($reviewer, $candidate, $primaryId): UserDuplicateVerification {
            $fresh = UserDuplicate::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $pairIds = [(int) $fresh->user_id, (int) $fresh->duplicate_user_id];
            $users = User::query()->whereIn('id', array_unique([...$pairIds, $reviewer->id]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($reviewer->id);
            abort_unless($actor && $this->staff($actor), 403);
            abort_unless($fresh->status === CandidateStatus::PENDING && $fresh->evidence()->where('is_active', true)->exists()
                && in_array($primaryId, $pairIds, true), 422);
            $sourceId = $pairIds[0] === $primaryId ? $pairIds[1] : $pairIds[0];
            $primary = $users->get($primaryId);
            $source = $users->get($sourceId);
            abort_unless($primary && $source && $primary->id !== $source->id
                && $this->active($primary) && $this->active($source)
                && ! in_array($primary->system_role, [Role::SUPERADMIN, Role::SYSTEM], true)
                && ! in_array($source->system_role, [Role::SUPERADMIN, Role::SYSTEM], true), 422);

            $previous = UserDuplicateVerification::query()->where('user_duplicate_id', $fresh->id)->lockForUpdate()->first();
            // The thread's audience is immutable. A different direction must
            // not reassign the historical conversation to another participant.
            abort_if($previous && $previous->primary_user_id !== $primaryId, 422);
            abort_if($previous && $previous->updated_at->gt(now()->subMinute()), 429);

            do {
                $code = (string) random_int(100000, 999999);
            } while ($previous?->code === $code);
            $check = UserDuplicateVerification::query()->updateOrCreate(['user_duplicate_id' => $fresh->id], [
                'primary_user_id' => $primaryId,
                'source_user_id' => $sourceId,
                'requested_by_user_id' => $actor->id,
                'code' => $code,
                'evidence_hash' => $fresh->evidence_hash,
                'status' => 'pending',
                'attempts' => 0,
                'expires_at' => now()->addDay(),
                'confirmed_at' => null,
            ]);
            $sourceName = $source->nickname ?: $source->username ?: '#'.$sourceId;
            $sourceName = str_starts_with($sourceName, '#') ? $sourceName : '@'.ltrim($sourceName, '@');
            $primaryName = $primary->nickname ?: $primary->username ?: '#'.$primaryId;
            $primaryName = str_starts_with($primaryName, '#') ? $primaryName : '@'.ltrim($primaryName, '@');
            foreach ([self::PRIMARY, self::SOURCE] as $type) {
                $thread = RequestThread::query()->firstOrCreate(['type' => $type, 'subject_id' => $fresh->id],
                    ['lead_user_id' => $actor->id]);
                $thread->events()->create([
                    'action' => 'duplicate_check_requested',
                    'actor_user_id' => $actor->id,
                    'created_at' => now(),
                    'metadata' => [
                        'text' => $type === self::PRIMARY
                            ? 'Мы отправили на твой второй аккаунт '.$sourceName.' сообщение с кодом подтверждения. Авторизуйся в этом аккаунте, найди сообщение и введи полученный код в этом чате.'
                            : 'Получен запрос на присоединение твоего аккаунта к аккаунту '.$primaryName.'. Код доступен только тебе в этом чате. Если ты не запрашивал объединение, сообщи нам об этом в этом чате.',
                    ],
                ]);
                $this->notify($type === self::PRIMARY ? $primaryId : $sourceId, $thread,
                    'Запрошено подтверждение объединения аккаунтов.');
                $this->changed($thread);
            }

            return $check;
        });
    }

    private function pairCurrent(UserDuplicateVerification $check, UserDuplicate $candidate): bool
    {
        $users = User::query()->whereIn('id', [$check->primary_user_id, $check->source_user_id])->get();

        return $users->count() === 2 && $users->every(fn (User $user): bool => $this->active($user)
                && ! in_array($user->system_role, [Role::SUPERADMIN, Role::SYSTEM], true))
            && $candidate->status === CandidateStatus::PENDING
            && $candidate->evidence_hash === $check->evidence_hash
            && $candidate->evidence()->where('is_active', true)->exists();
    }

    private function isCurrent(UserDuplicateVerification $check, UserDuplicate $candidate): bool
    {
        return $this->pairCurrent($check, $candidate)
            && $check->status === 'pending' && $check->expires_at->isFuture()
            && $check->attempts < self::MAX_ATTEMPTS && $check->code !== null;
    }

    /** Called only by a private, no-store source-side presentation. */
    public function codeFor(User $viewer, RequestThread $thread): ?string
    {
        if ($thread->type !== self::SOURCE || ! $this->canRead($viewer, $thread)) {
            return null;
        }
        $check = $this->verification($thread);
        $candidate = UserDuplicate::query()->find($thread->subject_id);
        if (! $check || ! $candidate || $viewer->id !== $check->source_user_id || ! $this->isCurrent($check, $candidate)) {
            return null;
        }

        return $check->code;
    }

    /** A separate chat input, not a regular message; never save submitted codes. */
    public function confirm(User $viewer, RequestThread $thread, string $code): bool
    {
        return DB::transaction(function () use ($viewer, $thread, $code): bool {
            $candidate = UserDuplicate::query()->whereKey($thread->subject_id)->lockForUpdate()->firstOrFail();
            $check = UserDuplicateVerification::query()->where('user_duplicate_id', $candidate->id)->lockForUpdate()->firstOrFail();
            $users = User::query()->whereIn('id', [$check->primary_user_id, $check->source_user_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($viewer->id);
            abort_unless($actor && $thread->type === self::PRIMARY && $actor->id === $check->primary_user_id && $this->active($actor), 403);
            if (! $this->isCurrent($check, $candidate)) {
                return false;
            }
            $confirmed = preg_match('/^[0-9]{6}$/D', $code) === 1 && hash_equals($check->code, $code);
            $attempts = $check->attempts + 1;
            $check->update([
                'attempts' => $attempts,
                'status' => $confirmed ? 'confirmed' : ($attempts >= self::MAX_ATTEMPTS ? 'exhausted' : 'pending'),
                'code' => $confirmed || $attempts >= self::MAX_ATTEMPTS ? null : $check->code,
                'confirmed_at' => $confirmed ? now() : null,
            ]);
            if ($confirmed) {
                foreach ($this->threads($candidate->id) as $dialog) {
                    $dialog->events()->create([
                        'action' => 'duplicate_check_confirmed', 'actor_user_id' => $actor->id,
                        'metadata' => ['text' => 'Владение вторым аккаунтом подтверждено. Решение об объединении принимает администратор.'],
                        'created_at' => now(),
                    ]);
                    $this->notify((int) $check->requested_by_user_id, $dialog, 'Владение аккаунтами подтверждено.');
                    $this->changed($dialog);
                }
            } elseif ($attempts >= self::MAX_ATTEMPTS) {
                foreach ($this->threads($candidate->id) as $dialog) {
                    $this->changed($dialog);
                }
            }

            return $confirmed;
        });
    }

    public function send(User $viewer, RequestThread $thread, string $body): void
    {
        DB::transaction(function () use ($viewer, $thread, $body): void {
            UserDuplicate::query()->whereKey($thread->subject_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canWrite($viewer, $thread), 403);
            $body = trim($body);
            abort_unless($body !== '' && mb_strlen($body) <= 2000, 422);
            $check = $this->verification($thread);
            // The dedicated code input must be used. Do not retain the current
            // secret in ordinary message text, previews, or staff history.
            abort_if($check?->code !== null && str_contains(preg_replace('/\s+/', '', $body), $check->code), 422);
            $thread->messages()->create(['sender_user_id' => $viewer->id, 'body' => $body]);
            $participant = $thread->type === self::PRIMARY ? $check->primary_user_id : $check->source_user_id;
            $recipient = $viewer->id === $participant ? (int) $thread->lead_user_id : $participant;
            if ($recipient > 0) {
                $this->notify($recipient, $thread, 'Новое сообщение в обсуждении объединения.');
            }
            $this->changed($thread);
        });
    }

    public function cancel(User $reviewer, UserDuplicate $candidate): void
    {
        DB::transaction(function () use ($reviewer, $candidate): void {
            $fresh = UserDuplicate::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $actor = User::query()->whereKey($reviewer->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->staff($actor), 403);
            $check = UserDuplicateVerification::query()->where('user_duplicate_id', $fresh->id)->lockForUpdate()->firstOrFail();
            $check->update(['status' => 'cancelled', 'code' => null, 'confirmed_at' => null]);
            foreach ($this->threads($fresh->id) as $thread) {
                $thread->events()->create([
                    'action' => 'duplicate_check_cancelled', 'actor_user_id' => $actor->id,
                    'metadata' => ['text' => 'Проверка владения отменена.'], 'created_at' => now(),
                ]);
                $this->changed($thread);
            }
        });
    }

    public function closeForDecision(UserDuplicate $candidate): void
    {
        $check = UserDuplicateVerification::query()->where('user_duplicate_id', $candidate->id)->lockForUpdate()->first();
        if (! $check) {
            return;
        }
        $check->update(['status' => 'closed', 'code' => null]);
        foreach ($this->threads($candidate->id) as $thread) {
            $thread->events()->create([
                'action' => 'duplicate_check_closed', 'actor_user_id' => $candidate->resolved_by,
                'metadata' => ['text' => 'Обсуждение завершено. Решение по кандидату сохранено.'], 'created_at' => now(),
            ]);
            $this->changed($thread);
        }
    }

    public function status(UserDuplicateVerification $check): string
    {
        $candidate = UserDuplicate::query()->find($check->user_duplicate_id);
        if (! $candidate || $candidate->status !== CandidateStatus::PENDING) {
            return 'closed';
        }
        if (($check->status === 'pending' && ! $this->isCurrent($check, $candidate))
            || ($check->status === 'confirmed' && ! $this->pairCurrent($check, $candidate))) {
            return 'expired';
        }

        return $check->status;
    }

    public function cards(User $user): Collection
    {
        $actor = $this->actor($user);
        if (! $actor || ! $this->active($actor)) {
            return collect();
        }
        $checks = UserDuplicateVerification::query()
            ->when(! $this->staff($actor), fn ($q) => $q->where(fn ($pair) => $pair
                ->where('primary_user_id', $actor->id)->orWhere('source_user_id', $actor->id)))
            ->latest('updated_at')->limit(100)->get()->keyBy('user_duplicate_id');
        $threads = RequestThread::query()->whereIn('type', [self::PRIMARY, self::SOURCE])
            ->whereIn('subject_id', $checks->keys())->with('latestMessage')->get()
            ->filter(fn (RequestThread $thread): bool => $this->canRead($actor, $thread));
        $unread = UserNotification::query()->where('user_id', $actor->id)
            ->where('status', UserNotificationStatusEnum::NEW)
            ->whereIn('payload->duplicate_verification_thread_id', $threads->pluck('id'))
            ->get(['id', 'payload'])->groupBy(fn (UserNotification $notice): int => (int) $notice->payload['duplicate_verification_thread_id']);

        return $threads->map(fn (RequestThread $thread): array => [
            'id' => 'duplicate-verification-'.$thread->id,
            'name' => 'Объединение аккаунтов №'.$thread->subject_id,
            'preview' => $thread->latestMessage ? 'Сообщение в обсуждении объединения' : 'Проверка владения аккаунтами',
            'unread_count' => $unread->get($thread->id, collect())->count(),
            'date' => $thread->latestMessage?->created_at ?? $checks[$thread->subject_id]->updated_at,
            'status' => $this->canWrite($actor, $thread) ? 'На рассмотрении' : 'Завершено',
            'url' => route('account.notifications.threads.duplicate-verification', $thread),
        ])->values();
    }

    private function notify(int $userId, RequestThread $thread, string $body): void
    {
        app(CreateUserNotificationHandler::class)->handle(new CreateUserNotificationDTO(
            userId: $userId, type: UserNotificationTypeEnum::MESSAGE,
            title: 'Объединение аккаунтов №'.$thread->subject_id, body: $body,
            actionUrl: route('account.notifications.threads.duplicate-verification', $thread),
            actionText: 'Открыть обсуждение',
            payload: ['source' => 'identity.duplicate_verification', 'duplicate_verification_thread_id' => $thread->id, 'delivery_channels' => ['in_app']],
        ), deferEventUntilCommit: true);
    }

    private function changed(RequestThread $thread): void
    {
        DB::afterCommit(function () use ($thread): void {
            try {
                ConversationChangedBroadcast::dispatch('duplicate', (int) $thread->id);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }
}
