<?php

namespace App\Entity;

use App\Repository\DeckCardRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: DeckCardRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_deck_card', fields: ['deck', 'cardReference'])]
class DeckCard
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Deck::class, inversedBy: 'deckCards')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Deck $deck;

    /**
     * Reference of the card in altered-core (e.g. ALT_CORE_B_OR_17_C).
     */
    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    #[Assert\Regex(
        pattern: '/^ALT_[A-Z0-9]+_[A-Z0-9]+_[A-Z]+_\d+_[A-Z0-9]+(_\d+)?$/D',
        message: 'Invalid card reference format. Expected format: ALT_CORE_B_AX_01_C',
    )]
    #[Groups(['deck:read:detail', 'deck:write'])]
    private string $cardReference;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['deck:read:detail'])]
    private ?string $name = null;

    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 100)]
    #[Groups(['deck:read:detail', 'deck:write'])]
    private int $quantity = 1;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeck(): Deck
    {
        return $this->deck;
    }

    public function setDeck(Deck $deck): self
    {
        $this->deck = $deck;

        return $this;
    }

    public function getCardReference(): string
    {
        return $this->cardReference;
    }

    public function setCardReference(string $cardReference): self
    {
        $this->cardReference = $cardReference;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): self
    {
        $this->quantity = $quantity;

        return $this;
    }
}
