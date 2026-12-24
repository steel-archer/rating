<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * A tournament downloaded from rating.chgk.info: structure, officials and results.
 */
final readonly class RatingTournamentDTO
{
    /**
     * @param list<int>                  $questionsPerTour
     * @param list<RatingPersonDTO>      $organizers
     * @param list<RatingPersonDTO>      $editors
     * @param list<RatingPersonDTO>      $gameJury
     * @param list<RatingPersonDTO>      $appealJury
     * @param list<RatingTeamResultDTO>  $teams
     */
    public function __construct(
        public int $id,
        public array $questionsPerTour,
        public ?float $trueDl,
        public array $organizers,
        public array $editors,
        public array $gameJury,
        public array $appealJury,
        public array $teams,
    ) {
    }

    /**
     * The same tournament with the teams of another record of rating.chgk.info added (a synchronous record and its
     * asynchronous twin hold different teams). Both records must have the same questions.
     */
    public function withTeamsOf(self $other): self
    {
        return new self(
            $this->id,
            $this->questionsPerTour,
            $this->trueDl,
            $this->organizers,
            $this->editors,
            $this->gameJury,
            $this->appealJury,
            [...$this->teams, ...$other->teams],
        );
    }

    public function questionsCount(): int
    {
        return array_sum($this->questionsPerTour);
    }
}
