<?php

namespace App\Service;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class KeycloakJwtDecoder
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private string $keycloakBaseUrl,
        private string $keycloakRealm,
        private string $appSecret,
        private bool $devAuthEnabled,
        private string $appEnv = 'prod',
        private string $keycloakIssuer = '',
    ) {
    }

    public function decode(string $token): object
    {
        if ('' === $token || str_contains($token, "\0") || 1 === preg_match('/\s/', $token)) {
            throw new \UnexpectedValueException('Malformed token.');
        }

        $parts = explode('.', $token);
        if (3 !== count($parts)) {
            throw new \UnexpectedValueException('Malformed token.');
        }

        if ($this->isDevAuthAllowed()) {
            $rawPayload = base64_decode(strtr($parts[1], '-_', '+/'), true);
            $payload = is_string($rawPayload) ? json_decode($rawPayload, true) : null;
            if (is_array($payload) && ($payload['iss'] ?? null) === 'dev') {
                $decoded = JWT::decode($token, new Key($this->appSecret, 'HS256'));
                if (($decoded->iss ?? null) !== 'dev') {
                    throw new \UnexpectedValueException('Invalid token issuer.');
                }

                $this->assertExpirationClaim($decoded);

                return $decoded;
            }
        }

        $decoded = JWT::decode($token, JWK::parseKeySet($this->getJwks()));

        $issuer = $decoded->iss ?? null;
        if (!is_string($issuer) || !hash_equals($this->expectedIssuer(), $issuer)) {
            throw new \UnexpectedValueException('Invalid token issuer.');
        }

        $this->assertExpirationClaim($decoded);

        return $decoded;
    }

    private function isDevAuthAllowed(): bool
    {
        return $this->devAuthEnabled
            && in_array($this->appEnv, ['dev', 'test'], true)
            && '' !== $this->appSecret;
    }

    private function assertExpirationClaim(object $decoded): void
    {
        if (!isset($decoded->exp) || (!is_int($decoded->exp) && !is_float($decoded->exp))) {
            throw new \UnexpectedValueException('Token missing exp claim.');
        }
    }

    private function expectedIssuer(): string
    {
        $configured = rtrim(trim($this->keycloakIssuer), '/');
        if ('' !== $configured) {
            return $configured;
        }

        $baseUrl = rtrim(trim($this->keycloakBaseUrl), '/');
        $realm = trim($this->keycloakRealm, '/ ');
        if ('' === $baseUrl || '' === $realm) {
            throw new \UnexpectedValueException('Keycloak issuer is not configured.');
        }

        return sprintf('%s/realms/%s', $baseUrl, $realm);
    }

    private function getJwks(): array
    {
        return $this->cache->get('keycloak_jwks', function (ItemInterface $item) {
            $item->expiresAfter(3600);
            $url = sprintf(
                '%s/realms/%s/protocol/openid-connect/certs',
                rtrim(trim($this->keycloakBaseUrl), '/'),
                trim($this->keycloakRealm, '/ '),
            );

            return $this->httpClient->request('GET', $url)->toArray();
        });
    }
}
