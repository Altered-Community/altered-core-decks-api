<?php

namespace App\Tests\Service;

use App\Service\KeycloakJwtDecoder;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class KeycloakJwtDecoderTest extends TestCase
{
    private const string APP_SECRET = 'test-secret-for-hs256-jwt-validation-at-least-32-bytes';
    private const string KEYCLOAK_BASE_URL = 'https://auth.altered.test';
    private const string KEYCLOAK_REALM = 'players';
    private const string EXPECTED_ISSUER = 'https://auth.altered.test/realms/players';

    /** @var array{privateKey: \OpenSSLAsymmetricKey, jwks: array<string, mixed>, kid: string} */
    private array $rsa;

    protected function setUp(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => \OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key);

        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        $kid = 'test-key-1';
        $this->rsa = [
            'privateKey' => $key,
            'kid' => $kid,
            'jwks' => [
                'keys' => [[
                    'kty' => 'RSA',
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => $kid,
                    'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                    'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
                ]],
            ],
        ];
    }

    private function makeDecoder(
        bool $devAuthEnabled = false,
        string $appEnv = 'prod',
        string $appSecret = self::APP_SECRET,
        string $keycloakBaseUrl = self::KEYCLOAK_BASE_URL,
        string $keycloakRealm = self::KEYCLOAK_REALM,
        string $keycloakIssuer = '',
    ): KeycloakJwtDecoder {
        $jwksJson = (string) json_encode($this->rsa['jwks']);
        $httpClient = new MockHttpClient(
            static fn (): MockResponse => new MockResponse($jwksJson, [
                'http_code' => 200,
                'response_headers' => ['Content-Type: application/json'],
            ])
        );

        return new KeycloakJwtDecoder(
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
            keycloakBaseUrl: $keycloakBaseUrl,
            keycloakRealm: $keycloakRealm,
            appSecret: $appSecret,
            devAuthEnabled: $devAuthEnabled,
            appEnv: $appEnv,
            keycloakIssuer: $keycloakIssuer,
        );
    }

    private function signRsaToken(array $claims): string
    {
        return JWT::encode($claims, $this->rsa['privateKey'], 'RS256', $this->rsa['kid']);
    }

    public function testDecodesValidKeycloakTokenWithMatchingIssuer(): void
    {
        $decoder = $this->makeDecoder(keycloakBaseUrl: self::KEYCLOAK_BASE_URL.'/');
        $token = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => self::EXPECTED_ISSUER,
            'scope' => 'openid read-decks write-deck',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $decoded = $decoder->decode($token);

        self::assertSame('11111111-1111-1111-1111-111111111111', $decoded->sub);
        self::assertSame(self::EXPECTED_ISSUER, $decoded->iss);
        self::assertSame('openid read-decks write-deck', $decoded->scope);
    }

    public function testRejectsKeycloakTokenWithWrongIssuer(): void
    {
        $decoder = $this->makeDecoder();
        $token = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => 'https://evil.example.test/realms/players',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid token issuer.');

        $decoder->decode($token);
    }

    public function testRejectsKeycloakTokenWithMissingIssuer(): void
    {
        $decoder = $this->makeDecoder();
        $token = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid token issuer.');

        $decoder->decode($token);
    }

    public function testAcceptsDevTokenInDevAndTestWhenEnabled(): void
    {
        foreach (['dev', 'test'] as $env) {
            $decoder = $this->makeDecoder(devAuthEnabled: true, appEnv: $env);
            $token = JWT::encode([
                'sub' => 'dev-user-1',
                'iss' => 'dev',
                'scope' => 'openid read-decks',
                'iat' => time(),
                'exp' => time() + 300,
            ], self::APP_SECRET, 'HS256');

            $decoded = $decoder->decode($token);
            self::assertSame('dev-user-1', $decoded->sub);
            self::assertSame('dev', $decoded->iss);
        }
    }

    public function testRejectsDevTokenInProdEvenWhenDevAuthFlagIsTrue(): void
    {
        $decoder = $this->makeDecoder(devAuthEnabled: true, appEnv: 'prod');
        $token = JWT::encode([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'scope' => 'openid read-decks write-deck',
            'iat' => time(),
            'exp' => time() + 300,
        ], self::APP_SECRET, 'HS256');

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testRejectsDevTokenWhenDevAuthDisabled(): void
    {
        $decoder = $this->makeDecoder(devAuthEnabled: false, appEnv: 'dev');
        $token = JWT::encode([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'iat' => time(),
            'exp' => time() + 300,
        ], self::APP_SECRET, 'HS256');

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testRejectsDevTokenWithEmptyAppSecret(): void
    {
        $decoder = $this->makeDecoder(devAuthEnabled: true, appEnv: 'dev', appSecret: '');
        $token = JWT::encode([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'iat' => time(),
            'exp' => time() + 300,
        ], self::APP_SECRET, 'HS256');

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testRejectsAlgNoneToken(): void
    {
        $decoder = $this->makeDecoder(devAuthEnabled: true, appEnv: 'dev');
        $header = JWT::urlsafeB64Encode((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));
        $payload = JWT::urlsafeB64Encode((string) json_encode([
            'sub' => 'attacker',
            'iss' => 'dev',
            'exp' => time() + 300,
        ]));

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($header.'.'.$payload.'.');
    }

    public function testUsesExplicitKeycloakIssuerWhenConfigured(): void
    {
        $decoder = $this->makeDecoder(
            keycloakBaseUrl: 'http://keycloak-internal:8080',
            keycloakRealm: 'players',
            keycloakIssuer: 'https://auth.altered.re/realms/players/',
        );

        $validToken = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => 'https://auth.altered.re/realms/players',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $decoded = $decoder->decode($validToken);
        self::assertSame('https://auth.altered.re/realms/players', $decoded->iss);

        $internalIssToken = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => 'http://keycloak-internal:8080/realms/players',
            'iat' => time(),
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid token issuer.');

        $decoder->decode($internalIssToken);
    }

    public function testRejectsKeycloakTokenWithoutExpClaim(): void
    {
        $decoder = $this->makeDecoder();
        $token = $this->signRsaToken([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => self::EXPECTED_ISSUER,
            'iat' => time(),
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Token missing exp claim.');

        $decoder->decode($token);
    }

    public function testRejectsDevTokenWithoutExpClaim(): void
    {
        $decoder = $this->makeDecoder(devAuthEnabled: true, appEnv: 'dev');
        $token = JWT::encode([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'iat' => time(),
        ], self::APP_SECRET, 'HS256');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Token missing exp claim.');

        $decoder->decode($token);
    }
}
