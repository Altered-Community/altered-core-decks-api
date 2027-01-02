<?php

namespace App\Repository;

use App\Entity\Deck;
use App\Entity\User;
use App\Enum\DeckFormat;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

class DeckRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Deck::class);
    }

    public function countCreatedToday(): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->where('d.createdAt >= :today')
            ->setParameter('today', new \DateTimeImmutable('today midnight'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countCreatedSince(\DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->where('d.createdAt >= :since')
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countTotal(): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Returns a batch of decks with their deckCards eagerly loaded.
     * Uses a two-step query (IDs first, then JOIN FETCH) to avoid Doctrine
     * pagination issues with collection joins.
     *
     * @return Deck[]
     */
    public function findBatchWithCards(int $offset, int $limit): array
    {
        $ids = $this->createQueryBuilder('d')
            ->select('d.id')
            ->orderBy('d.id')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('d')
            ->leftJoin('d.deckCards', 'dc')
            ->addSelect('dc')
            ->where('d.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Non-draft Frontier decks whose legality was not computed against $frontierPoolId
     * (other pool, or none), with their deckCards, in id order after $afterId (keyset cursor).
     *
     * @return Deck[]
     */
    public function findFrontierDecksNotOnPool(string $frontierPoolId, ?Uuid $afterId, int $limit): array
    {
        $qb = $this->createFrontierDecksNotOnPoolQueryBuilder($frontierPoolId)
            ->select('d.id')
            ->orderBy('d.id')
            ->setMaxResults($limit);

        if (null !== $afterId) {
            $qb->andWhere('d.id > :afterId')->setParameter('afterId', $afterId, 'uuid');
        }

        $ids = $qb->getQuery()->getSingleColumnResult();

        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('d')
            ->leftJoin('d.deckCards', 'dc')
            ->addSelect('dc')
            ->where('d.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('d.id')
            ->getQuery()
            ->getResult();
    }

    public function countFrontierDecksNotOnPool(string $frontierPoolId): int
    {
        return (int) $this->createFrontierDecksNotOnPoolQueryBuilder($frontierPoolId)
            ->select('COUNT(d.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function createFrontierDecksNotOnPoolQueryBuilder(string $frontierPoolId): QueryBuilder
    {
        return $this->createQueryBuilder('d')
            ->where('d.format = :format')
            ->andWhere('d.isDraft = false')
            ->andWhere('(d.frontierPool IS NULL OR d.frontierPool <> :frontierPool)')
            ->setParameter('format', DeckFormat::Frontier)
            ->setParameter('frontierPool', $frontierPoolId);
    }

    /**
     * Runs a native SELECT over the deck table, hydrated into Deck entities.
     * $sqlTail is everything after "SELECT <cols> FROM deck d " — joins, WHERE, ORDER, LIMIT.
     *
     * @param array<string, mixed> $params
     *
     * @return Deck[]
     */
    private function fetchDecks(string $sqlTail, array $params): array
    {
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(Deck::class, 'd');

        $query = $this->getEntityManager()->createNativeQuery(
            "SELECT {$rsm->generateSelectClause(['d' => 'd'])} FROM deck d {$sqlTail}",
            $rsm,
        );

        foreach ($params as $key => $value) {
            $query->setParameter($key, $value);
        }

        return $query->getResult();
    }

    public function findPublic(int $page, int $itemsPerPage, ?string $hero = null, ?string $cardName = null, string $orderBy = 'created_at', ?string $faction = null, ?string $name = null, ?string $format = null, ?string $cardRef = null, string $orderDir = 'DESC'): array
    {
        $page = max(1, $page);
        $itemsPerPage = max(1, $itemsPerPage);
        if ($page - 1 > intdiv(\PHP_INT_MAX, $itemsPerPage)) {
            return [];
        }

        [$where, $params] = $this->buildPublicFilters($hero, $cardName, $faction, $name, $format, $cardRef);

        $allowedOrderBy = ['created_at', 'updated_at', 'name', 'upvote_count', 'view_count'];
        $col = in_array($orderBy, $allowedOrderBy, true) ? $orderBy : 'created_at';
        $dir = 'ASC' === strtoupper($orderDir) ? 'ASC' : 'DESC';

        $params['limit'] = $itemsPerPage;
        $params['offset'] = ($page - 1) * $itemsPerPage;

        return $this->fetchDecks(
            "WHERE {$where} ORDER BY d.{$col} {$dir} LIMIT :limit OFFSET :offset",
            $params,
        );
    }

    public function countPublic(?string $hero = null, ?string $cardName = null, ?string $faction = null, ?string $name = null, ?string $format = null, ?string $cardRef = null): int
    {
        [$where, $params] = $this->buildPublicFilters($hero, $cardName, $faction, $name, $format, $cardRef);

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT COUNT(d.id) FROM deck d WHERE {$where}",
            $params,
        );
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildPublicFilters(?string $hero, ?string $cardName, ?string $faction = null, ?string $name = null, ?string $format = null, ?string $cardRef = null): array
    {
        $where = 'd.is_public = true AND d.is_draft = false';
        $params = [];

        [$heroFactionWhere, $heroFactionParams] = $this->buildHeroFactionWhere($hero, $faction);
        $where .= $heroFactionWhere;
        $params += $heroFactionParams;

        if (null !== $cardName) {
            $where .= ' AND EXISTS (SELECT 1 FROM deck_card dc WHERE dc.deck_id = d.id AND dc.name ILIKE :cardName)';
            $params['cardName'] = '%'.$cardName.'%';
        }

        if (null !== $cardRef) {
            $where .= ' AND EXISTS (SELECT 1 FROM deck_card dc WHERE dc.deck_id = d.id AND dc.card_reference = :cardRef)';
            $params['cardRef'] = $cardRef;
        }

        if (null !== $name) {
            $where .= ' AND d.name LIKE :name';
            $params['name'] = '%'.$name.'%';
        }

        if (null !== $format) {
            $where .= ' AND d.format = :format';
            $params['format'] = $format;
        }

        return [$where, $params];
    }

    /**
     * SQL WHERE fragments (each prefixed with " AND ") matching a deck's stored hero
     * reference (jsonb) by faction and/or hero. Hero is normalised to faction_number
     * (reference parts 4+5) so the same hero across different sets or rarities all match
     * — identical semantics to the public listing so a hero picked from the shared hero
     * list filters "My Decks" and "Community" the same way.
     *
     * @return array{0: string, 1: array<string, mixed>} [whereFragment, params]
     */
    private function buildHeroFactionWhere(?string $hero, ?string $faction): array
    {
        $where = '';
        $params = [];

        if (null !== $hero) {
            $parts = explode('_', $hero);
            $heroKey = ($parts[3] ?? '').'_'.($parts[4] ?? '');
            $where .= " AND split_part(d.stats->'hero'->>'reference', '_', 4)"
                    ." || '_' || split_part(d.stats->'hero'->>'reference', '_', 5) = :heroKey";
            $params['heroKey'] = $heroKey;
        }

        if (null !== $faction) {
            $where .= " AND split_part(d.stats->'hero'->>'reference', '_', 4) = :faction";
            $params['faction'] = $faction;
        }

        return [$where, $params];
    }

    /**
     * All decks owned by $user, optionally narrowed by faction and/or hero.
     * Faction/hero use the same jsonb matching as the public listing (see
     * buildHeroFactionWhere). Ordering matches the client's default sort; the
     * client re-sorts on demand.
     *
     * @return Deck[]
     */
    public function findByUser(User $user, ?string $faction = null, ?string $hero = null): array
    {
        [$heroFactionWhere, $params] = $this->buildHeroFactionWhere($hero, $faction);
        $params['userId'] = (string) $user->getId();

        return $this->fetchDecks(
            "WHERE d.user_id = :userId{$heroFactionWhere} ORDER BY d.updated_at DESC",
            $params,
        );
    }

    public function findBgaDecks(?User $user, int $page, int $itemsPerPage, string $name, array $factions, string $hero, string $format, array $validFormats = []): array
    {
        return $this->queryBgaDecks($user, $page, $itemsPerPage, $name, $factions, $hero, $format, $validFormats, allowAllUsers: false);
    }

    public function countBgaDecks(?User $user, string $name, array $factions, string $hero, string $format, array $validFormats = []): int
    {
        return $this->queryCountBgaDecks($user, $name, $factions, $hero, $format, $validFormats, allowAllUsers: false);
    }

    /**
     * Admin-only listing of BGA-eligible decks across all users.
     *
     * @return Deck[]
     */
    public function findAllBgaDecks(int $page, int $itemsPerPage, string $name, array $factions, string $hero, string $format, array $validFormats = []): array
    {
        return $this->queryBgaDecks(null, $page, $itemsPerPage, $name, $factions, $hero, $format, $validFormats, allowAllUsers: true);
    }

    /**
     * Admin-only count of BGA-eligible decks across all users.
     */
    public function countAllBgaDecks(string $name, array $factions, string $hero, string $format, array $validFormats = []): int
    {
        return $this->queryCountBgaDecks(null, $name, $factions, $hero, $format, $validFormats, allowAllUsers: true);
    }

    /**
     * @return Deck[]
     */
    private function queryBgaDecks(?User $user, int $page, int $itemsPerPage, string $name, array $factions, string $hero, string $format, array $validFormats, bool $allowAllUsers): array
    {
        $page = max(1, $page);
        $itemsPerPage = max(1, $itemsPerPage);
        if ($page - 1 > intdiv(\PHP_INT_MAX, $itemsPerPage)) {
            return [];
        }

        [$conditions, $params] = $this->buildBgaConditions($user, $name, $factions, $hero, $format, $validFormats, $allowAllUsers);
        $where = 'WHERE '.implode(' AND ', $conditions);

        $params['limit'] = $itemsPerPage;
        $params['offset'] = ($page - 1) * $itemsPerPage;

        return $this->fetchDecks(
            "{$where} ORDER BY d.created_at DESC LIMIT :limit OFFSET :offset",
            $params,
        );
    }

    private function queryCountBgaDecks(?User $user, string $name, array $factions, string $hero, string $format, array $validFormats, bool $allowAllUsers): int
    {
        [$conditions, $params] = $this->buildBgaConditions($user, $name, $factions, $hero, $format, $validFormats, $allowAllUsers);
        $where = 'WHERE '.implode(' AND ', $conditions);

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM deck d {$where}",
            $params,
        );
    }

    private function buildBgaConditions(?User $user, string $name, array $factions, string $hero, string $format, array $validFormats = [], bool $allowAllUsers = false): array
    {
        if (null === $user && !$allowAllUsers) {
            return [['1 = 0'], []];
        }

        $conditions = ['d.legal = true'];
        $params = [];

        if (null !== $user) {
            $conditions[] = 'd.user_id = :userId';
            $params['userId'] = (string) $user->getId();
        }

        if ('' !== $name) {
            $conditions[] = 'd.name ILIKE :name';
            $params['name'] = '%'.$name.'%';
        }

        if ('' !== $hero) {
            $conditions[] = "d.stats->'hero'->>'reference' = :hero";
            $params['hero'] = $hero;
        }

        if ('' !== $format) {
            $conditions[] = 'd.format = :format';
            $params['format'] = $format;
        } elseif (!empty($validFormats)) {
            $inList = [];
            foreach ($validFormats as $i => $fmt) {
                $key = 'fmt'.$i;
                $inList[] = ':'.$key;
                $params[$key] = $fmt;
            }
            $conditions[] = 'd.format IN ('.implode(', ', $inList).')';
        }

        $cleanFactions = array_values(array_filter(
            $factions,
            static fn (mixed $faction): bool => is_string($faction) && '' !== $faction,
        ));
        if (!empty($cleanFactions)) {
            $inList = [];
            foreach ($cleanFactions as $i => $faction) {
                $key = 'faction'.$i;
                $inList[] = ':'.$key;
                $params[$key] = $faction;
            }
            $conditions[] = "split_part(d.stats->'hero'->>'reference', '_', 4) IN (".implode(', ', $inList).')';
        }

        return [$conditions, $params];
    }

    /**
     * @return array<int, array{reference: string, name: string|null, imagePath: string|null}>
     */
    public function findPublicHeroes(string $locale = 'fr'): array
    {
        // Group by faction+number (parts 4 and 5) to deduplicate heroes that share the
        // same identity across different sets (e.g. ALT_CORE_B_OR_03_C and ALT_BISE_B_OR_03_C)
        // or rarities. MIN() picks a stable canonical reference for the consumer.
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT
                MIN(d.stats->'hero'->>'reference') AS reference,
                MIN(d.stats->'hero'->>'name') AS name,
                MIN(d.stats->'hero'->>'imagePath') AS image_path
             FROM deck d
             WHERE d.is_public = true
               AND d.is_draft = false
               AND d.stats->'hero'->>'reference' IS NOT NULL
             GROUP BY
                split_part(d.stats->'hero'->>'reference', '_', 4),
                split_part(d.stats->'hero'->>'reference', '_', 5)
             ORDER BY
                split_part(d.stats->'hero'->>'reference', '_', 4),
                split_part(d.stats->'hero'->>'reference', '_', 5)",
        );

        return array_map(function (array $row) use ($locale): array {
            // name/imagePath may be a plain string or a JSON object (locale map).
            // ->> already strips JSON string quotes, so a plain string needs no decoding.
            $nameDecoded = isset($row['name']) ? json_decode($row['name'], true) : null;
            $imageDecoded = isset($row['image_path']) ? json_decode($row['image_path'], true) : null;

            return [
                'reference' => $row['reference'],
                'name' => is_array($nameDecoded)
                    ? ($nameDecoded[$locale] ?? $nameDecoded['fr'] ?? null)
                    : ($row['name'] ?? null),
                'imagePath' => is_array($imageDecoded)
                    ? ($imageDecoded[$locale] ?? $imageDecoded['fr'] ?? null)
                    : ($row['image_path'] ?? null),
            ];
        }, $rows);
    }

    public function findRecentAnonymized(int $limit = 30): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, name, format, is_public, is_draft, created_at, stats FROM deck ORDER BY created_at DESC LIMIT :limit',
            ['limit' => $limit],
        );
    }
}
