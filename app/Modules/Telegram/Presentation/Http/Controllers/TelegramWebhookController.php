<?php

namespace App\Modules\Telegram\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Telegram\Application\UseCases\RecordTelegramPollAnswer;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramCallbackJob;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramMessageJob;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramReactionCountJob;
use App\Modules\Telegram\Infrastructure\Jobs\ProcessTelegramReactionJob;
use App\Modules\Telegram\Infrastructure\Services\TelegramStagingGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_if(config('telegram.updates_transport') === 'disabled', 403);

        $expectedSecret = (string) config('telegram.webhook_secret');
        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');

        abort_if($expectedSecret === '' || ! hash_equals($expectedSecret, $providedSecret), 403);

        // Acknowledge unrelated staging updates without processing or retrying them.
        if (! TelegramStagingGuard::allowsUpdate($request->all())) {
            return response()->json(['ok' => true]);
        }

        if ($request->has('poll_answer')) {
            $answer = $request->input('poll_answer');
            $updateId = $request->input('update_id');
            if (is_array($answer) && is_int($updateId)) {
                // Commit the compact receipt before acknowledging Telegram.
                // No Bot API call or participant mutation occurs on this path; the background job handles it.
                app(RecordTelegramPollAnswer::class)->handle($answer, $updateId);
            }

            return response()->json(['ok' => true]);
        }

        $callback = $request->input('callback_query');

        if (is_array($callback)) {
            $updateId = $request->input('update_id');
            ProcessTelegramCallbackJob::dispatch($callback, is_numeric($updateId) ? (int) $updateId : null);
        }

        $message = $request->input('message');

        if (is_array($message)) {
            ProcessTelegramMessageJob::dispatch($message);
        }

        $reaction = $request->input('message_reaction');
        if (is_array($reaction)) {
            $updateId = $request->input('update_id');
            ProcessTelegramReactionJob::dispatch(
                $reaction,
                is_numeric($updateId) ? (int) $updateId : null,
            );
        }

        $reactionCount = $request->input('message_reaction_count');
        if (is_array($reactionCount)) {
            $updateId = $request->input('update_id');
            ProcessTelegramReactionCountJob::dispatch(
                $reactionCount,
                is_numeric($updateId) ? (int) $updateId : null,
            );
        }

        return response()->json(['ok' => true]);
    }
}
