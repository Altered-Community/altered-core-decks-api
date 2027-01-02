<?php

namespace App\Tests\Client;

use App\Client\AlteredCoreClient;
use App\Tests\Support\FrontierFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class AlteredCoreClientTest extends TestCase
{
    public function testCardGroupSlugsWalkEveryPageWithTheAfterIdCursor(): void
    {
        $requests = [];
        $pages = [
            array_map(static fn (int $id): array => ['id' => $id, 'slug' => 'S-'.$id], range(1, 1000)),
            [['id' => 1500, 'slug' => 'S-1500']],
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$pages): MockResponse {
            $requests[] = $url;

            return FrontierFixtures::json(['member' => array_shift($pages)]);
        });

        $client = new AlteredCoreClient($http, new TagAwareAdapter(new ArrayAdapter()), 'http://core');
        $slugs = $client->getCardGroupSlugsByGameplayFormat('FRONTIER');

        self::assertCount(1001, $slugs);
        self::assertSame('S-1500', end($slugs));
        self::assertCount(2, $requests);
        self::assertStringContainsString('/api/card_groups?gameplayFormat=FRONTIER&itemsPerPage=1000&page=1', $requests[0]);
        self::assertStringNotContainsString('afterId', $requests[0]);
        self::assertStringContainsString('afterId=1000', $requests[1]);
    }

    public function testInvalidateCardCacheForcesARefetch(): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return FrontierFixtures::json([['reference' => 'REF_1', 'gameplayFormat' => []]]);
        });
        $client = new AlteredCoreClient($http, new TagAwareAdapter(new ArrayAdapter()), 'http://core');

        $client->getCardsByReferences(['REF_1']);
        $client->getCardsByReferences(['REF_1']);
        self::assertSame(1, $calls);

        $client->invalidateCardCache();
        $client->getCardsByReferences(['REF_1']);
        self::assertSame(2, $calls);
    }

    public function testGetCardByReferencesReturnsNullOn404And500AndEmptyJson(): void
    {
        $http404 = new MockHttpClient(new MockResponse('Not Found', ['http_code' => 404]));
        $client404 = new AlteredCoreClient($http404, new TagAwareAdapter(new ArrayAdapter()), 'http://core');
        self::assertNull($client404->getCardByReferences('INVALID_CARD_404'));

        $http500 = new MockHttpClient(new MockResponse('<html>Internal Server Error</html>', ['http_code' => 500]));
        $client500 = new AlteredCoreClient($http500, new TagAwareAdapter(new ArrayAdapter()), 'http://core');
        self::assertNull($client500->getCardByReferences('INVALID_CARD_999'));

        $httpEmpty = new MockHttpClient(new MockResponse('{}', ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]));
        $clientEmpty = new AlteredCoreClient($httpEmpty, new TagAwareAdapter(new ArrayAdapter()), 'http://core');
        self::assertNull($clientEmpty->getCardByReferences('EMPTY_CARD'));
    }

    public function testGetCardsByReferencesChunksRequestsOver200References(): void
    {
        $chunkSizes = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$chunkSizes): MockResponse {
            self::assertSame('POST', $method);
            self::assertStringContainsString('/api/cards/batch', $url);
            $body = json_decode((string) ($options['body'] ?? ''), true);
            self::assertIsArray($body);
            $refs = $body['references'] ?? [];
            self::assertIsArray($refs);
            $chunkSizes[] = count($refs);

            $payload = array_map(
                static fn (string $ref): array => ['reference' => $ref, 'name' => 'Card '.$ref],
                $refs,
            );

            return FrontierFixtures::json($payload);
        });

        $client = new AlteredCoreClient($http, new TagAwareAdapter(new ArrayAdapter()), 'http://core');
        $references = array_map(static fn (int $i): string => sprintf('ALT_CORE_B_AX_%03d_C', $i), range(1, 250));
        // Include duplicates to verify they are deduplicated before chunking
        $withDuplicates = array_merge($references, ['ALT_CORE_B_AX_001_C', 'ALT_CORE_B_AX_250_C']);

        $cards = $client->getCardsByReferences($withDuplicates, 'en');

        self::assertSame([100, 100, 50], $chunkSizes);
        self::assertCount(250, $cards);
        self::assertSame('Card ALT_CORE_B_AX_001_C', $cards['ALT_CORE_B_AX_001_C']['name']);
        self::assertSame('Card ALT_CORE_B_AX_250_C', $cards['ALT_CORE_B_AX_250_C']['name']);

        // Second call must be served entirely from cache
        $cached = $client->getCardsByReferences($references, 'en');
        self::assertSame([100, 100, 50], $chunkSizes);
        self::assertCount(250, $cached);
    }
}
