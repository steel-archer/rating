<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Command;

use App\Classic\Command\ImportFetchRatingCommand;
use App\Classic\Import\RatingApi\RatingApiClient;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ImportFetchRatingCommandTest extends TestCase
{
    private string $directory;

    /**
     * @throws RandomException
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/rating-fetch-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /**
     * @param list<string> $ids
     * @param callable(string, string): ResponseInterface $responder receives method and URL
     * @param list<string> $expectedRequests path + query of every request, in order
     */
    #[DataProvider('dataProvider')]
    public function testFetch(
        array $ids,
        callable $responder,
        int $expectedStatus,
        array $expectedRequests,
        callable $afterCallback,
    ): void {
        $requests = [];
        $httpClient = new MockHttpClient(
            static function (string $method, string $url) use ($responder, &$requests): ResponseInterface {
                $parts = parse_url($url);
                $requests[] = $method . ' ' . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');

                return $responder($method, $url);
            },
        );
        $command = new ImportFetchRatingCommand(new RatingApiClient($httpClient), $this->directory);
        $tester = new CommandTester($command);

        $tester->execute(['tournament-ids' => $ids, '--directory' => $this->directory]);

        self::assertSame($expectedStatus, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($expectedRequests, $requests);
        $afterCallback($tester, $this->directory);
    }

    /**
     * @return iterable<string, array{
     *     ids: list<string>,
     *     responder: callable,
     *     expectedStatus: int,
     *     expectedRequests: list<string>,
     *     afterCallback: callable,
     * }>
     */
    public static function dataProvider(): iterable
    {
        yield 'downloads metadata and results of one tournament' => [
            'ids' => ['13097'],
            'responder' => static fn(string $method, string $url): ResponseInterface => self::jsonResponse(
                str_contains($url, '/results')
                    ? [['team' => ['id' => 1, 'name' => 'Мінус один'], 'mask' => '0101']]
                    : ['id' => 13097, 'name' => 'Толстолобик-2'],
            ),
            'expectedStatus' => Command::SUCCESS,
            'expectedRequests' => [
                'GET /tournaments/13097',
                'GET /tournaments/13097/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
            ],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                self::assertSame(
                    ['id' => 13097, 'name' => 'Толстолобик-2'],
                    self::readJson($directory . '/13097.tournament.json'),
                );
                self::assertSame(
                    [['team' => ['id' => 1, 'name' => 'Мінус один'], 'mask' => '0101']],
                    self::readJson($directory . '/13097.results.json'),
                );
                self::assertStringContainsString('13097: Толстолобик-2 (1 teams)', $tester->getDisplay());
            },
        ];

        yield 'merges results from several pages' => [
            'ids' => ['13001'],
            'responder' => static function (string $method, string $url): ResponseInterface {
                if (!str_contains($url, '/results')) {
                    return self::jsonResponse(['id' => 13001, 'name' => 'Чумацький Шлях 2']);
                }

                return str_contains($url, 'page=1')
                    ? self::jsonResponse(self::teams(100, 0))
                    : self::jsonResponse(self::teams(3, 100));
            },
            'expectedStatus' => Command::SUCCESS,
            'expectedRequests' => [
                'GET /tournaments/13001',
                'GET /tournaments/13001/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
                'GET /tournaments/13001/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=2',
            ],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                $results = self::readJson($directory . '/13001.results.json');
                self::assertCount(103, $results);
                self::assertSame(['id' => 0], $results[0]);
                self::assertSame(['id' => 102], $results[102]);
            },
        ];

        yield 'downloads several tournaments and ignores duplicate ids' => [
            'ids' => ['13097', '13120', '13097'],
            'responder' => static fn(string $method, string $url): ResponseInterface => self::jsonResponse(
                str_contains($url, '/results') ? [] : ['name' => 'T'],
            ),
            'expectedStatus' => Command::SUCCESS,
            'expectedRequests' => [
                'GET /tournaments/13097',
                'GET /tournaments/13097/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
                'GET /tournaments/13120',
                'GET /tournaments/13120/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
            ],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                self::assertFileExists($directory . '/13097.tournament.json');
                self::assertFileExists($directory . '/13120.results.json');
            },
        ];

        yield 'rejects a non numeric id without any request' => [
            'ids' => ['abc'],
            'responder' => static fn(string $method, string $url): ResponseInterface => self::jsonResponse([]),
            'expectedStatus' => Command::FAILURE,
            'expectedRequests' => [],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                self::assertStringContainsString('Tournament id must be a positive integer, got "abc"', $tester->getDisplay());
                self::assertDirectoryDoesNotExist($directory);
            },
        ];

        yield 'rejects a non positive id without any request' => [
            'ids' => ['0'],
            'responder' => static fn(string $method, string $url): ResponseInterface => self::jsonResponse([]),
            'expectedStatus' => Command::FAILURE,
            'expectedRequests' => [],
            'afterCallback' => static function (CommandTester $tester): void {
                self::assertStringContainsString('must be a positive integer', $tester->getDisplay());
            },
        ];

        yield 'reports a failed tournament, keeps going and writes no files for it' => [
            'ids' => ['1', '13097'],
            'responder' => static fn(string $method, string $url): ResponseInterface => str_contains($url, '/tournaments/1')
                && !str_contains($url, '/tournaments/13097')
                    ? new MockResponse('{}', ['http_code' => 404])
                    : self::jsonResponse(str_contains($url, '/results') ? [] : ['name' => 'Ok']),
            'expectedStatus' => Command::FAILURE,
            'expectedRequests' => [
                'GET /tournaments/1',
                'GET /tournaments/13097',
                'GET /tournaments/13097/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
            ],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                self::assertStringContainsString('Tournament 1 failed', $tester->getDisplay());
                self::assertStringContainsString('Failed tournaments: 1', $tester->getDisplay());
                self::assertFileDoesNotExist($directory . '/1.tournament.json');
                self::assertFileExists($directory . '/13097.tournament.json');
            },
        ];

        yield 'reports an unexpected results format' => [
            'ids' => ['13097'],
            'responder' => static fn(string $method, string $url): ResponseInterface => self::jsonResponse(
                str_contains($url, '/results') ? ['not' => 'a list'] : ['name' => 'Ok'],
            ),
            'expectedStatus' => Command::FAILURE,
            'expectedRequests' => [
                'GET /tournaments/13097',
                'GET /tournaments/13097/results?includeTeamMembers=1&includeMasksAndControversials=1&itemsPerPage=100&page=1',
            ],
            'afterCallback' => static function (CommandTester $tester, string $directory): void {
                self::assertStringContainsString('a list was expected', $tester->getDisplay());
                self::assertFileDoesNotExist($directory . '/13097.results.json');
            },
        ];
    }

    /**
     * @param array<mixed> $data
     * @return MockResponse
     * @throws JsonException
     */
    private static function jsonResponse(array $data): MockResponse
    {
        return new MockResponse(
            json_encode($data, JSON_THROW_ON_ERROR),
            ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']],
        );
    }

    /**
     * @return list<array{id: int}>
     */
    private static function teams(int $count, int $offset): array
    {
        $teams = [];
        for ($index = 0; $index < $count; $index++) {
            $teams[] = ['id' => $offset + $index];
        }

        return $teams;
    }

    /**
     * @param string $path
     * @return array<mixed>
     * @throws JsonException
     */
    private static function readJson(string $path): array
    {
        $content = file_get_contents($path);
        self::assertIsString($content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
