<?php

namespace App\Tests\Controller;

use App\Client\CardDataProviderFactory;
use App\Controller\AdminAuthController;
use App\Controller\BgaDeckController;
use App\Controller\DevAuthController;
use App\Controller\DevDebugController;
use App\Entity\Deck;
use App\Entity\User;
use App\Enum\DeckFormat;
use App\EventSubscriber\AdminSessionGuard;
use App\Repository\DeckRepository;
use App\Repository\UserRepository;
use App\Serializer\BgaDeckSerializer;
use App\Service\KeycloakJwtDecoder;
use App\Validator\Format\DeckFormatValidatorFactory;
use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

class SecurityHardeningTest extends WebTestCase
{
    private const string TEST_SECRET = '$ecretf0rt3st_extended_for_hs256_tests';

    private KernelBrowser $client;
    private MockHttpClient $alteredCoreMock;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->alteredCoreMock = static::getContainer()->get('altered_core.mock_http_client');
        $this->alteredCoreMock->setResponseFactory(
            static fn (): MockResponse => new MockResponse('[]', ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']])
        );
    }

    private function makeToken(string $sub, ?string $scope = 'openid read-decks write-deck', string $iss = 'dev'): string
    {
        $payload = [
            'sub' => $sub,
            'preferred_username' => 'secuser',
            'email' => $sub.'@example.test',
            'iss' => $iss,
            'iat' => time(),
            'exp' => time() + 3600,
        ];

        if (null !== $scope) {
            $payload['scope'] = $scope;
        }

        return JWT::encode($payload, self::TEST_SECRET, 'HS256');
    }

    private function authHeaders(string $sub, ?string $scope = 'openid read-decks write-deck', string $contentType = 'application/json', string $iss = 'dev'): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->makeToken($sub, $scope, $iss),
            'CONTENT_TYPE' => $contentType,
        ];
    }

    private function createDeck(string $sub, array $body): array
    {
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    // ── OAuth scope & issuer enforcement ──────────────────────────────────────

    public function testMyDecksRequiresReadDecksScope(): void
    {
        $sub = 'sec-read-'.__FUNCTION__;

        $this->client->request('GET', '/api/decks');
        $this->assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/decks', [], [], $this->authHeaders($sub, 'openid'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks', [], [], $this->authHeaders($sub, 'openid write-deck'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks', [], [], $this->authHeaders($sub, null));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks', [], [], $this->authHeaders($sub, 'openid read-decks'));
        $this->assertResponseIsSuccessful();
    }

    public function testDeckWritesRequireWriteDeckScopeAndOwnership(): void
    {
        $owner = 'sec-owner-'.__FUNCTION__;
        $other = 'sec-other-'.__FUNCTION__;

        // POST without write-deck scope -> 403
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($owner, 'openid read-decks'), (string) json_encode(['name' => 'No Write']));
        $this->assertResponseStatusCodeSame(403);

        // POST with write-deck scope -> 201
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($owner, 'openid write-deck'), (string) json_encode(['name' => 'Write Ok', 'isDraft' => true]));
        $this->assertResponseStatusCodeSame(201);
        $deck = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotEmpty($deck['id']);

        // PATCH without write-deck scope -> 403
        $this->client->request('PATCH', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($owner, 'openid read-decks', 'application/merge-patch+json'), (string) json_encode(['name' => 'Blocked']));
        $this->assertResponseStatusCodeSame(403);

        // PATCH by another user with write-deck scope -> 403 (IDOR blocked)
        $this->client->request('PATCH', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($other, 'openid write-deck', 'application/merge-patch+json'), (string) json_encode(['name' => 'Stolen']));
        $this->assertResponseStatusCodeSame(403);

        // PATCH by owner with write-deck scope -> 200
        $this->client->request('PATCH', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($owner, 'openid write-deck', 'application/merge-patch+json'), (string) json_encode(['name' => 'Renamed']));
        $this->assertResponseIsSuccessful();

        // DELETE without write-deck scope -> 403
        $this->client->request('DELETE', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($owner, 'openid read-decks'));
        $this->assertResponseStatusCodeSame(403);

        // DELETE by another user with write-deck scope -> 403 (IDOR blocked)
        $this->client->request('DELETE', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($other, 'openid write-deck'));
        $this->assertResponseStatusCodeSame(403);

        // DELETE by owner with write-deck scope -> 204
        $this->client->request('DELETE', '/api/decks/'.$deck['id'], [], [], $this->authHeaders($owner, 'openid write-deck'));
        $this->assertResponseStatusCodeSame(204);
    }

    public function testPrivateAndDraftDeckReadEnforcesScopeAndOwnership(): void
    {
        $owner = 'sec-owner-'.__FUNCTION__;
        $other = 'sec-other-'.__FUNCTION__;

        $privateDeck = $this->createDeck($owner, ['name' => 'Private', 'isPublic' => false, 'isDraft' => false]);
        $publicDraft = $this->createDeck($owner, ['name' => 'Draft', 'isPublic' => true, 'isDraft' => true]);
        $publicDeck = $this->createDeck($owner, ['name' => 'Public', 'isPublic' => true, 'isDraft' => false]);

        // Private deck: 401 anon, 403 owner without read-decks, 403 other user, 200 owner with read-decks
        $this->client->request('GET', '/api/decks/'.$privateDeck['id']);
        $this->assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/decks/'.$privateDeck['id'], [], [], $this->authHeaders($owner, 'openid'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks/'.$privateDeck['id'], [], [], $this->authHeaders($other, 'openid read-decks'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks/'.$privateDeck['id'], [], [], $this->authHeaders($owner, 'openid read-decks'));
        $this->assertResponseIsSuccessful();

        // Public draft deck: never exposed unauthenticated or without read-decks
        $this->client->request('GET', '/api/decks/'.$publicDraft['id']);
        $this->assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/decks/'.$publicDraft['id'], [], [], $this->authHeaders($owner, 'openid'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/api/decks/'.$publicDraft['id'], [], [], $this->authHeaders($owner, 'openid read-decks'));
        $this->assertResponseIsSuccessful();

        // Public non-draft deck: readable anonymously and with openid-only token
        $this->client->request('GET', '/api/decks/'.$publicDeck['id']);
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/api/decks/'.$publicDeck['id'], [], [], $this->authHeaders($other, 'openid'));
        $this->assertResponseIsSuccessful();
    }

    public function testNonDeckAuthenticatedEndpointsStillWorkWithOpenIdOnlyScope(): void
    {
        $owner = 'sec-owner-'.__FUNCTION__;
        $voter = 'sec-voter-'.__FUNCTION__;

        $publicDeck = $this->createDeck($owner, ['name' => 'Upvote Target', 'isPublic' => true, 'isDraft' => false]);
        $draftDeck = $this->createDeck($owner, ['name' => 'Draft Target', 'isPublic' => true, 'isDraft' => true]);

        // /api/me works with openid scope only
        $this->client->request('GET', '/api/me', [], [], $this->authHeaders($voter, 'openid'));
        $this->assertResponseIsSuccessful();

        // Upvoting requires write-deck scope; openid-only and read-decks-only are rejected (403)
        $this->client->request('POST', '/api/decks/'.$publicDeck['id'].'/upvote', [], [], $this->authHeaders($voter, 'openid'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/api/decks/'.$publicDeck['id'].'/upvote', [], [], $this->authHeaders($voter, 'openid read-decks'));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/api/decks/'.$publicDeck['id'].'/upvote', [], [], $this->authHeaders($voter, 'openid write-deck'));
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/api/decks/'.$draftDeck['id'].'/upvote', [], [], $this->authHeaders($voter, 'openid write-deck'));
        $this->assertResponseStatusCodeSame(404);

        // /api/admin/stats works for admin with openid profile email (no deck scopes)
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin = (new User())->setKeycloakId('sec-admin-'.__FUNCTION__)->setIsAdmin(true);
        $em->persist($admin);
        $em->flush();

        $this->client->request('GET', '/api/admin/stats', [], [], $this->authHeaders('sec-admin-'.__FUNCTION__, 'openid profile email'));
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/api/admin/stats', [], [], $this->authHeaders($voter, 'openid read-decks write-deck'));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTokenWithWrongIssuerReturns401(): void
    {
        $this->client->request('GET', '/api/decks', [], [], $this->authHeaders('sec-bad-iss', 'openid read-decks', 'application/json', 'https://evil.example/realms/players'));

        $this->assertResponseStatusCodeSame(401);
    }

    // ── AdminAuthController OAuth state CSRF & /admin/debug-token guard ───────

    public function testAdminLoginSetsRandomStateAndCallbackRejectsMissingOrInvalidState(): void
    {
        $this->client->request('GET', '/admin/login');
        $this->assertResponseRedirects();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);

        self::assertArrayHasKey('state', $query);
        self::assertIsString($query['state']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $query['state']);

        // Missing state -> 400
        $this->client->request('GET', '/admin/callback?code=fake-code');
        $this->assertResponseStatusCodeSame(400);

        // Re-login to seed a fresh state, then send wrong state -> 403
        $this->client->request('GET', '/admin/login');
        $this->client->request('GET', '/admin/callback?code=fake-code&state=wrong-state-value');
        $this->assertResponseStatusCodeSame(403);

        // Array state -> 400
        $this->client->request('GET', '/admin/callback?code=fake-code&state[]=arr');
        $this->assertResponseStatusCodeSame(400);

        // Replay after state was consumed on previous callback -> 403
        $this->client->request('GET', '/admin/callback?code=fake-code&state='.$query['state']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminDebugTokenReturns404InProdAndRequiresAdminInDev(): void
    {
        $userRepo = $this->createStub(UserRepository::class);
        $jwtDecoder = static::getContainer()->get(KeycloakJwtDecoder::class);

        $prodController = new AdminAuthController(
            httpClient: new MockHttpClient(),
            jwtDecoder: $jwtDecoder,
            userRepository: $userRepo,
            keycloakBaseUrl: 'https://auth.example.test',
            keycloakRealm: 'players',
            keycloakClientId: 'test',
            keycloakClientSecret: 'secret',
            appEnv: 'prod',
        );

        $request = Request::create('/admin/debug-token', 'GET');
        $session = new Session(new MockArraySessionStorage());
        $session->set('admin_user_id', Uuid::v4()->toRfc4122());
        $session->set('admin_access_token', 'fake-token');
        $request->setSession($session);

        // In prod, AdminAuthController::debugToken() MUST throw 404 even with an admin session
        try {
            $prodController->debugToken($request);
            self::fail('Expected NotFoundHttpException in prod.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        // In prod, AdminSessionGuard MUST throw 404 on /admin/debug-token even unauthenticated
        $guard = new AdminSessionGuard($this->createStub(RouterInterface::class), $userRepo, 'prod');
        $anonRequest = Request::create('/admin/debug-token', 'GET');
        $anonRequest->setSession(new Session(new MockArraySessionStorage()));
        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $anonRequest,
            HttpKernelInterface::MAIN_REQUEST,
        );

        try {
            $guard->onRequest($event);
            self::fail('Expected NotFoundHttpException from AdminSessionGuard in prod.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        // In dev, AdminAuthController::debugToken() rejects non-admin sessions with 403
        $nonAdmin = (new User())->setKeycloakId('non-admin')->setIsAdmin(false);
        $nonAdminRepo = $this->createStub(UserRepository::class);
        $nonAdminRepo->method('find')->willReturn($nonAdmin);

        $devController = new AdminAuthController(
            httpClient: new MockHttpClient(),
            jwtDecoder: $jwtDecoder,
            userRepository: $nonAdminRepo,
            keycloakBaseUrl: 'https://auth.example.test',
            keycloakRealm: 'players',
            keycloakClientId: 'test',
            keycloakClientSecret: 'secret',
            appEnv: 'dev',
        );

        $this->expectException(AccessDeniedException::class);
        $devController->debugToken($request);
    }

    // ── DevAuthController & DevDebugController prod guard ─────────────────────

    public function testDevAuthAndDevDebugAreHardBlockedInProd(): void
    {
        $devAuth = new DevAuthController(self::TEST_SECRET, devAuthEnabled: true, appEnv: 'prod');
        try {
            $devAuth(Request::create('/api/dev/auth', 'POST', [], [], [], [], '{}'));
            self::fail('Expected NotFoundHttpException from DevAuthController in prod.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        $devDebug = new DevDebugController(kernelDebug: true, devAuthEnabled: true, appEnv: 'prod');
        try {
            $devDebug();
            self::fail('Expected NotFoundHttpException from DevDebugController in prod.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testDevAuthHandlesMalformedBodyAndIncludesDefaultScopes(): void
    {
        $this->client->request('POST', '/api/dev/auth', [], [], ['CONTENT_TYPE' => 'application/json'], '"not-an-object"');
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsString($data['payload']['sub']);
        self::assertStringContainsString('read-decks', $data['payload']['scope']);
        self::assertStringContainsString('write-deck', $data['payload']['scope']);

        $this->client->request('POST', '/api/dev/auth', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'sub' => ['not-a-string'],
            'scope' => 'openid',
        ]));
        $this->assertResponseIsSuccessful();
        $data2 = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsString($data2['payload']['sub']);
        self::assertSame('openid', $data2['payload']['scope']);
    }

    // ── BGA API key fail-closed unit check ────────────────────────────────────

    public function testBgaDeckItemFailsClosedWhenBgaApiKeyIsEmpty(): void
    {
        $deck = $this->createStub(Deck::class);
        $deck->method('getIsPublic')->willReturn(false);
        $deck->method('getIsDraft')->willReturn(false);

        $repo = $this->createStub(DeckRepository::class);
        $repo->method('find')->willReturn($deck);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);

        $controller = new BgaDeckController(
            deckRepository: $repo,
            security: $security,
            bgaDeckSerializer: static::getContainer()->get(BgaDeckSerializer::class),
            cardDataProviderFactory: static::getContainer()->get(CardDataProviderFactory::class),
            validatorFactory: static::getContainer()->get(DeckFormatValidatorFactory::class),
            bgaApiKey: '',
        );

        $request = Request::create('/api/bga/decks/00000000-0000-0000-0000-000000000001', 'GET');
        $request->headers->set('X-Api-Key', '');

        $this->expectException(UnauthorizedHttpException::class);
        $controller->item($request, '00000000-0000-0000-0000-000000000001');
    }

    // ── Sibling hardening: pagination overflow, null bytes, bad inputs ────────

    public function testPublicDecksPaginationOverflowDoesNot500(): void
    {
        foreach (['999999999999999999', '500000000000000000', '9223372036854775807', '307445734561825860'] as $page) {
            $this->client->request('GET', '/api/decks/public?page='.$page);
            $this->assertResponseIsSuccessful();
            $data = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertSame([], $data['member']);
        }
    }

    public function testNullBytesInQueryParamsAndJsonBodyAreRejectedCleanly(): void
    {
        $sub = 'sec-nul-'.__FUNCTION__;

        $this->client->request('GET', '/api/decks/public?name=foo%00bar');
        $this->assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/api/decks?faction=AX%00', [], [], $this->authHeaders($sub));
        $this->assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/api/bga/decks?name=foo%00bar', [], [], $this->authHeaders($sub));
        $this->assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => "Bad\0Name",
            'isDraft' => true,
        ]));
        $this->assertResponseStatusCodeSame(422);
    }

    public function testMalformedFormatDuplicateCardsAndBadPatchUuidDoNot500(): void
    {
        $sub = 'sec-malformed-'.__FUNCTION__;

        // Array format -> 422 validation violation (not PHP Warning / 500)
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Bad Format Array',
            'format' => ['standard'],
        ]));
        $this->assertResponseStatusCodeSame(422);

        // Unknown format string -> 422 validation violation (not 500)
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Bad Format String',
            'format' => 'not_a_real_format',
        ]));
        $this->assertResponseStatusCodeSame(422);

        // Duplicate cardReference on POST -> 422 (not Postgres unique constraint 500)
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Duplicate Cards',
            'isDraft' => true,
            'deckCards' => [
                ['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 1],
                ['cardReference' => 'ALT_CORE_B_AX_01_C', 'quantity' => 2],
            ],
        ]));
        $this->assertResponseStatusCodeSame(422);

        // Non-UUID on PATCH -> 404 (not Postgres UUID syntax 500)
        $this->client->request('PATCH', '/api/decks/not-a-uuid', [], [], $this->authHeaders($sub, 'openid write-deck', 'application/merge-patch+json'), (string) json_encode([
            'name' => 'Nope',
        ]));
        $this->assertResponseStatusCodeSame(404);

        // Array query params on public endpoints -> 400 (not 500)
        $this->client->request('GET', '/api/decks/public?page[]=1');
        $this->assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/api/decks/public/heroes?locale[]=fr');
        $this->assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/api/formats?hiddenFormats[]=true');
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAdminLoginRespectsTrustedProxyHeadersAndIgnoresUntrustedProxy(): void
    {
        // Private proxy IP (e.g. Traefik in Docker) -> X-Forwarded-Proto/Host honored
        $this->client->request('GET', '/admin/login', [], [], [
            'REMOTE_ADDR' => '172.18.0.2',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'decks.altered.local.gd',
            'HTTP_X_FORWARDED_PORT' => '443',
        ]);
        $this->assertResponseRedirects();

        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame('https://decks.altered.local.gd/admin/callback', $query['redirect_uri'] ?? null);

        // Public untrusted IP -> forwarded headers ignored
        $this->client->request('GET', '/admin/login', [], [], [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);
        $this->assertResponseRedirects();

        $untrustedLocation = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($untrustedLocation, \PHP_URL_QUERY), $untrustedQuery);
        self::assertSame('http://localhost/admin/callback', $untrustedQuery['redirect_uri'] ?? null);
    }

    public function testDeckCardReferenceLengthTrailingNewlineAndDeckCardsCountCapRejectedWith422(): void
    {
        $sub = 'sec-cardref-'.__FUNCTION__;

        // >100-char cardReference -> 422 (not Postgres VARCHAR(100) 500)
        $tooLongRef = 'ALT_CORE_B_AX_'.str_repeat('0', 100).'_C';
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Too Long Ref',
            'isDraft' => true,
            'deckCards' => [['cardReference' => $tooLongRef, 'quantity' => 1]],
        ]));
        $this->assertResponseStatusCodeSame(422);

        // Trailing newline in cardReference -> 422 (/D regex flag)
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Trailing Newline Ref',
            'isDraft' => true,
            'deckCards' => [['cardReference' => "ALT_CORE_B_AX_04_C\n", 'quantity' => 1]],
        ]));
        $this->assertResponseStatusCodeSame(422);

        // >250 deckCards -> 422 (Assert\Count max=250)
        $tooManyCards = [];
        for ($i = 1; $i <= 251; ++$i) {
            $tooManyCards[] = ['cardReference' => sprintf('ALT_CORE_B_AX_%d_C', $i), 'quantity' => 1];
        }
        $this->client->request('POST', '/api/decks', [], [], $this->authHeaders($sub), (string) json_encode([
            'name' => 'Too Many Cards',
            'isDraft' => true,
            'deckCards' => $tooManyCards,
        ]));
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAdminBgaIndexListsAllLegalDecksAndShowRendersEnumFormat(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $admin = (new User())->setKeycloakId('sec-bga-admin-'.__FUNCTION__)->setIsAdmin(true);
        $player = (new User())->setKeycloakId('sec-bga-player-'.__FUNCTION__)->setIsAdmin(false);
        $em->persist($admin);
        $em->persist($player);

        $standardDeck = (new Deck())
            ->setName('Admin BGA Standard Deck')
            ->setFormat(DeckFormat::Standard)
            ->setLegal(true)
            ->setUser($player)
            ->setStats([
                'totalCards' => 39,
                'hero' => ['reference' => 'ALT_CORE_B_AX_01_C', 'name' => 'Sierra', 'imagePath' => null],
                'byRarity' => ['C' => 39, 'R' => 0, 'U' => 0, 'E' => 0],
            ]);
        $noFormatDeck = (new Deck())
            ->setName('Admin BGA Null Format Deck')
            ->setFormat(null)
            ->setLegal(false)
            ->setUser($player);

        $em->persist($standardDeck);
        $em->persist($noFormatDeck);
        $em->flush();

        // Fail-closed safety preserved for non-admin repository API calls with null user
        /** @var DeckRepository $deckRepo */
        $deckRepo = static::getContainer()->get(DeckRepository::class);
        self::assertSame([], $deckRepo->findBgaDecks(null, 1, 20, '', ['AX', 'BR', 'MU', 'LY', 'OR', 'YZ'], '', '', ['standard']));
        self::assertSame(0, $deckRepo->countBgaDecks(null, '', ['AX', 'BR', 'MU', 'LY', 'OR', 'YZ'], '', '', ['standard']));

        // Authenticate admin session
        /** @var SessionFactoryInterface $sessionFactory */
        $sessionFactory = static::getContainer()->get('session.factory');
        $session = $sessionFactory->createSession();
        $session->set('admin_user_id', $admin->getId()->toRfc4122());
        $session->save();
        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        // /admin/bga lists the legal standard deck owned by another user
        $this->client->request('GET', '/admin/bga');
        $this->assertResponseIsSuccessful();
        $indexContent = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Admin BGA Standard Deck', $indexContent);
        self::assertStringNotContainsString('Aucun deck.', $indexContent);

        // /admin/bga/{id} renders 200 with DeckFormat backed enum value
        $this->client->request('GET', '/admin/bga/'.$standardDeck->getId()->toRfc4122());
        $this->assertResponseIsSuccessful();
        $showContent = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Admin BGA Standard Deck', $showContent);
        self::assertStringContainsString('<dd>standard</dd>', $showContent);

        // /admin/bga/{id} renders 200 with em-dash fallback when format is null
        $this->client->request('GET', '/admin/bga/'.$noFormatDeck->getId()->toRfc4122());
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('<dd>—</dd>', (string) $this->client->getResponse()->getContent());
    }
}
