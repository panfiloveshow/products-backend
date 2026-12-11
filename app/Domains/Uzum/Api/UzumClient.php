<?php

namespace App\Domains\Uzum\Api;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP клиент для Uzum Market Seller OpenAPI.
 *
 * Авторизация: заголовок `Authorization: <token>` БЕЗ префикса Bearer.
 * Лимит Uzum: burst=2, replenish=2 req/sec (100 000/сутки) + Cloudflare WAF.
 */
class UzumClient
{
    private const USER_AGENT = 'Sellico-Uzum/1.0';
    private const MIN_INTERVAL_US = 520_000; // ≤ 2 req/sec

    private string $baseUrl;
    private string $apiKey;
    private int $timeout = 30;
    private ?float $lastRequestAt = null;

    public function __construct(?string $apiKey = null, ?string $baseUrl = null)
    {
        $this->apiKey = trim((string) ($apiKey ?? config('services.uzum.api_key') ?? ''));
        $this->baseUrl = rtrim($baseUrl ?? config('services.uzum.base_url') ?? 'https://api-seller.uzum.uz/api/seller-openapi', '/');
    }

    /**
     * GET запрос к API.
     */
    public function get(string $endpoint, array $params = []): ?array
    {
        return $this->send('GET', $endpoint, $params);
    }

    /**
     * POST запрос к API.
     */
    public function post(string $endpoint, array $data = []): ?array
    {
        return $this->send('POST', $endpoint, $data);
    }

    /**
     * POST запрос с возвратом статуса и тела ошибки (для операционных вызовов FBS / цен).
     *
     * @return array{ok: bool, status: int, data: mixed, message: ?string}
     */
    public function postWithResult(string $endpoint, array $data = []): array
    {
        $this->throttleIfNeeded();
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->timeout($this->timeout)
                ->asJson()
                ->post($this->baseUrl . $endpoint, $data);
            $this->lastRequestAt = microtime(true);
            $this->respectRateLimitHeaders($response);

            $decoded = $response->json();
            if ($response->successful()) {
                return [
                    'ok' => true,
                    'status' => $response->status(),
                    'data' => $decoded,
                    'message' => null,
                ];
            }

            $msg = is_array($decoded)
                ? (string) ($decoded['errors'][0]['message'] ?? $decoded['error']['message'] ?? $decoded['message'] ?? '')
                : '';

            return [
                'ok' => false,
                'status' => $response->status(),
                'data' => $decoded,
                'message' => $msg !== '' ? $msg : ('Uzum API HTTP ' . $response->status()),
            ];
        } catch (\Throwable $e) {
            Log::error('Uzum API postWithResult exception', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 502,
                'data' => null,
                'message' => 'Не удалось связаться с Uzum API: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Бинарный GET-запрос (например, печать PDF этикеток FBS).
     */
    public function getRaw(string $endpoint, array $params = []): ?Response
    {
        $this->throttleIfNeeded();
        try {
            $headers = $this->getHeaders();
            $headers['Accept'] = '*/*';
            unset($headers['Content-Type']);

            $response = Http::withHeaders($headers)
                ->timeout($this->timeout)
                ->get($this->baseUrl . $endpoint, $params);
            $this->lastRequestAt = microtime(true);
            $this->respectRateLimitHeaders($response);

            return $response;
        } catch (\Throwable $e) {
            Log::error('Uzum API getRaw exception', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function send(string $method, string $endpoint, array $payload = []): ?array
    {
        $requestId = uniqid('uzum_req_', true);
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $this->throttleIfNeeded();

            try {
                $pending = Http::withHeaders($this->getHeaders())->timeout($this->timeout);
                $response = $method === 'POST'
                    ? $pending->asJson()->post($this->baseUrl . $endpoint, $payload)
                    : $pending->get($this->baseUrl . $endpoint, $payload);

                $this->lastRequestAt = microtime(true);
                $this->respectRateLimitHeaders($response);

                Log::info('Uzum API Response', [
                    'request_id' => $requestId,
                    'method' => $method,
                    'endpoint' => $endpoint,
                    'attempt' => $attempt,
                    'status' => $response->status(),
                    'response_size' => strlen($response->body()),
                    'rate_remaining' => $response->header('x-ratelimit-remaining'),
                    'rate_remaining_day' => $response->header('x-ratelimit-remaining-per-day'),
                ]);

                if ($response->successful()) {
                    return $response->json();
                }

                if ($response->status() === 429 && $attempt < $maxAttempts) {
                    usleep($attempt * 1_500_000);
                    continue;
                }

                Log::warning('Uzum API error', [
                    'request_id' => $requestId,
                    'method' => $method,
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                    'has_api_key' => $this->apiKey !== '',
                ]);

                return null;
            } catch (\Throwable $e) {
                Log::error('Uzum API exception', [
                    'request_id' => $requestId,
                    'method' => $method,
                    'endpoint' => $endpoint,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }
        }

        return null;
    }

    private function throttleIfNeeded(): void
    {
        if ($this->lastRequestAt === null) {
            return;
        }
        $elapsedUs = (int) ((microtime(true) - $this->lastRequestAt) * 1_000_000);
        if ($elapsedUs < self::MIN_INTERVAL_US) {
            usleep(self::MIN_INTERVAL_US - $elapsedUs);
        }
    }

    private function respectRateLimitHeaders(Response $response): void
    {
        $remaining = $response->header('x-ratelimit-remaining');
        if ($remaining !== '' && is_numeric($remaining) && (int) $remaining <= 0) {
            $replenish = max(1, (int) ($response->header('x-ratelimit-replenish-rate') ?: 2));
            usleep((int) ceil(1_000_000 / $replenish));
        }
    }

    private function getHeaders(): array
    {
        return [
            'Authorization' => $this->apiKey, // без префикса Bearer — требование Uzum
            'Accept' => 'application/json',
            'Accept-Language' => 'ru-RU',
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ];
    }

    public function setTimeout(int $seconds): self
    {
        $this->timeout = $seconds;
        return $this;
    }
}
