<?php

declare(strict_types=1);

namespace App\Classic\Service;

use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Enum\AppealType;
use App\Classic\Enum\DisputeStatus;
use App\Classic\Repository\AppealRepository;
use App\Classic\Repository\TournamentSessionTeamAnswerRepository;
use App\Classic\Repository\TournamentSessionTeamRepository;
use App\Classic\Service\Cache\CacheInvalidator;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SessionResultUploadService
{
    private const string MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const int MAX_SIZE_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private TournamentSessionTeamRepository $sessionTeamRepository,
        private TournamentSessionTeamAnswerRepository $answerRepository,
        private AppealRepository $appealRepository,
        private EntityManagerInterface $em,
        private CacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * @throws LogicException
     */
    public function generateTemplate(TournamentSession $session): StreamedResponse
    {
        $questionsPerTourMap = $this->getTournamentStructure($session);
        $toursCount = count($questionsPerTourMap);
        $maxQuestionsPerTour = max($questionsPerTourMap);

        $sessionTeams = $this->sessionTeamRepository->findBySessionWithTeamAndTown($session);

        if ($sessionTeams === []) {
            throw new LogicException('results.error.no_teams');
        }

        // Pre-fill with existing unsubmitted answers
        $answerMap = $this->buildAnswerMap($sessionTeams);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Header row (row 2, row 1 is empty)
        $headerRow = 2;
        $sheet->setCellValue('A' . $headerRow, 'Team ID');
        $sheet->setCellValue('B' . $headerRow, 'Назва');
        $sheet->setCellValue('C' . $headerRow, 'Місто');
        $sheet->setCellValue('D' . $headerRow, 'Тур');
        for ($q = 1; $q <= $maxQuestionsPerTour; $q++) {
            $col = $this->questionColumn($q);
            $sheet->setCellValue($col . $headerRow, $q);
        }

        $currentRow = $headerRow + 1;
        $questionOffset = 0;
        for ($tour = 1; $tour <= $toursCount; $tour++) {
            $questionsInTour = $questionsPerTourMap[$tour - 1];
            foreach ($sessionTeams as $sessionTeam) {
                $team = $sessionTeam->getTeam();
                $teamId = $sessionTeam->getId();
                $sheet->setCellValue('A' . $currentRow, $teamId);
                $sheet->setCellValue('B' . $currentRow, $sessionTeam->getOneTimeName() ?? $team->getName());
                $sheet->setCellValue('C' . $currentRow, $team->getTown()->getName());
                $sheet->setCellValue('D' . $currentRow, $tour);

                for ($q = 1; $q <= $questionsInTour; $q++) {
                    $questionNumber = $questionOffset + $q;
                    $col = $this->questionColumn($q);
                    $value = $answerMap[$teamId][$questionNumber] ?? 0;
                    if (is_string($value)) {
                        // Otherwise a text like "1.50" or "=2+2" would become a number or a formula.
                        $sheet->setCellValueExplicit($col . $currentRow, $value, DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValue($col . $currentRow, $value);
                    }
                }

                $currentRow++;
            }
            $questionOffset += $questionsInTour;
            // Empty row between tours
            $currentRow++;
        }

        $playedAt = $session->getPlayedAt()?->format('d-M-Y') ?? 'no-date';
        $filename = "results-{$session->getId()}-$playedAt.xlsx";

        $writer = new Xlsx($spreadsheet);

        return new StreamedResponse(
            static function () use ($writer) {
                $writer->save('php://output');
            },
            200,
            [
                'Content-Type' => self::MIME_XLSX,
                'Content-Disposition' => "attachment; filename=\"$filename\"",
                'Cache-Control' => 'max-age=0',
            ],
        );
    }

    /**
     * @return list<string>
     *
     * @throws LogicException
     */
    public function uploadResults(TournamentSession $session, UploadedFile $file): array
    {
        $errors = $this->validateFile($file);
        if ($errors !== []) {
            return $errors;
        }

        return $this->em->wrapInTransaction(function () use ($session, $file): array {
            /*
             * Nothing may change between reading the answers and saving them: the jury may be removing a
             * question right now, or the same file may have been sent twice.
             */
            $this->em->refresh($session->getTournament(), LockMode::PESSIMISTIC_WRITE);

            return $this->importResults($session, $file);
        });
    }

    /**
     * @return list<string>
     *
     * @throws LogicException
     */
    private function importResults(TournamentSession $session, UploadedFile $file): array
    {
        $errors = [];
        $questionsPerTourMap = $this->getTournamentStructure($session);
        $toursCount = count($questionsPerTourMap);

        $sessionTeams = $this->sessionTeamRepository->findBySessionWithTeamAndAnswers($session);

        if ($sessionTeams === []) {
            throw new LogicException('results.error.no_teams');
        }

        $sessionTeamsById = [];
        $disputeTexts = [];
        foreach ($sessionTeams as $sessionTeam) {
            $sessionTeamsById[$sessionTeam->getId()] = $sessionTeam;
            foreach ($sessionTeam->getAnswers() as $answer) {
                $disputeTexts[$sessionTeam->getId()][$answer->getQuestionNumber()] = $this->trimmedDisputeText($answer);
            }
        }

        try {
            $spreadsheet = IOFactory::load($file->getPathname());
        } catch (Throwable) {
            return ['results.error.invalid_file_format'];
        }

        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        // Build offset map for tour => starting question number
        $tourOffsets = [0];
        for ($i = 1; $i < $toursCount; $i++) {
            $tourOffsets[$i] = $tourOffsets[$i - 1] + $questionsPerTourMap[$i - 1];
        }

        $parsedResults = [];

        for ($row = 3; $row <= $highestRow; $row++) {
            $teamIdCell = $sheet->getCell('A' . $row)->getValue();
            if ($teamIdCell === null || $teamIdCell === '') {
                continue;
            }

            $teamId = (int) $teamIdCell;
            if (!isset($sessionTeamsById[$teamId])) {
                $errors[] = "results.error.unknown_team:$teamId";
                continue;
            }

            $tourNumber = (int) $sheet->getCell('D' . $row)->getValue();
            if ($tourNumber < 1 || $tourNumber > $toursCount) {
                $errors[] = "results.error.invalid_tour:$tourNumber";
                continue;
            }

            $questionsInTour = $questionsPerTourMap[$tourNumber - 1];
            $offset = $tourOffsets[$tourNumber - 1];

            for ($q = 1; $q <= $questionsInTour; $q++) {
                $col = $this->questionColumn($q);
                $value = $sheet->getCell($col . $row)->getValue();

                if ($value === null || $value === '') {
                    $value = 0;
                }

                $stringValue = trim((string) $value);
                $questionNumber = $offset + $q;

                if ($stringValue === ($disputeTexts[$teamId][$questionNumber] ?? null)) {
                    // Comes first: the text of a disputed answer may itself be "0", "1" or another number.
                    $parsedResults[$teamId][$questionNumber] = [
                        'isCorrect' => false,
                        'disputeText' => $stringValue,
                    ];
                } elseif ($stringValue === '0' || $stringValue === '1') {
                    $parsedResults[$teamId][$questionNumber] = [
                        'isCorrect' => $stringValue === '1',
                        'disputeText' => null,
                    ];
                } elseif (ctype_digit($stringValue)) {
                    $errors[] = "results.error.invalid_value:$stringValue";
                } else {
                    $parsedResults[$teamId][$questionNumber] = [
                        'isCorrect' => false,
                        'disputeText' => $stringValue,
                    ];
                }
            }
        }

        // Validate all teams have results
        $totalQuestions = array_sum($questionsPerTourMap);
        foreach ($sessionTeamsById as $teamId => $sessionTeam) {
            if (!isset($parsedResults[$teamId])) {
                $teamName = $sessionTeam->getOneTimeName() ?? $sessionTeam->getTeam()->getName();
                $errors[] = "results.error.missing_team_results:$teamName";
            } elseif (count($parsedResults[$teamId]) !== $totalQuestions) {
                $teamName = $sessionTeam->getOneTimeName() ?? $sessionTeam->getTeam()->getName();
                $got = count($parsedResults[$teamId]);
                $errors[] = "results.error.incomplete_results:$teamName:$got:$totalQuestions";
            }
        }

        // Validate max one dispute per team per question (enforced by structure)
        // Validate dispute text length
        foreach ($parsedResults as $answers) {
            foreach ($answers as $answerData) {
                if ($answerData['disputeText'] !== null && mb_strlen($answerData['disputeText']) > 500) {
                    $errors[] = 'dispute.error.text_too_long';
                    break 2;
                }
            }
        }

        if ($errors === []) {
            $errors = $this->validateAppealedAnswers($sessionTeamsById, $parsedResults);
        }

        if ($errors !== []) {
            return $errors;
        }

        // Save results (not submitted yet)
        $removedQuestions = $session->getTournament()->getRemovedQuestions();
        foreach ($parsedResults as $teamId => $uploadedAnswers) {
            $this->saveTeamResults($sessionTeamsById[$teamId], $uploadedAnswers, $removedQuestions);
        }

        return [];
    }

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function submitResults(TournamentSession $session): void
    {
        $sessionTeams = $this->sessionTeamRepository->findBy(
            ['tournamentSession' => $session],
        );

        $sessionTeamIds = array_map(static fn($st) => $st->getId(), $sessionTeams);
        $answerCounts = $this->getAnswerCounts($sessionTeamIds);

        $hasUnsubmitted = array_any(
            $sessionTeams,
            static fn(TournamentSessionTeam $st) => !$st->isResultsSubmitted() && ($answerCounts[$st->getId()] ?? 0) > 0,
        );

        if (!$hasUnsubmitted) {
            throw new LogicException('results.error.nothing_to_submit');
        }

        foreach ($sessionTeams as $sessionTeam) {
            if (($answerCounts[$sessionTeam->getId()] ?? 0) === 0) {
                throw new LogicException('results.error.not_all_teams_have_results');
            }
            $sessionTeam->setResultsSubmitted(true);
        }

        $this->recalculateScores($sessionTeamIds);
        $this->submitCreatedDisputes($sessionTeamIds);
        $this->em->flush();
        $this->cacheInvalidator->invalidateTournamentWithParticipants($session->getTournament());
    }

    /**
     * @param list<int> $sessionTeamIds
     */
    private function submitCreatedDisputes(array $sessionTeamIds): void
    {
        $this->answerRepository->submitCreatedDisputes($sessionTeamIds);
    }

    /**
     * @param list<int> $sessionTeamIds
     * @return array<int, int> sessionTeamId => count
     */
    private function getAnswerCounts(array $sessionTeamIds): array
    {
        return $this->answerRepository->getAnswerCountsByTeamIds($sessionTeamIds);
    }

    /**
     * @param list<int> $sessionTeamIds
     */
    private function recalculateScores(array $sessionTeamIds): void
    {
        $scoreMap = $this->answerRepository->getScoresByTeamIds($sessionTeamIds);

        $sessionTeams = $this->sessionTeamRepository->findBy(['id' => $sessionTeamIds]);
        foreach ($sessionTeams as $sessionTeam) {
            $sessionTeam->setScore($scoreMap[$sessionTeam->getId()] ?? 0);
        }
    }

    /**
     * An appeal belongs to the answer it was filed on, so the upload must neither remove that answer nor
     * change the disputed text an appeal to accept it is about.
     *
     * @param array<int, TournamentSessionTeam> $sessionTeamsById
     * @param array<int, array<int, array{isCorrect: bool, disputeText: ?string}>> $parsedResults
     *
     * @return list<string>
     */
    private function validateAppealedAnswers(array $sessionTeamsById, array $parsedResults): array
    {
        $appeals = $this->appealRepository->findBySessionTeamIds(array_keys($sessionTeamsById));

        $errors = [];
        foreach ($appeals as $appeal) {
            $answer = $appeal->getTournamentSessionTeamAnswer();
            $sessionTeam = $answer->getTournamentSessionTeam();
            $questionNumber = $answer->getQuestionNumber();
            $uploaded = $parsedResults[$sessionTeam->getId()][$questionNumber] ?? null;

            $isAllowed = $uploaded !== null
                && ($appeal->getType() === AppealType::Remove || $this->keepsDispute($answer, $uploaded));

            if (!$isAllowed) {
                $teamName = $sessionTeam->getOneTimeName() ?? $sessionTeam->getTeam()->getName();
                $errors[] = "results.error.answer_has_appeal:$teamName:$questionNumber";
            }
        }

        return $errors;
    }

    /**
     * Updates the stored answers in place, so that the decisions of the jury and the appeals survive.
     *
     * @param array<int, array{isCorrect: bool, disputeText: ?string}> $uploadedAnswers
     * @param list<int> $removedQuestions
     */
    private function saveTeamResults(
        TournamentSessionTeam $sessionTeam,
        array $uploadedAnswers,
        array $removedQuestions,
    ): void {
        $sessionTeam->setResultsSubmitted(false);

        $existingAnswers = [];
        foreach ($sessionTeam->getAnswers()->toArray() as $answer) {
            if (isset($uploadedAnswers[$answer->getQuestionNumber()])) {
                $existingAnswers[$answer->getQuestionNumber()] = $answer;
            } else {
                // The tournament has got fewer questions since the previous upload.
                $sessionTeam->getAnswers()->removeElement($answer);
                $this->em->remove($answer);
            }
        }

        foreach ($uploadedAnswers as $questionNumber => $uploaded) {
            $answer = $existingAnswers[$questionNumber] ?? null;

            if ($answer === null) {
                $answer = new TournamentSessionTeamAnswer();
                $answer->setTournamentSessionTeam($sessionTeam);
                $answer->setQuestionNumber($questionNumber);
                $sessionTeam->getAnswers()->add($answer);
                $this->em->persist($answer);
            }

            if (!$this->keepsDispute($answer, $uploaded)) {
                $answer->setIsCorrect($uploaded['isCorrect']);
                $answer->setDisputeText($uploaded['disputeText']);
                $answer->setDisputeStatus($uploaded['disputeText'] === null ? null : DisputeStatus::Created);
                $answer->setDisputeComment(null);
            }

            if ($answer->isQuestionRemoved() || in_array($questionNumber, $removedQuestions, true)) {
                $answer->setIsQuestionRemoved(true);
                $answer->setIsCorrect(false);
            }
        }

        $sessionTeam->recalculateScore();
    }

    /**
     * Whether the uploaded value leaves the disputed answer, with the decision on it, as it is.
     *
     * A disputed answer can also be entered on the site on top of an uploaded "0", so the file of the
     * representative may still have "0" for it. Therefore "0" removes a disputed answer only until it is
     * submitted to the jury, the same as on the site.
     *
     * @param array{isCorrect: bool, disputeText: ?string} $uploaded
     */
    private function keepsDispute(TournamentSessionTeamAnswer $answer, array $uploaded): bool
    {
        if ($answer->getDisputeStatus() === null) {
            return false;
        }

        if ($uploaded['disputeText'] !== null) {
            return $uploaded['disputeText'] === $this->trimmedDisputeText($answer);
        }

        if ($uploaded['isCorrect']) {
            return $answer->isCorrect() || $answer->getDisputeStatus() === DisputeStatus::Accepted;
        }

        return $answer->getDisputeStatus() !== DisputeStatus::Created;
    }

    private function trimmedDisputeText(TournamentSessionTeamAnswer $answer): ?string
    {
        return $answer->getDisputeText() === null ? null : trim($answer->getDisputeText());
    }

    /**
     * @return list<string>
     */
    private function validateFile(UploadedFile $file): array
    {
        $errors = [];

        $mimeType = $file->getMimeType() ?? '';
        $extension = strtolower($file->getClientOriginalExtension());

        if ($extension !== 'xlsx' || $mimeType !== self::MIME_XLSX) {
            $errors[] = 'results.error.invalid_file_format';
        }

        if ($file->getSize() > self::MAX_SIZE_BYTES) {
            $errors[] = 'results.error.file_too_large';
        }

        return $errors;
    }

    /**
     * @param list<TournamentSessionTeam> $sessionTeams
     * @return array<int, array<int, int|string>> teamId => [questionNumber => 0|1|disputeText]
     */
    private function buildAnswerMap(array $sessionTeams): array
    {
        $ids = array_map(static fn($st) => $st->getId(), $sessionTeams);

        return $this->answerRepository->getAnswerMapByTeamIds($ids);
    }

    private function questionColumn(int $questionNumber): string
    {
        // Questions start at column E (5th column), so question 1 = E, 2 = F, etc.
        $colIndex = $questionNumber + 4; // 1-based: A=1, B=2, ..., E=5

        $result = '';
        while ($colIndex > 0) {
            $colIndex--;
            $result = chr(ord('A') + ($colIndex % 26)) . $result;
            $colIndex = intdiv($colIndex, 26);
        }

        return $result;
    }

    /**
     * @return list<int> questions per tour map
     *
     * @throws LogicException
     */
    private function getTournamentStructure(TournamentSession $session): array
    {
        $tournament = $session->getTournament();

        $questionsPerTourMap = $tournament->getQuestionsPerTourMap()
            ?? throw new LogicException('results.error.no_questions_per_tour');

        if ($questionsPerTourMap === []) {
            throw new LogicException('results.error.no_questions_per_tour');
        }

        if ($tournament->getToursCount() === null) {
            throw new LogicException('results.error.no_tours_count');
        }

        return $questionsPerTourMap;
    }
}
