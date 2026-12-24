<?php

declare(strict_types=1);

namespace App\Classic\DTO\Response\Player;

use DateTimeInterface;

final readonly class TournamentAppearanceDTO
{
    public function __construct(
        public int $tournamentId,
        public string $tournamentName,
        public string $tournamentFormat,
        public ?DateTimeInterface $playedAt,
        public int $teamId,
        public string $teamName,
        public string $teamTownName,
        public ?string $teamLocation,
        public ?int $score,
        public ?int $maxScore,
        public ?float $place,
        public bool $isLegionary,
        public ?string $oneTimeName = null,
        public bool $isOnline = false,
        public ?int $teamsCount = null,
    ) {
    }
}
