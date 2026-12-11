<?php

namespace App\Domains\Wildberries\Api;

use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;

final class WildberriesRequest
{
    public static function authorize(PendingRequest $request, #[\SensitiveParameter] string $token, bool $bearer = false): PendingRequest
    {
        $request->withHeaders([
            'Authorization' => $bearer ? 'Bearer '.$token : $token,
            'User-Agent' => (string) config('services.wildberries.user_agent', 'wbas_sellico.ru2823'),
        ]);

        $secret = trim((string) config('services.wildberries.client_secret', ''));
        if ($secret === '') {
            return $request;
        }

        // Only read the token type. WB verifies the token and rejects the secret with personal tokens.
        $payload = explode('.', $token)[1] ?? '';
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true);
        if (! in_array($claims['acc'] ?? null, [1, 4], true)) {
            return $request;
        }

        return $request->withoutRedirecting()->withRequestMiddleware(
            static function (RequestInterface $outbound) use ($secret): RequestInterface {
                $uri = $outbound->getUri();
                if ($uri->getScheme() === 'https' && preg_match('/\A[a-z0-9-]+-api\.wildberries\.ru\z/', $uri->getHost())) {
                    return $outbound->withHeader('X-Client-Secret', $secret);
                }

                return $outbound;
            }
        );
    }
}
