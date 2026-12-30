<?php

declare(strict_types=1);

namespace App\Common\Entity;

use App\Common\Enum\PlayerClaimField;
use App\Common\Repository\PlayerChangeRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One value of a player changed by an approved claim. The trail tells who changed what and when,
 * and keeps the previous value, so a wrong approval can be undone by hand.
 */
#[ORM\Entity(repositoryClass: PlayerChangeRepository::class)]
#[ORM\Table(name: 'common_player_change')]
#[ORM\Index(name: 'IDX_player_change_player', columns: ['player_id'])]
#[ORM\Index(name: 'IDX_player_change_claim', columns: ['claim_id'])]
#[ORM\Index(name: 'IDX_player_change_moderator', columns: ['moderator_id'])]
class PlayerChange
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Player $player;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?PlayerClaim $claim = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $moderator = null;

    #[ORM\Column(length: 20, enumType: PlayerClaimField::class)]
    private PlayerClaimField $field;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $oldValue = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $newValue = null;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPlayer(): Player
    {
        return $this->player;
    }

    public function setPlayer(Player $player): static
    {
        $this->player = $player;

        return $this;
    }

    public function getClaim(): ?PlayerClaim
    {
        return $this->claim;
    }

    public function setClaim(?PlayerClaim $claim): static
    {
        $this->claim = $claim;

        return $this;
    }

    public function getModerator(): ?User
    {
        return $this->moderator;
    }

    public function setModerator(?User $moderator): static
    {
        $this->moderator = $moderator;

        return $this;
    }

    public function getField(): PlayerClaimField
    {
        return $this->field;
    }

    public function setField(PlayerClaimField $field): static
    {
        $this->field = $field;

        return $this;
    }

    public function getOldValue(): ?string
    {
        return $this->oldValue;
    }

    public function setOldValue(?string $oldValue): static
    {
        $this->oldValue = $oldValue;

        return $this;
    }

    public function getNewValue(): ?string
    {
        return $this->newValue;
    }

    public function setNewValue(?string $newValue): static
    {
        $this->newValue = $newValue;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
