<?php

namespace App\Modules\Telegram\Infrastructure\Services;

use App\Modules\Telegram\Infrastructure\Exceptions\TelegramBotApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class TelegramBotApiClient
{
    public function isConfigured(): bool
    {
        return $this->isBotConfigured() && filled(config('telegram.main_chat_id'));
    }

    public function isBotConfigured(): bool
    {
        return filled(config('telegram.bot_token'))
            && TelegramStagingGuard::hasPinnedIdentity();
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function call(string $method, array $payload = [], ?int $timeoutSeconds = null): array
    {
        $token = (string) config('telegram.bot_token');

        if ($token === '') {
            throw new TelegramBotApiException('Telegram bot token is not configured.');
        }

        TelegramStagingGuard::assertMethodAllowed($method, $payload);

        try {
            $response = $this->request($timeoutSeconds)
                ->post($this->apiUrl($token, $method), $payload)
                ->throw()
                ->json();

            if (! is_array($response) || data_get($response, 'ok') !== true) {
                throw new TelegramBotApiException('Telegram API returned an invalid response.');
            }

            return $response;
        } catch (ConnectionException|RequestException $exception) {
            throw $this->apiException($exception, $token);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, array{contents: string, filename: string, mime: string}>  $files
     * @return array<string, mixed>
     */
    public function callMultipart(
        string $method,
        array $payload,
        array $files,
        ?int $timeoutSeconds = null,
    ): array {
        $token = (string) config('telegram.bot_token');

        if ($token === '') {
            throw new TelegramBotApiException('Telegram bot token is not configured.');
        }

        TelegramStagingGuard::assertMethodAllowed($method, $payload);

        try {
            $request = $this->request($timeoutSeconds, asJson: false)->asMultipart();

            foreach ($files as $field => $file) {
                $request = $request->attach(
                    $field,
                    $file['contents'],
                    $file['filename'],
                    ['Content-Type' => $file['mime']],
                );
            }

            $response = $request
                ->post($this->apiUrl($token, $method), $payload)
                ->throw()
                ->json();

            if (! is_array($response) || data_get($response, 'ok') !== true) {
                throw new TelegramBotApiException('Telegram API returned an invalid response.');
            }

            return $response;
        } catch (ConnectionException|RequestException $exception) {
            throw $this->apiException($exception, $token);
        }
    }

    public function downloadFile(string $filePath, ?int $timeoutSeconds = null): string
    {
        $token = (string) config('telegram.bot_token');
        if ($token === '' || $filePath === '' || str_contains($filePath, '..')) {
            throw new TelegramBotApiException('Telegram file path is invalid.');
        }

        TelegramStagingGuard::assertMethodAllowed('downloadFile', []);

        try {
            return $this->request($timeoutSeconds, asJson: false)
                ->get($this->fileUrl($token, $filePath))
                ->throw()
                ->body();
        } catch (ConnectionException|RequestException $exception) {
            throw $this->apiException($exception, $token);
        }
    }

    private function request(?int $timeoutSeconds = null, bool $asJson = true): PendingRequest
    {
        $options = [];
        $curlOptions = [];
        $proxy = trim((string) config('telegram.http_proxy'));
        $apiIp = trim((string) config('telegram.api_ip'));
        $forceIpv4 = (bool) config('telegram.force_ipv4', false);
        $baseHost = parse_url((string) config('telegram.api_base_url'), PHP_URL_HOST);

        if ($proxy !== '') {
            $options['proxy'] = $proxy;
        }

        if ($forceIpv4) {
            $curlOptions[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }

        if ($apiIp !== '' && is_string($baseHost) && $baseHost !== '') {
            $curlOptions[CURLOPT_RESOLVE] = ["{$baseHost}:443:{$apiIp}"];
            $curlOptions[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }

        if ($curlOptions !== []) {
            $options['curl'] = $curlOptions;
        }

        $request = Http::withOptions($options)
            ->timeout($timeoutSeconds ?? 15)
            ->connectTimeout(8);

        return $asJson ? $request->asJson() : $request;
    }

    private function apiUrl(string $token, string $method): string
    {
        $baseUrl = rtrim((string) config('telegram.api_base_url', 'https://api.telegram.org'), '/');

        return "{$baseUrl}/bot{$token}/{$method}";
    }

    private function fileUrl(string $token, string $filePath): string
    {
        $baseUrl = rtrim((string) config('telegram.api_base_url', 'https://api.telegram.org'), '/');

        return "{$baseUrl}/file/bot{$token}/".ltrim($filePath, '/');
    }

    private function apiException(Throwable $exception, string $token): TelegramBotApiException
    {
        $response = $exception instanceof RequestException ? $exception->response : null;
        $status = $response?->status();
        $rejected = $status !== null && $status >= 400 && $status < 500
            && $response->json('ok') === false
            && $response->json('error_code') === $status;
        $notModified = $rejected && $status === 400
            && str_starts_with((string) $response->json('description'), 'Bad Request: message is not modified');

        $retryAfter = null;
        if ($rejected && $status === 429) {
            $seconds = filter_var($response->json('parameters.retry_after'), FILTER_VALIDATE_INT);
            $retryAfter = $seconds !== false && $seconds > 0 ? $seconds : 30;
        }

        return new TelegramBotApiException(
            $this->safeError($exception, $token),
            $rejected,
            $notModified,
            $retryAfter,
            $exception instanceof ConnectionException || ($status !== null && $status >= 500),
        );
    }

    private function safeError(Throwable $exception, string $token): string
    {
        if ($exception instanceof RequestException && $exception->response !== null) {
            $description = $exception->response->json('description');
            $message = 'Telegram API returned HTTP '.$exception->response->status().'.'
                .(is_string($description) && $description !== '' ? ' '.$description : '');
        } else {
            $message = 'Telegram API connection failed.';
        }

        return str_replace($token, '***', $message);
    }
}
