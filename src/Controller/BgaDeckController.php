<?php

namespace App\Controller;

use App\Client\CardDataProviderFactory;
use App\Entity\Deck;
use App\Entity\DeckCard;
use App\Entity\User;
use App\Enum\DeckFormat;
use App\Repository\DeckRepository;
use App\Security\KeycloakAuthenticator;
use App\Serializer\BgaDeckSerializer;
use App\Validator\Format\DeckFormatValidatorFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class BgaDeckController extends AbstractController
{
    private const BGA_VALID_FORMATS = ['standard', 'nuc', 'singleton_nuc', 'sandbox', 'test', 'frontier', 'sealed'];

    public function __construct(
        private readonly DeckRepository $deckRepository,
        private readonly Security $security,
        private readonly BgaDeckSerializer $bgaDeckSerializer,
        private readonly CardDataProviderFactory $cardDataProviderFactory,
        private readonly DeckFormatValidatorFactory $validatorFactory,
        private readonly string $bgaApiKey = '',
    ) {
    }

    #[Route('/api/bga/decks', name: 'api_bga_decks_collection', methods: ['GET'])]
    #[IsGranted(KeycloakAuthenticator::ROLE_SCOPE_READ_DECKS)]
    public function collection(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $itemsPerPage = min(100, max(1, (int) $request->query->get('itemsPerPage', 20)));
        $name = (string) $request->query->get('name', '');
        $hero = (string) $request->query->get('hero', '');
        // BGA sends faction.reference[] — PHP replaces dots with underscores when parsing query strings.
        // Read raw and keep only flat non-empty strings so scalar or nested-array params cannot 500.
        $rawFactions = $request->query->all()['faction_reference'] ?? null;
        $factions = [];
        if (is_array($rawFactions)) {
            foreach ($rawFactions as $faction) {
                if (is_string($faction) && '' !== $faction) {
                    $factions[] = $faction;
                }
            }
        } elseif (is_string($rawFactions) && '' !== $rawFactions) {
            $factions = [$rawFactions];
        }
        if ([] === $factions) {
            $factions = ['AX', 'BR', 'MU', 'LY', 'OR', 'YZ'];
        }
        $eventFormat = strtoupper((string) $request->query->get('eventFormat', ''));

        $format = match ($eventFormat) {
            'STANDARD' => 'standard',
            'NO_UNIQUE' => 'nuc',
            'SANDBOX' => 'sandbox',
            'SINGLETON' => 'singleton',
            'SINGLETON_NUC' => 'singleton_nuc',
            'TEST' => 'test',
            'FRONTIER' => 'frontier',
            'SEALED' => 'sealed',
            default => '',
        };

        $user = $this->security->getUser();
        $user = $user instanceof User ? $user : null;

        $decks = $this->deckRepository->findBgaDecks($user, $page, $itemsPerPage, $name, $factions, $hero, $format, self::BGA_VALID_FORMATS);
        $total = $this->deckRepository->countBgaDecks($user, $name, $factions, $hero, $format, self::BGA_VALID_FORMATS);

        $lastPage = max(1, (int) ceil($total / $itemsPerPage));

        $deckData = array_map(static function (Deck $deck): array {
            $heroRef = $deck->getStats()['hero']['reference'] ?? null;
            $faction = $heroRef ? (explode('_', $heroRef)[3] ?? null) : null;

            return [
                'alterator' => ['reference' => $heroRef],
                'faction' => ['reference' => $faction],
                'id' => (string) $deck->getId(),
                'name' => $deck->getName(),
                'cardQuantity' => $deck->getStats()['totalCards'] ?? 0,
                'format' => $deck->getFormat()?->value,
            ];
        }, $decks);

        return $this->json([
            'hydra:member' => $deckData,
            'hydra:totalItems' => $total,
            'hydra:view' => $this->buildHydraView($request, $page, $lastPage),
        ]);
    }

    private function buildHydraView(Request $request, int $page, int $lastPage): array
    {
        $params = $request->query->all();
        $buildUrl = static fn (int $p): string => '/api/bga/decks?'.http_build_query(array_merge($params, ['page' => $p]));

        $view = [
            '@id' => $buildUrl($page),
            '@type' => 'hydra:PartialCollectionView',
            'hydra:first' => $buildUrl(1),
            'hydra:last' => $buildUrl($lastPage),
        ];

        if ($page < $lastPage) {
            $view['hydra:next'] = $buildUrl($page + 1);
        }
        if ($page > 1) {
            $view['hydra:previous'] = $buildUrl($page - 1);
        }

        return $view;
    }

    #[Route(
        '/api/bga/decks/{id}',
        name: 'api_bga_decks_item',
        requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
        methods: ['GET'],
    )]
    public function item(Request $request, string $id): JsonResponse
    {
        $deck = $this->deckRepository->find($id);

        if (!$deck) {
            throw new NotFoundHttpException();
        }

        if (!$deck->getIsPublic() || $deck->getIsDraft()) {
            $this->assertCanReadPrivateDeck($request, $deck);
        }

        // The actual enforcement moment for tournament sealed decks (see altered-draft's
        // ROADMAP.md "Set 6 preview"): BGA fetches deck CONTENT here right before using
        // it in a real game, so this is where an out-of-pool deck must be rejected
        // outright — not just flagged.
        if (DeckFormat::Sealed === $deck->getFormat()) {
            $references = array_map(
                fn (DeckCard $dc) => $dc->getCardReference(),
                $deck->getDeckCards()->toArray()
            );
            $cardsData = $this->cardDataProviderFactory->getProvider()->getCardsByReferences($references);
            $errors = $this->validatorFactory->getValidator('sealed')->validate($deck, $cardsData);
            if (!empty($errors)) {
                throw new UnprocessableEntityHttpException(implode(' ', $errors));
            }
        }

        return $this->json($this->bgaDeckSerializer->normalizeItem($deck));
    }

    private function assertCanReadPrivateDeck(Request $request, Deck $deck): void
    {
        if ($this->hasValidBgaApiKey($request)) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new UnauthorizedHttpException('Bearer');
        }

        if (!$this->security->isGranted(KeycloakAuthenticator::ROLE_SCOPE_READ_DECKS)) {
            throw new AccessDeniedHttpException();
        }

        if ($deck->getUser()->getId()->toRfc4122() !== $user->getId()->toRfc4122()) {
            throw new AccessDeniedHttpException();
        }
    }

    private function hasValidBgaApiKey(Request $request): bool
    {
        if ('' === $this->bgaApiKey) {
            return false;
        }

        $presented = $request->headers->get('X-Api-Key');
        if (!is_string($presented) || '' === $presented) {
            return false;
        }

        return hash_equals($this->bgaApiKey, $presented);
    }

    #[Route(
        '/api/bga/cards/{reference}',
        name: 'api_bga_cards_item',
        requirements: ['reference' => '[A-Z0-9_]+'],
        methods: ['GET'],
    )]
    public function card(string $reference): JsonResponse
    {
        $card = $this->cardDataProviderFactory->getProvider()->getCardByReferences($reference);

        if (empty($card)) {
            throw new NotFoundHttpException();
        }

        return $this->json([
            'reference' => $card['reference'],
            'mainFaction' => ['reference' => $card['faction']['code']],
            'name' => $card['name'],
            'cardType' => ['reference' => $card['cardType']['reference']],
            'subTypes' => $card['cardSubTypes'],
            'illustrator' => ['nickName' => $card['artists'][0]['name'] ?? null],
            'elements' => [
                'MAIN_COST' => $card['mainCost'],
                'RECALL_COST' => $card['recallCost'],
                'FOREST_POWER' => $card['forestPower'],
                'MOUNTAIN_POWER' => $card['mountainPower'],
                'OCEAN_POWER' => $card['oceanPower'],
            ],
            'cardElements' => $this->bgaDeckSerializer->buildCardElements($card),
        ]);
    }
}
