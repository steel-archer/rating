<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Controller\My\SessionClaim\Results;

use App\Classic\Entity\Appeal;
use App\Classic\Entity\Tournament;
use App\Classic\Entity\TournamentSession;
use App\Classic\Entity\TournamentSessionTeam;
use App\Classic\Entity\TournamentSessionTeamAnswer;
use App\Classic\Enum\AppealType;
use App\Classic\Enum\DisputeStatus;
use App\Classic\Service\SessionResultUploadService;
use App\Tests\FixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ResultsUploadControllerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FIXTURES = [
        'Entity/base.yaml',
        'Entity/results.yaml',
    ];

    private const array REUPLOAD_FIXTURES = [
        'Entity/base.yaml',
        'Entity/results_reupload.yaml',
    ];

    private const array REUPLOAD_APPEAL_FIXTURES = [
        ...self::REUPLOAD_FIXTURES,
        'Entity/results_reupload_appeals.yaml',
    ];

    /**
     * @param list<string> $fixtures
     */
    #[DataProvider('dataProvider')]
    public function testUpload(
        array $fixtures,
        ?string $loginAs,
        callable $uri,
        callable $file,
        int $expectedStatus,
        callable $afterCallback,
    ): void {
        $client = static::createClient();
        $objects = self::loadFixtures($fixtures);

        if ($loginAs !== null) {
            $client->loginUser($objects[$loginAs]);
        }

        $uploadedFile = $file($objects);

        $client->request(
            'POST',
            $uri($objects),
            [],
            $uploadedFile !== null ? ['file' => $uploadedFile] : [],
        );

        static::assertResponseStatusCodeSame($expectedStatus);
        $afterCallback($client, $objects);
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function dataProvider(): iterable
    {
        yield 'upload valid file' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildValidXlsx($objects),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($body['success']);
            },
        ];

        yield 'upload with dispute values creates disputes' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithDisputeValues($objects),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($body['success']);
            },
        ];

        yield 'upload with missing team' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithOneTeam($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
                static::assertStringContainsString('results.error.missing_team_results', $body['errors'][0]);
            },
        ];

        yield 'upload with numeric garbage value' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithInvalidValue($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
                static::assertStringContainsString('results.error.invalid_value:2', $body['errors'][0]);
            },
        ];

        yield 'upload with unknown team id' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithUnknownTeam($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
                static::assertStringContainsString('results.error.unknown_team', $body['errors'][0]);
            },
        ];

        yield 'upload with invalid tour number' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithInvalidTour($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
                static::assertStringContainsString('results.error.invalid_tour', $body['errors'][0]);
            },
        ];

        yield 'upload invalid file format' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildInvalidFormatFile(),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('results.error.invalid_file_format', $body['errors']);
            },
        ];

        yield 'upload no file' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => null,
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('results.error.no_file', $body['errors']);
            },
        ];

        yield 'reupload overwrites previous results' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildValidXlsx($objects),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                // Upload again with different data
                $file = self::buildAlternativeValidXlsx($objects);
                $uri = '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload';
                $client->request('POST', $uri, [], ['file' => $file]);
                static::assertResponseStatusCodeSame(200);

                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertTrue($body['success']);
            },
        ];

        yield 'access denied for non-owner' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_other',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildValidXlsx($objects),
            'expectedStatus' => 403,
            'afterCallback' => static function () {
            },
        ];

        yield 'redirect for anonymous' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => null,
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildValidXlsx($objects),
            'expectedStatus' => 302,
            'afterCallback' => static function () {
            },
        ];

        yield 'upload fails when session has no teams' => [
            'fixtures' => ['Entity/base.yaml', 'Entity/results_empty.yaml'],
            'loginAs' => 'user_results_empty_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results_empty']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildMinimalXlsx(),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('results.error.no_teams', $body['errors']);
            },
        ];

        yield 'upload corrupt xlsx file' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildCorruptXlsx(),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('results.error.invalid_file_format', $body['errors']);
            },
        ];

        yield 'upload file too large' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildOversizedFile(),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
            },
        ];

        yield 'upload with dispute text exceeding 500 chars' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithLongDispute($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertContains('dispute.error.text_too_long', $body['errors']);
            },
        ];

        yield 'upload with incomplete results for team' => [
            'fixtures' => self::FIXTURES,
            'loginAs' => 'user_results_rep',
            'uri' => static fn(array $objects) => '/my/session-claims/' . $objects['session_results']->getId() . '/results/upload',
            'file' => static fn(array $objects) => self::buildXlsxWithIncompleteResults($objects),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertNotEmpty($body['errors']);
                static::assertStringContainsString('results.error.incomplete_results', $body['errors'][0]);
            },
        ];

        yield 'uploaded answers to a removed question give no point' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                foreach (self::findReuploadedTeam($objects)->getAnswers() as $answer) {
                    self::getEntityManager()->remove($answer);
                }
                self::getEntityManager()->find(Tournament::class, $objects['tournament_reupload']->getId())
                    ->addRemovedQuestion(1)
                    ->addRemovedQuestion(5)
                    ->addRemovedQuestion(7);
                self::getEntityManager()->flush();

                return self::buildReuploadXlsx($objects, [2 => 1, 7 => 0]);
            },
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                $sessionTeam = self::findReuploadedTeam($objects);
                $removed = [];
                $correct = [];
                foreach ($sessionTeam->getAnswers() as $answer) {
                    if ($answer->isQuestionRemoved()) {
                        $removed[] = $answer->getQuestionNumber();
                    }
                    if ($answer->isCorrect()) {
                        $correct[] = $answer->getQuestionNumber();
                    }
                }
                sort($removed);

                static::assertCount(12, $sessionTeam->getAnswers());
                static::assertSame([1, 5, 7], $removed);
                static::assertSame([2], $correct);
                static::assertSame(1, $sessionTeam->getScore());
            },
        ];

        yield 'reupload gives no point for a question removed before' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                // An accepted disputed answer and a plain one, both without a point since the removal.
                foreach ([2, 8] as $question) {
                    $objects['answer_reupload_' . $question]->setIsQuestionRemoved(true)->setIsCorrect(false);
                }
                self::getEntityManager()->flush();

                return self::buildReuploadXlsx($objects, [2 => 1, 8 => 1]);
            },
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
                static::assertSame(2, self::findReuploadedTeam($objects)->getScore());
            },
        ];

        yield 'reuploading the untouched template changes no answer' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::downloadTemplate($objects),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
                static::assertSame(3, self::findReuploadedTeam($objects)->getScore());
            },
        ];

        yield 'reuploading the untouched template changes no answer with an appeal' => [
            'fixtures' => self::REUPLOAD_APPEAL_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::downloadTemplate($objects),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
                static::assertSame(3, self::findReuploadedTeam($objects)->getScore());
                static::assertSame(2, self::countAppeals());
            },
        ];

        yield 'reuploading the untouched template keeps texts that look like a number or a formula' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                self::rejectDisputes($objects, [
                    7 => '1',
                    8 => '0',
                    9 => '1812',
                    10 => '1.50',
                    11 => ' відповідь із пробілами ',
                    12 => '=2+2',
                ]);

                return self::downloadTemplate($objects);
            },
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
            },
        ];

        yield 'reupload keeps the decision when the file still has 0 for a disputed answer' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [2 => 0, 3 => 0, 4 => 0, 6 => 0]),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
                static::assertSame(3, self::findReuploadedTeam($objects)->getScore());
            },
        ];

        yield 'reupload keeps the decision when the file has 1 for a credited answer' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [2 => 1, 6 => 1]),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
            },
        ];

        yield 'reupload removes a disputed answer that has not been submitted' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [5 => 0]),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, [5 => [false, null, null, null]]);
            },
        ];

        yield 'reupload with another text sends the answer to the jury again' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [2 => 'інша відповідь', 3 => 'ще інша']),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, [
                    2 => [false, 'інша відповідь', DisputeStatus::Created, null],
                    3 => [false, 'ще інша', DisputeStatus::Created, null],
                ]);
                static::assertSame(2, self::findReuploadedTeam($objects)->getScore());
            },
        ];

        yield 'reupload changes the answers without a decision' => [
            'fixtures' => self::REUPLOAD_APPEAL_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [1 => 0, 3 => 1, 4 => 1, 7 => 1]),
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, [
                    1 => [false, null, null, null],
                    3 => [true, null, null, null],
                    4 => [true, null, null, null],
                    7 => [true, null, null, null],
                ]);
                $sessionTeam = self::findReuploadedTeam($objects);
                static::assertSame(5, $sessionTeam->getScore());
                static::assertFalse($sessionTeam->isResultsSubmitted());
                static::assertSame(2, self::countAppeals());
            },
        ];

        yield 'reupload cannot change an answer with an appeal to accept it' => [
            'fixtures' => self::REUPLOAD_APPEAL_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static fn(array $objects) => self::buildReuploadXlsx($objects, [1 => 0, 6 => 'інша відповідь']),
            'expectedStatus' => 422,
            'afterCallback' => static function ($client, array $objects) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame(
                    ['results.error.answer_has_appeal:' . $objects['team_alpha']->getName() . ':6'],
                    $body['errors'],
                );
                self::assertReuploadedAnswers($objects, []);
            },
        ];

        yield 'reupload cannot credit a rejected answer while an appeal to accept it is pending' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                self::appealRejectedAnswer($objects);

                return self::buildReuploadXlsx($objects, [3 => 1]);
            },
            'expectedStatus' => 422,
            'afterCallback' => static function ($client, array $objects) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame(
                    ['results.error.answer_has_appeal:' . $objects['team_alpha']->getName() . ':3'],
                    $body['errors'],
                );
                self::assertReuploadedAnswers($objects, []);
            },
        ];

        yield 'reupload keeps a rejected answer with a pending appeal when the file still has 0 for it' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                self::appealRejectedAnswer($objects);

                return self::buildReuploadXlsx($objects, [3 => 0]);
            },
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, []);
                static::assertSame(1, self::countAppeals());
            },
        ];

        yield 'reupload removes the answers beyond a shortened structure' => [
            'fixtures' => self::REUPLOAD_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                self::setQuestionsPerTour($objects, [6, 5]);

                return self::buildReuploadXlsx($objects, []);
            },
            'expectedStatus' => 200,
            'afterCallback' => static function ($client, array $objects) {
                self::assertReuploadedAnswers($objects, [12 => null]);
            },
        ];

        yield 'reupload cannot remove an answer with an appeal' => [
            'fixtures' => self::REUPLOAD_APPEAL_FIXTURES,
            'loginAs' => 'user_reupload_rep',
            'uri' => self::reuploadUri(...),
            'file' => static function (array $objects) {
                self::setQuestionsPerTour($objects, [3, 3]);

                return self::buildReuploadXlsx($objects, []);
            },
            'expectedStatus' => 422,
            'afterCallback' => static function ($client, array $objects) {
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                static::assertSame(
                    ['results.error.answer_has_appeal:' . $objects['team_alpha']->getName() . ':7'],
                    $body['errors'],
                );
                self::assertReuploadedAnswers($objects, []);
            },
        ];
    }

    /**
     * @param array<string, object> $objects
     */
    private static function reuploadUri(array $objects): string
    {
        return '/my/session-claims/' . $objects['session_reupload']->getId() . '/results/upload';
    }

    /**
     * @param array<string, object> $objects
     */
    private static function appealRejectedAnswer(array $objects): void
    {
        $appeal = new Appeal();
        $appeal->setTournamentSessionTeamAnswer($objects['answer_reupload_3']);
        $appeal->setType(AppealType::Accept);
        $appeal->setText('Наша відповідь правильна');

        self::getEntityManager()->persist($appeal);
        self::getEntityManager()->flush();
    }

    /**
     * @param array<string, object> $objects
     */
    private static function downloadTemplate(array $objects): UploadedFile
    {
        $session = self::getEntityManager()->find(TournamentSession::class, $objects['session_reupload']->getId());
        $response = self::getContainer()->get(SessionResultUploadService::class)->generateTemplate($session);

        ob_start();
        $response->sendContent();
        $tempFile = tempnam(sys_get_temp_dir(), 'test_results_') . '.xlsx';
        file_put_contents($tempFile, ob_get_clean());
        // Detach the fixtures: they keep the values from before the upload.
        self::getEntityManager()->clear();

        return new UploadedFile(
            $tempFile,
            'results.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    /**
     * The file repeats what is stored, except for the given questions.
     *
     * @param array<string, object> $objects
     * @param array<int, int|string> $changes question number => value of the cell
     */
    private static function buildReuploadXlsx(array $objects, array $changes): UploadedFile
    {
        $questionsPerTourMap = $objects['tournament_reupload']->getQuestionsPerTourMap();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);

        $question = 1;
        foreach ($questionsPerTourMap as $tourIndex => $questionsInTour) {
            $values = [];
            for ($i = 0; $i < $questionsInTour; $i++) {
                /** @var TournamentSessionTeamAnswer $answer */
                $answer = $objects['answer_reupload_' . $question];
                $values[] = $changes[$question] ?? $answer->getDisputeText() ?? (int) $answer->isCorrect();
                $question++;
            }
            self::fillTeamRow($sheet, 3 + $tourIndex, $objects['session_team_reupload']->getId(), $tourIndex + 1, $values);
        }

        // Detach the fixtures: they keep the values from before the upload.
        self::getEntityManager()->clear();

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     * @param list<int> $questionsPerTourMap
     */
    private static function setQuestionsPerTour(array $objects, array $questionsPerTourMap): void
    {
        $objects['tournament_reupload']->setQuestionsPerTourMap($questionsPerTourMap);
        self::getEntityManager()->flush();
    }

    /**
     * @param array<string, object> $objects
     * @param array<int, string> $texts question number => text of the disputed answer
     */
    private static function rejectDisputes(array $objects, array $texts): void
    {
        foreach ($texts as $question => $text) {
            /** @var TournamentSessionTeamAnswer $answer */
            $answer = $objects['answer_reupload_' . $question];
            $answer->setDisputeText($text);
            $answer->setDisputeStatus(DisputeStatus::Rejected);
            $answer->setDisputeComment('не зараховано');
        }
        self::getEntityManager()->flush();
    }

    /**
     * Every answer keeps its row and its content, except for the given questions.
     *
     * @param array<string, object> $objects
     * @param array<int, array{bool, ?string, ?DisputeStatus, ?string}|null> $changes
     *        question number => [isCorrect, disputeText, disputeStatus, disputeComment], null for a removed answer
     */
    private static function assertReuploadedAnswers(array $objects, array $changes): void
    {
        $expected = [];
        for ($question = 1; $question <= 12; $question++) {
            /** @var TournamentSessionTeamAnswer $answer */
            $answer = $objects['answer_reupload_' . $question];
            if (array_key_exists($question, $changes) && $changes[$question] === null) {
                continue;
            }
            $expected[$question] = [$answer->getId(), ...($changes[$question] ?? self::describeAnswer($answer))];
        }

        $actual = [];
        foreach (self::findReuploadedTeam($objects)->getAnswers() as $answer) {
            $actual[$answer->getQuestionNumber()] = [$answer->getId(), ...self::describeAnswer($answer)];
        }
        ksort($actual);

        static::assertSame($expected, $actual);
    }

    /**
     * @return array{bool, ?string, ?DisputeStatus, ?string}
     */
    private static function describeAnswer(TournamentSessionTeamAnswer $answer): array
    {
        return [
            $answer->isCorrect(),
            $answer->getDisputeText(),
            $answer->getDisputeStatus(),
            $answer->getDisputeComment(),
        ];
    }

    /**
     * @param array<string, object> $objects
     */
    private static function findReuploadedTeam(array $objects): TournamentSessionTeam
    {
        self::getEntityManager()->clear();

        return self::getEntityManager()->find(TournamentSessionTeam::class, $objects['session_team_reupload']->getId());
    }

    private static function countAppeals(): int
    {
        return self::getEntityManager()->getRepository(Appeal::class)->count([]);
    }

    private static function getEntityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildValidXlsx(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 0, 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithDisputeValues(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 'спірна відповідь', 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithInvalidValue(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, '2', 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithOneTeam(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 0, 1]);
        self::fillTeamRow($sheet, 5, $teamAlpha->getId(), 2, [1, 1, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithInvalidTour(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 0, 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 99, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildAlternativeValidXlsx(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [0, 0, 0]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [1, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [0, 0, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 1, 1]);

        return self::toUploadedFile($spreadsheet);
    }

    private static function buildInvalidFormatFile(): UploadedFile
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test_results_') . '.txt';
        file_put_contents($tempFile, 'not a spreadsheet');

        return new UploadedFile($tempFile, 'results.txt', 'text/plain', null, true);
    }

    private static function buildMinimalXlsx(): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, 1, 1, [1, 0, 1]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithUnknownTeam(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 0, 1]);
        self::fillTeamRow($sheet, 4, 999999, 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, 999999, 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    private static function writeHeader(Worksheet $sheet): void
    {
        $sheet->setCellValue('A2', 'Team ID');
        $sheet->setCellValue('B2', 'Назва');
        $sheet->setCellValue('C2', 'Місто');
        $sheet->setCellValue('D2', 'Тур');
        $sheet->setCellValue('E2', 1);
        $sheet->setCellValue('F2', 2);
        $sheet->setCellValue('G2', 3);
    }

    /**
     * @param list<int|string> $answers
     */
    private static function fillTeamRow(Worksheet $sheet, int $row, int $teamId, int $tour, array $answers): void
    {
        $sheet->setCellValue('A' . $row, $teamId);
        $sheet->setCellValue('B' . $row, 'Team');
        $sheet->setCellValue('C' . $row, 'Town');
        $sheet->setCellValue('D' . $row, $tour);

        foreach ($answers as $index => $value) {
            $sheet->setCellValue(chr(ord('E') + $index) . $row, $value);
        }
    }

    private static function toUploadedFile(Spreadsheet $spreadsheet): UploadedFile
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test_results_') . '.xlsx';
        (new Xlsx($spreadsheet))->save($tempFile);

        return new UploadedFile(
            $tempFile,
            'results.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    private static function buildCorruptXlsx(): UploadedFile
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test_results_') . '.xlsx';
        file_put_contents($tempFile, 'PK corrupt xlsx content that is not a valid zip');

        return new UploadedFile(
            $tempFile,
            'results.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    private static function buildOversizedFile(): UploadedFile
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test_results_') . '.xlsx';
        // Create a file just over 5MB
        $handle = fopen($tempFile, 'w');
        fseek($handle, 5 * 1024 * 1024 + 1);
        fwrite($handle, "\0");
        fclose($handle);

        return new UploadedFile(
            $tempFile,
            'results.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithLongDispute(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $longText = str_repeat('а', 501);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, $longText, 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamAlpha->getId(), 2, [1, 1, 0]);
        self::fillTeamRow($sheet, 7, $teamBeta->getId(), 2, [1, 0, 0]);

        return self::toUploadedFile($spreadsheet);
    }

    /**
     * @param array<string, object> $objects
     */
    private static function buildXlsxWithIncompleteResults(array $objects): UploadedFile
    {
        /** @var TournamentSessionTeam $teamAlpha */
        $teamAlpha = $objects['session_team_alpha_results'];
        /** @var TournamentSessionTeam $teamBeta */
        $teamBeta = $objects['session_team_beta_results'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        self::writeHeader($sheet);
        // Only tour 1 for alpha, missing tour 2
        self::fillTeamRow($sheet, 3, $teamAlpha->getId(), 1, [1, 0, 1]);
        self::fillTeamRow($sheet, 4, $teamBeta->getId(), 1, [0, 1, 1]);
        self::fillTeamRow($sheet, 6, $teamBeta->getId(), 2, [1, 0, 0]);
        // Alpha is missing tour 2

        return self::toUploadedFile($spreadsheet);
    }
}
