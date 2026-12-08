<?php

namespace App\Modules\Telegram\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Location\Application\UseCases\ListMetrostationsHandler;
use App\Modules\Telegram\Application\Services\TelegramMiniAppStartDestinationResolver;
use App\Modules\Telegram\Application\Services\TelegramMiniAppInitDataValidator;
use App\Modules\Telegram\Domain\Models\TelegramAccount;
use App\Modules\Invitation\Domain\Models\AccountInvitation;
use App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController;
use App\Modules\Invitation\Presentation\Http\Support\InvitationIntentSession;
use App\Modules\Telegram\Application\UseCases\AuthenticateTelegramMiniAppUserHandler;
use App\Modules\Venue\Domain\Enums\VenueStatusEnum;
use App\Modules\Venue\Domain\Enums\VenueTypeEnum;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class TelegramMiniAppController extends Controller
{
    public function main(ListMetrostationsHandler $listMetrostations): Response
    {
        return ThemeResolver::page('integrations.main', [
            'telegramBotUsername' => config('telegram.bot_username'),
            'venueTypes' => VenueTypeEnum::cases(),
            'venueStatuses' => VenueStatusEnum::cases(),
            'metros' => Schema::hasTable('metro_stations') ? $listMetrostations->handle() : [],
        ]);
    }

    public function home(Request $request): Response
    {
        // Presentation context only: authorization still relies exclusively on
        // validated Telegram init data in authenticate().
        $request->session()->put('telegram_mini_app_context', true);

        return ThemeResolver::page('welcome', [
            'telegramAuthBootstrap' => true,
        ]);
    }

    public function authenticate(
        Request $request,
        AuthenticateTelegramMiniAppUserHandler $authenticate,
        TelegramMiniAppStartDestinationResolver $destinations,
        TelegramMiniAppInitDataValidator $validator,
    ): JsonResponse {
        $validated = $request->validate([
            'init_data' => ['required', 'string'],
        ]);

        try {
            $identity = $validator->validate($validated['init_data']);
            if (config('features.invitations.mini_app') && config('features.invitations.event_participation')
                && preg_match('/\Aevent_invite_([a-f0-9]{64})\z/D', (string) $identity->startParam, $matches) === 1
                && ! TelegramAccount::query()->where('telegram_user_id', $identity->id)->exists()) {
                $record = AccountInvitation::query()->eventParticipation()
                    ->where('token_hash', hash('sha256', $matches[1]))->first();
                if ($record === null) {
                    return response()->json(['status' => 'success', 'created' => false, 'start_destination' => null])
                        ->header('Cache-Control', 'private, no-store');
                }
                // A new Telegram identity is not a request to create a portal
                // account. Keep the signed evidence in this session until a
                // deliberate choice. Existing portal sessions are not replaced.
                $request->session()->put('telegram_mini_app_context', true);
                app(EventParticipationLinkController::class)->installToken($request, $matches[1]);
                if ($request->user() === null && $record->recipient_user_id === null
                    && $record->canManageLink() && ! $record->isExpired()) {
                    $request->session()->put('telegram_participation_identity', [
                        'init_data' => $validated['init_data'],
                        'revision' => app(InvitationIntentSession::class)->formKey($record),
                        'expires' => now()->addMinutes(30)->timestamp,
                    ]);
                }

                return response()->json(['status' => 'success', 'created' => false,
                    'start_destination' => route('event-invitations.continue', [], false)])
                    ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
            }
            // UUID-based links refer to existing accounts. An unlinked
            // Telegram user must sign into the intended portal account rather
            // than receive a newly created account that cannot own the invite.
            if (config('features.invitations.mini_app')
                && preg_match('/\Ainvitation_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/D', (string) $identity->startParam, $addressed) === 1
                && ! TelegramAccount::query()->where('telegram_user_id', $identity->id)->exists()) {
                $request->session()->put('telegram_mini_app_context', true);
                $destination = $request->user() !== null
                    ? $destinations->resolve($identity->startParam, $request->user()->canonical()->id)
                    : route('login', ['redirect_to' => route('account.invitations.show', $addressed[1])], false);

                return response()->json(['status' => 'success', 'created' => false, 'start_destination' => $destination])
                    ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
            }
            $result = $authenticate->handle($validated['init_data']);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 422);
        }

        $user = $result['user'];
        $telegramAccount = $result['telegram_account'];
        $startParam = $result['start_param'];
        $request->session()->put('telegram_mini_app_context', true);

        return response()->json([
            'status' => 'success',
            'created' => $result['created'],
            'start_destination' => $destinations->resolve(
                is_string($startParam) ? $startParam : null,
                $user->id,
            ),
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'registration_channel' => $user->registration_channel?->value,
                'status' => $user->status?->value,
            ],
            'telegram_user' => [
                'id' => $telegramAccount->telegram_user_id,
                'username' => $telegramAccount->username,
                'first_name' => $telegramAccount->first_name,
                'last_name' => $telegramAccount->last_name,
                'photo_url' => $telegramAccount->photo_url,
                'start_param' => str_starts_with((string) $startParam, 'event_invite_') ? null : $startParam,
                'chat_type' => $telegramAccount->raw_data['chat_type'] ?? null,
                'chat_instance' => $telegramAccount->raw_data['chat_instance'] ?? null,
            ],
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
