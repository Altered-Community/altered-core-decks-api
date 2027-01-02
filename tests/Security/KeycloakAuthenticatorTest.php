<?php

namespace App\Tests\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\KeycloakAuthenticator;
use App\Service\KeycloakJwtDecoder;
use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;

class KeycloakAuthenticatorTest extends TestCase
{
    private const string APP_SECRET = 'test-secret-for-hs256-jwt-validation-at-least-32-bytes';

    private function makeJwtDecoder(): KeycloakJwtDecoder
    {
        return new KeycloakJwtDecoder(
            httpClient: new MockHttpClient(),
            cache: new ArrayAdapter(),
            keycloakBaseUrl: 'https://auth.altered.test',
            keycloakRealm: 'players',
            appSecret: self::APP_SECRET,
            devAuthEnabled: true,
            appEnv: 'test',
        );
    }

    private function makeDevToken(string $sub, ?string $scope): string
    {
        $claims = [
            'sub' => $sub,
            'email' => $sub.'@example.test',
            'pseudo' => 'nick-'.$sub,
            'locale' => 'fr',
            'iss' => 'dev',
            'iat' => time(),
            'exp' => time() + 300,
        ];
        if (null !== $scope) {
            $claims['scope'] = $scope;
        }

        return JWT::encode($claims, self::APP_SECRET, 'HS256');
    }

    public function testDoesNotPersistUserWhenTokenHasNoDeckScopes(): void
    {
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findByKeycloakId')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $authenticator = new KeycloakAuthenticator($userRepo, $em, $this->makeJwtDecoder(), new NullLogger());
        $request = Request::create('/api/decks', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->makeDevToken('scopeless-user', 'openid profile email'),
        ]);

        $passport = $authenticator->authenticate($request);
        $user = $passport->getUser();

        self::assertInstanceOf(User::class, $user);
        self::assertNull($user->getId());
        self::assertSame('scopeless-user', $user->getKeycloakId());
        self::assertSame('nick-scopeless-user', $user->getUsername());

        $token = $authenticator->createToken($passport, 'api');
        self::assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_READ_DECKS, $token->getRoleNames());
        self::assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_DECK, $token->getRoleNames());
    }

    public function testReturnsExistingAdminWithoutFlushingWhenTokenHasNoDeckScopes(): void
    {
        $admin = (new User())->setKeycloakId('existing-admin')->setIsAdmin(true);

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findByKeycloakId')->willReturn($admin);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $authenticator = new KeycloakAuthenticator($userRepo, $em, $this->makeJwtDecoder(), new NullLogger());
        $request = Request::create('/api/admin/stats', 'GET', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->makeDevToken('existing-admin', 'openid profile email'),
        ]);

        $passport = $authenticator->authenticate($request);
        $token = $authenticator->createToken($passport, 'api');

        self::assertSame($admin, $passport->getUser());
        self::assertContains('ROLE_ADMIN', $token->getRoleNames());
        self::assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_READ_DECKS, $token->getRoleNames());
    }

    public function testPersistsUserAndGrantsScopeRolesWhenTokenCarriesDeckScopes(): void
    {
        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findByKeycloakId')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $em->expects(self::once())->method('flush');

        $authenticator = new KeycloakAuthenticator($userRepo, $em, $this->makeJwtDecoder(), new NullLogger());
        $request = Request::create('/api/decks', 'POST', [], [], [], [
            'HTTP_AUTHORIZATION' => 'bearer '.$this->makeDevToken('deck-writer', 'openid read-decks write-deck'),
        ]);

        self::assertTrue($authenticator->supports($request));

        $passport = $authenticator->authenticate($request);
        $token = $authenticator->createToken($passport, 'api');

        self::assertContains(KeycloakAuthenticator::ROLE_SCOPE_READ_DECKS, $token->getRoleNames());
        self::assertContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_DECK, $token->getRoleNames());
    }
}
