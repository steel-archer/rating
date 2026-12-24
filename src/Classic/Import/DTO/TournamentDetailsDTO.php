<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use DateTimeImmutable;

/**
 * Description of one tournament from tournaments.yaml. People are written names, not yet resolved.
 */
final readonly class TournamentDetailsDTO
{
    /**
     * @param list<int>    $questionsPerTour
     * @param list<int>    $removedQuestions
     * @param list<string> $organizerNames
     * @param list<string> $editorNames
     * @param list<string> $gameJuryNames
     * @param list<string> $appealJuryNames
     */
    public function __construct(
        public string $name,
        public TournamentFormat $format,
        public TournamentOnlineMode $onlineMode,
        public array $questionsPerTour,
        public array $removedQuestions,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $endedAt,
        public string $hostName,
        public array $organizerNames,
        public array $editorNames,
        public array $gameJuryNames,
        public array $appealJuryNames,
        public ?string $discussionLink,
        public ?float $difficulty,
        public ?float $trueDl,
    ) {
    }
}
