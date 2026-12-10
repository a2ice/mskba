<?php

namespace App\Modules\Vk\Presentation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Application\Services\OperationalPermissionIntentResolver;
use App\Modules\Identity\Presentation\Http\Support\SafeAuthenticationRedirectResolver;
use App\Modules\Vk\Application\Services\VkOAuthFlowStore;
use App\Modules\Vk\Application\UseCases\CompleteVkAuthenticationHandler;
use App\Modules\Vk\Application\UseCases\LinkVkIdentityHandler;
use App\Modules\Vk\Application\UseCases\ResolveVkUserHandler;
use App\Modules\Vk\Domain\Models\VkAccount;
use App\Modules\Vk\Infrastructure\Services\VkIdClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

final class VkCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        VkOAuthFlowStore $flows,
        VkIdClient $client,
        ResolveVkUserHandler $resolveUser,
        CompleteVkAuthenticationHandler $authenticate,
        LinkVkIdentityHandler $link,
        OperationalPermissionIntentResolver $creationIntent,
        SafeAuthenticationRedirectResolver $redirects,
    ): RedirectResponse {
        $failureRoute = 'login';

        try {
            if ($request->filled('error')) {
                $state = $request->validate(['state' => ['required', 'string', 'max:255']])['state'];
                $flows->consume($request, $state);
                throw new InvalidArgumentException('Вход через VK ID отменён или не подтверждён.');
            }

            $validated = $request->validate([
                'state' => ['required', 'string', 'max:255'],
                'code' => ['required', 'string', 'max:4096'],
                'device_id' => ['required', 'string', 'max:255'],
            ]);
            $flow = $flows->consume($request, $validated['state']);
            $failureRoute = $flow['mode'] === 'link' ? 'account.contacts' : 'login';
            $tokens = $client->exchangeCode(
                $validated['code'],
                $validated['device_id'],
                $flow['code_verifier'],
                $validated['state'],
            );
            $identity = $client->userInfo($tokens['access_token']);

            if (! hash_equals($tokens['user_id'], $identity->id)) {
                throw new InvalidArgumentException('VK ID вернул несовпадающие данные пользователя.');
            }

            if ($flow['mode'] === 'link') {
                $currentUser = $request->user()?->canonical();

                if ($currentUser === null || $flow['user_id'] !== (int) $currentUser->id) {
                    throw new InvalidArgumentException('Сессия привязки VK ID изменилась. Начните привязку заново.');
                }

                $result = $link->handle($currentUser, $identity, $flow['issued_at'] ?? null);

                if ($result['status'] === 'duplicate') {
                    return redirect()->route('account.contacts')->with(
                        'warning',
                        'Этот VK ID уже связан с другим аккаунтом MSKBA. Запрос на проверку дубля создан для администратора.',
                    );
                }

                $resumeUrl = $creationIntent->consumeAllowedReturnUrl($request);

                return redirect()
                    ->to($resumeUrl ?? $flow['redirect_url'])
                    ->with(
                        'success',
                        $resumeUrl === null
                            ? 'VK ID подтверждён и привязан к аккаунту.'
                            : 'VK ID подтверждён. Право на создание включено — можно продолжить.',
                    );
            }

            if (! VkAccount::query()->where('vk_user_id', $identity->id)->exists()) {
                $request->session()->put('vk.pending_registration', [
                    'identity' => [
                        'id' => $identity->id,
                        'first_name' => $identity->firstName,
                        'last_name' => $identity->lastName,
                        'avatar_url' => $identity->avatarUrl,
                        'raw_data' => $identity->rawData,
                        'gender' => $identity->gender,
                        'birth_date' => $identity->birthDate,
                    ],
                    'redirect_url' => $flow['redirect_url'],
                    'expires_at' => now()->addMinutes(10)->timestamp,
                ]);
                $redirects->forgetIntended($request);

                return redirect()->route('auth.vk.consent');
            }

            $result = $resolveUser->handle($identity);
            $authenticate->handle($result['user']);
            $redirects->forgetIntended($request);

            return redirect()->to($flow['redirect_url'])->with('success', 'Вы вошли через VK ID.');
        } catch (InvalidArgumentException $exception) {
            return redirect()->route($failureRoute)->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route($failureRoute)->with('error', 'Не удалось завершить вход через VK ID. Попробуйте ещё раз.');
        }
    }
}
