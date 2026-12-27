<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Enum\DeckFormat;
use App\Repository\DeckRepository;
use App\State\DeckCollectionProvider;
use App\State\DeckItemProvider;
use App\State\DeckStateProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: DeckRepository::class)]
#[ORM\Index(name: 'idx_deck_user', fields: ['user'])]
#[ORM\Index(name: 'idx_deck_format', fields: ['format'])]
#[UniqueEntity(fields: ['alteredId'], ignoreNull: true, message: 'This deck already exists.')]
#[ApiResource(
    operations: [
        new GetCollection(
            paginationMaximumItemsPerPage: 1000,
            paginationClientItemsPerPage: true,
            normalizationContext: ['groups' => ['deck:read']],
            security: "is_granted('ROLE_SCOPE_READ_DECKS')",
            provider: DeckCollectionProvider::class,
        ),
        new Get(
            requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
            normalizationContext: ['groups' => ['deck:read', 'deck:read:detail']],
            provider: DeckItemProvider::class,
        ),
        new Post(
            normalizationContext: ['groups' => ['deck:read']],
            denormalizationContext: ['groups' => ['deck:write']],
            security: "is_granted('ROLE_SCOPE_WRITE_DECK')",
            processor: DeckStateProcessor::class,
        ),
        new Patch(
            requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
            normalizationContext: ['groups' => ['deck:read']],
            denormalizationContext: ['groups' => ['deck:write']],
            security: "is_granted('ROLE_SCOPE_WRITE_DECK') and object.getUser().getUserIdentifier() == user.getUserIdentifier()",
            provider: DeckItemProvider::class,
            processor: DeckStateProcessor::class,
        ),
        new Delete(
            requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
            security: "is_granted('ROLE_SCOPE_WRITE_DECK') and object.getUser().getUserIdentifier() == user.getUserIdentifier()",
            provider: DeckItemProvider::class,
        ),
    ],
    paginationItemsPerPage: 20,
)]
#[ApiFilter(SearchFilter::class, properties: [
    'format' => 'exact',
    'isPublic' => 'exact',
    'isDraft' => 'exact',
    'user' => 'exact',
    'alteredId' => 'exact',
    'name' => 'exact',
])]
#[ApiFilter(OrderFilter::class, properties: ['createdAt', 'updatedAt', 'name', 'viewCount', 'upvoteCount'])]
class Deck
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[Groups(['deck:read'])]
    private ?Uuid $id = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 150)]
    #[Assert\Regex(pattern: '/\x00/', match: false, message: 'Null bytes are not allowed.')]
    #[Groups(['deck:read', 'deck:write'])]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 5000)]
    #[Assert\Regex(pattern: '/\x00/', match: false, message: 'Null bytes are not allowed.')]
    #[Groups(['deck:read', 'deck:write'])]
    private ?string $description = null;

    #[ORM\Column(nullable: true, enumType: DeckFormat::class)]
    #[Groups(['deck:read', 'deck:write'])]
    private ?DeckFormat $format = null;

    #[ORM\Column]
    #[Groups(['deck:read', 'deck:write'])]
    private bool $isPublic = false;

    #[ORM\Column]
    #[Groups(['deck:read', 'deck:write'])]
    private bool $isDraft = false;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'decks')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['deck:read'])]
    private User $user;

    /** @var Collection<int, DeckCard> */
    #[ORM\OneToMany(targetEntity: DeckCard::class, mappedBy: 'deck', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Assert\Count(max: 250)]
    #[Assert\Valid]
    #[Groups(['deck:read:detail', 'deck:write'])]
    private Collection $deckCards;

    #[ORM\Column]
    #[Groups(['deck:read'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    #[Groups(['deck:read'])]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'json', nullable: true)]
    #[Groups(['deck:read', 'deck:read:detail'])]
    private ?array $stats = null;

    #[ORM\Column(type: 'json', nullable: true)]
    #[Groups(['deck:read'])]
    private ?array $formatErrors = null;

    #[ORM\Column(type: 'boolean')]
    #[Groups(['deck:read'])]
    private bool $legal = false;

    #[ORM\Column(type: 'json', nullable: true)]
    #[Groups(['deck:read'])]
    private ?array $legalityDetail = null;

    /**
     * Id of the FrontierPool that legal / legalityDetail were computed against. Always null
     * outside the Frontier format, for drafts, and for Frontier decks not yet validated
     * against a known pool. A value different from the current pool means the stored
     * legality is stale until app:frontier:sync-pool revalidates the deck.
     */
    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['deck:read'])]
    private ?string $frontierPool = null;

    #[ORM\Column(length: 255, nullable: true, unique: true)]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(pattern: '/\x00/', match: false, message: 'Null bytes are not allowed.')]
    #[Groups(['deck:read', 'deck:write'])]
    private ?string $alteredId = null;

    #[ORM\Column(options: ['default' => 0])]
    #[Groups(['deck:read'])]
    private int $viewCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    #[Groups(['deck:read'])]
    private int $upvoteCount = 0;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->deckCards = new ArrayCollection();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getFormat(): ?DeckFormat
    {
        return $this->format;
    }

    public function setFormat(?DeckFormat $format): self
    {
        $this->format = $format;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getIsPublic(): bool
    {
        return $this->isPublic;
    }

    public function setIsPublic(bool $isPublic): self
    {
        $this->isPublic = $isPublic;

        return $this;
    }

    public function getIsDraft(): bool
    {
        return $this->isDraft;
    }

    public function setIsDraft(bool $isDraft): self
    {
        $this->isDraft = $isDraft;

        return $this;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getDeckCards(): Collection
    {
        return $this->deckCards;
    }

    public function addDeckCard(DeckCard $card): self
    {
        if (!$this->deckCards->contains($card)) {
            $this->deckCards->add($card);
            $card->setDeck($this);
        }

        return $this;
    }

    public function removeDeckCard(DeckCard $card): self
    {
        $this->deckCards->removeElement($card);

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getStats(): ?array
    {
        return $this->stats;
    }

    public function setStats(?array $stats): self
    {
        $this->stats = $stats;

        return $this;
    }

    public function getFormatErrors(): ?array
    {
        return $this->formatErrors;
    }

    public function setFormatErrors(?array $formatErrors): self
    {
        $this->formatErrors = $formatErrors;

        return $this;
    }

    public function isLegal(): bool
    {
        return $this->legal;
    }

    public function setLegal(bool $legal): self
    {
        $this->legal = $legal;

        return $this;
    }

    public function getLegalityDetail(): ?array
    {
        return $this->legalityDetail;
    }

    public function setLegalityDetail(?array $legalityDetail): self
    {
        $this->legalityDetail = $legalityDetail;

        return $this;
    }

    public function getFrontierPool(): ?string
    {
        return $this->frontierPool;
    }

    public function setFrontierPool(?string $frontierPool): self
    {
        $this->frontierPool = $frontierPool;

        return $this;
    }

    public function getAlteredId(): ?string
    {
        return $this->alteredId;
    }

    public function setAlteredId(?string $alteredId): self
    {
        $this->alteredId = $alteredId;

        return $this;
    }

    public function getViewCount(): int
    {
        return $this->viewCount;
    }

    public function incrementViewCount(): self
    {
        ++$this->viewCount;

        return $this;
    }

    public function getUpvoteCount(): int
    {
        return $this->upvoteCount;
    }

    public function incrementUpvoteCount(): self
    {
        ++$this->upvoteCount;

        return $this;
    }

    public function decrementUpvoteCount(): self
    {
        $this->upvoteCount = max(0, $this->upvoteCount - 1);

        return $this;
    }
}
