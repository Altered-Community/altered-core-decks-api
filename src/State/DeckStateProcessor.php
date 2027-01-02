<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Client\CardDataProviderFactory;
use App\Entity\Deck;
use App\Entity\DeckCard;
use App\Entity\User;
use App\Enum\DeckFormat;
use App\Repository\FrontierPoolRepository;
use App\Service\DeckLegalityChecker;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

class DeckStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly CardDataProviderFactory $cardDataProviderFactory,
        private readonly DeckLegalityChecker $legalityChecker,
        private readonly FrontierPoolRepository $frontierPoolRepository,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Deck
    {
        /** @var Deck $data */
        $isNew = !$data->getId();

        if ($isNew) {
            $currentUser = $this->security->getUser();
            if (!$currentUser instanceof User) {
                throw new \LogicException('POST /api/decks requires an authenticated user.');
            }
            $user = $this->em->getReference(User::class, $currentUser->getId());
            $data->setUser($user);
            $this->assertNoDuplicateCardReferences($data);
        } else {
            $data->setUpdatedAt(new \DateTimeImmutable());
            $this->assertSealedFormatIsImmutable($data);
            $this->mergeDeckCards($data);
        }

        $cardsData = $this->fetchCardsData($data);

        if (null !== $cardsData) {
            foreach ($data->getDeckCards() as $deckCard) {
                $cardInfo = $cardsData[$deckCard->getCardReference()] ?? null;
                if ($cardInfo) {
                    $deckCard->setName($cardInfo['name'] ?? null);
                }
            }
        }

        // Only Frontier decks carry a pool, even when legality can't be recomputed below.
        if (DeckFormat::Frontier !== $data->getFormat()) {
            $data->setFrontierPool(null);
        }

        // A failed card fetch keeps the previous legality (and the pool it was computed against).
        if ($data->getIsDraft() || null !== $cardsData) {
            $frontierPoolId = DeckFormat::Frontier === $data->getFormat()
                ? $this->frontierPoolRepository->findCurrent()?->getId()
                : null;
            $this->legalityChecker->check($data, $cardsData ?? [], $frontierPoolId);
        }

        $data->setStats($this->computeStats($data, $cardsData ?? []));

        $this->em->persist($data);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'uniq_deck_card')) {
                throw new UnprocessableEntityHttpException('Duplicate cardReference in deckCards.', $e);
            }

            $violations = new ConstraintViolationList([
                new ConstraintViolation(
                    'This deck already exists.',
                    'This deck already exists.',
                    [],
                    $data,
                    'alteredId',
                    $data->getAlteredId(),
                ),
            ]);

            throw new ValidationException($violations, 0, $e);
        }

        return $data;
    }

    /**
     * Fetches card data for all cards in the deck from altered-core.
     * Returns [] for empty decks, null when the API call fails.
     *
     * @return array<string, array>|null
     */
    private function fetchCardsData(Deck $deck): ?array
    {
        $references = array_map(
            fn (DeckCard $dc) => $dc->getCardReference(),
            $deck->getDeckCards()->toArray()
        );

        if (empty($references)) {
            return [];
        }

        $rawLocale = $this->requestStack->getCurrentRequest()?->query->all()['locale'] ?? null;
        $locale = is_string($rawLocale) && '' !== $rawLocale ? $rawLocale : 'fr';

        try {
            return $this->cardDataProviderFactory->getProvider()->getCardsByReferences($references, $locale);
        } catch (\Throwable $e) {
            $this->logger->error('CardDataProvider::getCardsByReferences failed', [
                'error' => $e->getMessage(),
                'references' => $references,
            ]);

            return null;
        }
    }

    /**
     * Computes deck stats from deckCards. Runs for draft and non-draft decks alike, so the
     * hero (and the faction derived from it downstream) is always available.
     * Rarity is parsed from the card reference (parts[5]: C, R1, R2, U).
     * Hero is detected from cardsData when available, null otherwise (e.g. card fetch failed).
     *
     * @param array<string, array> $cardsData
     */
    private function computeStats(Deck $deck, array $cardsData): array
    {
        $hero = null;
        $total = 0;
        $byRarity = ['C' => 0, 'R' => 0, 'U' => 0, 'E' => 0];

        foreach ($deck->getDeckCards() as $deckCard) {
            $ref = $deckCard->getCardReference();
            $qty = $deckCard->getQuantity();
            $cardData = $cardsData[$ref] ?? [];

            if ($cardData && $this->isHero($cardData)) {
                $hero = [
                    'reference' => $ref,
                    'name' => $cardData['name'] ?? null,
                    'imagePath' => $cardData['imagePath'] ?? null,
                ];
                continue;
            }

            $total += $qty;
            $rarity = $this->getRarityFromReference($ref);
            $byRarity[$rarity] += $qty;
        }

        return [
            'totalCards' => $total,
            'hero' => $hero,
            'byRarity' => $byRarity,
        ];
    }

    private function isHero(array $cardData): bool
    {
        $typeRef = $cardData['cardType']['reference'] ?? '';

        return false !== stripos($typeRef, 'HERO');
    }

    /**
     * Parses rarity from a card reference or CardGroup slug.
     *   Slug format    : AX-001-C, AX-020-R1, AX-021-R2, AX-001-U-185  → parts[2]
     *   Reference format: ALT_CORE_B_OR_17_R1_045                       → parts[5].
     */
    private function getRarityFromReference(string $ref): string
    {
        if (str_contains($ref, '-')) {
            $parts = explode('-', $ref);
            $rarity = strtoupper($parts[2] ?? 'C');
        } else {
            $parts = explode('_', $ref);
            $rarity = strtoupper($parts[5] ?? 'C');
        }

        return match ($rarity) {
            'U' => 'U',
            'R1', 'R2' => 'R',
            'E', 'EXALT' => 'E',
            default => 'C',
        };
    }

    /**
     * Sealed is permanent in both directions: altered-draft's pool-membership check keys
     * off this deck being sealed for as long as it lives, so switching it away would
     * silently dodge that check instead of ever failing it. Switching a deck INTO sealed
     * after the fact is blocked too — sealed decks are only ever created as sealed (by
     * altered-draft's own sync flow), so a later switch would masquerade as one without
     * ever having gone through pool binding.
     */
    private function assertNoDuplicateCardReferences(Deck $deck): void
    {
        $seen = [];
        foreach ($deck->getDeckCards() as $card) {
            $ref = $card->getCardReference();
            if (isset($seen[$ref])) {
                throw new UnprocessableEntityHttpException(sprintf('Duplicate cardReference "%s" in deckCards.', $ref));
            }
            $seen[$ref] = true;
        }
    }

    private function assertSealedFormatIsImmutable(Deck $deck): void
    {
        $originalFormat = $this->em->getUnitOfWork()->getOriginalEntityData($deck)['format'] ?? null;
        $newFormat = $deck->getFormat();

        if ($originalFormat !== $newFormat && (DeckFormat::Sealed === $originalFormat || DeckFormat::Sealed === $newFormat)) {
            throw new UnprocessableEntityHttpException('Cannot change the format of a sealed deck.');
        }
    }

    private function mergeDeckCards(Deck $deck): void
    {
        $incomingByRef = [];
        foreach ($deck->getDeckCards() as $card) {
            $incomingByRef[$card->getCardReference()] = $card;
        }

        $dbCards = $this->em->getRepository(DeckCard::class)->findBy(['deck' => $deck]);

        if (empty($incomingByRef) && !empty($dbCards)) {
            throw new UnprocessableEntityHttpException('deckCards cannot be empty. Send at least one card or omit the field.');
        }

        $deck->getDeckCards()->clear();
        foreach ($dbCards as $dbCard) {
            $ref = $dbCard->getCardReference();

            if (!isset($incomingByRef[$ref])) {
                $this->em->remove($dbCard);
                continue;
            }

            $incoming = $incomingByRef[$ref];
            $dbCard->setQuantity($incoming->getQuantity());
            $deck->getDeckCards()->add($dbCard);
            unset($incomingByRef[$ref]);
        }

        foreach ($incomingByRef as $incoming) {
            $incoming->setDeck($deck);
            $deck->getDeckCards()->add($incoming);
            $this->em->persist($incoming);
        }
    }
}
