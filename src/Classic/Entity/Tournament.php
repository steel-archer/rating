<?php

declare(strict_types=1);

namespace App\Classic\Entity;

use App\Common\Entity\Player;
use App\Common\Entity\Season;
use App\Classic\Enum\TournamentFormat;
use App\Classic\Enum\TournamentOnlineMode;
use App\Classic\Enum\TournamentStatus;
use App\Classic\Repository\TournamentRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TournamentRepository::class)]
#[ORM\Table(name: 'classic_tournament')]
#[ORM\Index(name: 'IDX_tournament_season', columns: ['season_id'])]
#[ORM\Index(name: 'IDX_tournament_created_by', columns: ['created_by_id'])]
#[ORM\HasLifecycleCallbacks]
class Tournament
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 20, enumType: TournamentStatus::class)]
    private TournamentStatus $status = TournamentStatus::Draft;

    #[ORM\Column(length: 20, enumType: TournamentFormat::class)]
    private TournamentFormat $format = TournamentFormat::Distributed;

    #[ORM\Column(length: 20, enumType: TournamentOnlineMode::class)]
    private TournamentOnlineMode $onlineMode = TournamentOnlineMode::Mixed;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Player $createdBy = null;

    #[ORM\ManyToOne]
    private ?Season $season = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $endedAt = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $resultsHiddenUntil = null;

    #[ORM\Column(nullable: true)]
    private ?int $toursCount = null;

    /** @var list<int>|null */
    #[ORM\Column(nullable: true)]
    private ?array $questionsPerTourMap = null;

    /** @var list<int>|null numbers of the questions removed by accepted appeals */
    #[ORM\Column(nullable: true)]
    private ?array $removedQuestions = null;

    #[ORM\Column(nullable: true)]
    private ?float $difficulty = null;

    #[ORM\Column(nullable: true)]
    private ?float $trueDl = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $registrationDeadline = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $detailsHiddenUntil = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $submissionDeadline = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $appealDeadline = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $discussionLink = null;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getSeason(): ?Season
    {
        return $this->season;
    }

    public function setSeason(?Season $season): static
    {
        $this->season = $season;

        return $this;
    }

    public function getStartedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?DateTimeImmutable $startedAt): static
    {
        $this->startedAt = $startedAt;

        return $this;
    }

    public function getEndedAt(): ?DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function setEndedAt(?DateTimeImmutable $endedAt): static
    {
        $this->endedAt = $endedAt;

        return $this;
    }

    public function getResultsHiddenUntil(): ?DateTimeImmutable
    {
        return $this->resultsHiddenUntil;
    }

    public function setResultsHiddenUntil(?DateTimeImmutable $resultsHiddenUntil): static
    {
        $this->resultsHiddenUntil = $resultsHiddenUntil;

        return $this;
    }

    public function areResultsHidden(): bool
    {
        return $this->resultsHiddenUntil !== null
            && $this->resultsHiddenUntil > new DateTimeImmutable();
    }

    public function getRegistrationDeadline(): ?DateTimeImmutable
    {
        return $this->registrationDeadline;
    }

    public function setRegistrationDeadline(?DateTimeImmutable $registrationDeadline): static
    {
        $this->registrationDeadline = $registrationDeadline;

        return $this;
    }

    /**
     * Registration is closed until publication for every format.
     */
    public function isRegistrationOpen(): bool
    {
        if ($this->status !== TournamentStatus::Published) {
            return false;
        }

        if ($this->format === TournamentFormat::Centralized) {
            // A centralized tournament has no deadline until it is archived (see isFrozen()).
            return $this->registrationDeadline === null || $this->registrationDeadline > new DateTimeImmutable();
        }

        return $this->registrationDeadline !== null
            && $this->registrationDeadline > new DateTimeImmutable();
    }

    public function getDetailsHiddenUntil(): ?DateTimeImmutable
    {
        return $this->detailsHiddenUntil;
    }

    public function setDetailsHiddenUntil(?DateTimeImmutable $detailsHiddenUntil): static
    {
        $this->detailsHiddenUntil = $detailsHiddenUntil;

        return $this;
    }

    public function areDetailsHidden(): bool
    {
        return $this->detailsHiddenUntil !== null
            && $this->detailsHiddenUntil > new DateTimeImmutable();
    }

    public function getSubmissionDeadline(): ?DateTimeImmutable
    {
        return $this->submissionDeadline;
    }

    public function setSubmissionDeadline(?DateTimeImmutable $submissionDeadline): static
    {
        $this->submissionDeadline = $submissionDeadline;

        return $this;
    }

    /**
     * Submission is closed until publication for every format.
     */
    public function isSubmissionOpen(): bool
    {
        if ($this->status !== TournamentStatus::Published) {
            return false;
        }

        if ($this->format === TournamentFormat::Centralized) {
            return $this->submissionDeadline === null || $this->submissionDeadline > new DateTimeImmutable();
        }

        return $this->submissionDeadline !== null
            && $this->submissionDeadline > new DateTimeImmutable();
    }

    public function getAppealDeadline(): ?DateTimeImmutable
    {
        return $this->appealDeadline;
    }

    public function setAppealDeadline(?DateTimeImmutable $appealDeadline): static
    {
        $this->appealDeadline = $appealDeadline;

        return $this;
    }

    public function isAppealOpen(): bool
    {
        return $this->appealDeadline !== null
            && $this->appealDeadline > new DateTimeImmutable();
    }

    public function getDiscussionLink(): ?string
    {
        return $this->discussionLink;
    }

    public function setDiscussionLink(?string $discussionLink): static
    {
        $this->discussionLink = $discussionLink;

        return $this;
    }

    public function getToursCount(): ?int
    {
        return $this->toursCount;
    }

    public function setToursCount(?int $toursCount): static
    {
        $this->toursCount = $toursCount;

        return $this;
    }

    /**
     * @return list<int>|null
     */
    public function getQuestionsPerTourMap(): ?array
    {
        return $this->questionsPerTourMap;
    }

    /**
     * @param list<int>|null $questionsPerTourMap
     */
    public function setQuestionsPerTourMap(?array $questionsPerTourMap): static
    {
        $this->questionsPerTourMap = $questionsPerTourMap;

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getRemovedQuestions(): array
    {
        return $this->removedQuestions ?? [];
    }

    public function addRemovedQuestion(int $questionNumber): static
    {
        $questions = array_unique([...$this->getRemovedQuestions(), $questionNumber]);
        sort($questions);
        $this->removedQuestions = $questions;

        return $this;
    }

    /**
     * Returns the total number of questions across all tours.
     */
    public function getTotalQuestions(): ?int
    {
        if ($this->questionsPerTourMap === null) {
            return null;
        }

        return array_sum($this->questionsPerTourMap);
    }

    public function getMaxScore(): ?int
    {
        return $this->getTotalQuestions();
    }

    public function getDifficulty(): ?float
    {
        return $this->difficulty;
    }

    public function setDifficulty(?float $difficulty): static
    {
        $this->difficulty = $difficulty;

        return $this;
    }

    public function getTrueDl(): ?float
    {
        return $this->trueDl;
    }

    public function setTrueDl(?float $trueDl): static
    {
        $this->trueDl = $trueDl;

        return $this;
    }

    public function getStatus(): TournamentStatus
    {
        return $this->status;
    }

    public function setStatus(TournamentStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getFormat(): TournamentFormat
    {
        return $this->format;
    }

    public function setFormat(TournamentFormat $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function getOnlineMode(): TournamentOnlineMode
    {
        return $this->onlineMode;
    }

    public function setOnlineMode(TournamentOnlineMode $onlineMode): static
    {
        $this->onlineMode = $onlineMode;

        return $this;
    }

    public function getCreatedBy(): ?Player
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?Player $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * A tournament that is closed for editing: a distributed one once it has started, a
     * centralized one once its submission deadline (set when it is archived, for example
     * by the historical import) has passed. Only the discussion link can still be changed.
     */
    public function isFrozen(): bool
    {
        if ($this->format === TournamentFormat::Distributed) {
            return $this->isStarted();
        }

        return $this->status === TournamentStatus::Published
            && $this->submissionDeadline !== null
            && $this->submissionDeadline <= new DateTimeImmutable();
    }

    public function isStarted(): bool
    {
        return $this->status === TournamentStatus::Published
            && $this->startedAt !== null
            && $this->startedAt <= new DateTimeImmutable();
    }
}
