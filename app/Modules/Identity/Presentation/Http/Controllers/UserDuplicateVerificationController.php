<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Services\UserDuplicateVerificationConversation as Conversation;
use App\Modules\Notification\Application\Services\AccountConversationRail;
use App\Modules\Notification\Application\UseCases\MarkConversationNotificationsReadHandler;
use App\Modules\Notification\Domain\Models\RequestThread;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class UserDuplicateVerificationController
{
    public function show(Request $request, RequestThread $thread, Conversation $chat): Response
    {
        abort_unless($chat->canRead($request->user(), $thread), 403);

        return ThemeResolver::page('account.duplicate-verification-conversation', [
            'thread' => $thread,
            'conversationCards' => app(AccountConversationRail::class)->items($request->user(), $request),
            'activeConversationId' => 'duplicate-verification-'.$thread->id,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function state(Request $request, RequestThread $thread, Conversation $chat): JsonResponse
    {
        $viewer = $request->user();
        abort_unless($chat->canRead($viewer, $thread), 403);
        $check = $chat->verification($thread);
        $messages = $thread->messages()->with('sender')->latest('id')->limit(100)->get()
            ->map(fn ($message): array => [
                'id' => 'message-'.$message->id,
                'sender' => $message->sender_user_id === $viewer->id ? 'Вы' : ($message->sender?->username ?? 'Участник'),
                'own' => $message->sender_user_id === $viewer->id,
                'text' => $message->body, 'system' => false, 'at' => $message->created_at->toIso8601String(),
            ]);
        $events = $thread->events()->latest('id')->limit(100)->get()
            ->map(fn ($event): array => [
                'id' => 'event-'.$event->id, 'sender' => 'Система MSKBA', 'own' => false,
                'text' => $event->metadata['text'] ?? '', 'system' => true, 'at' => $event->created_at->toIso8601String(),
            ]);
        $status = $chat->status($check);

        return response()->json([
            'entries' => $messages->concat($events)->sortBy(fn (array $entry) => [$entry['at'], $entry['system'] ? 0 : 1, (int) substr($entry['id'], strpos($entry['id'], '-') + 1)])->values(),
            'status' => $status,
            'can_send' => $chat->canWrite($viewer, $thread),
            'can_confirm' => $thread->type === Conversation::PRIMARY && $viewer->id === $check->primary_user_id && $status === 'pending',
            'code' => $chat->codeFor($viewer, $thread),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function message(Request $request, RequestThread $thread, Conversation $chat): JsonResponse
    {
        abort_unless(is_string($request->input('body')), 422);
        $chat->send($request->user(), $thread, $request->input('body'));

        return response()->json(['sent' => true], 201);
    }

    public function confirm(Request $request, RequestThread $thread, Conversation $chat): JsonResponse
    {
        $code = $request->input('code');
        abort_unless(is_string($code) && preg_match('/^[0-9]{6}$/D', $code), 422);

        return response()->json(['confirmed' => $chat->confirm($request->user(), $thread, $code)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request, RequestThread $thread, Conversation $chat, MarkConversationNotificationsReadHandler $read): JsonResponse
    {
        abort_unless($chat->canRead($request->user(), $thread), 403);

        return response()->json(['unread_count' => $read->handle($request->user(), duplicateVerificationThreadId: $thread->id)]);
    }
}
