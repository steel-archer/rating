<?php

declare(strict_types=1);

namespace App\Classic\Import\RatingApi;

use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnexpectedValueException;

/**
 * Read-only client for the public api.rating.chgk.info, used only by the
 * one-off historical import. Responses are returned as decoded JSON without any
 * interpretation: parsing into typed structures happens in later import steps.
 */
final readonly class RatingApiClient
{
    public const int PAGE_SIZE = 100;

    private const string BASE_URL = 'https://api.rating.chgk.info';

    private const int REQUEST_TIMEOUT_SECONDS = 30;

    /**
     * Guards against an endless loop if the API ignores pagination.
     */
    private const int MAX_PAGES = 200;

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    /**
     * Tournament metadata: organizers, editors, juries, dates, question counts.
     *
     * @param positive-int $tournamentId
     *
     * @return array<string, mixed>
     *
     * @throws ClientExceptionInterface
     * @throws DecodingExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    public function fetchTournament(int $tournamentId): array
    {
        return $this->getJson('/tournaments/' . $tournamentId);
    }

    /**
     * Results of all teams including rosters, answer masks and controversials.
     * All pages are merged into one list.
     *
     * @param positive-int $tournamentId
     *
     * @return list<array<string, mixed>>
     *
     * @throws ClientExceptionInterface
     * @throws DecodingExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     * @throws UnexpectedValueException
     */
    public function fetchResults(int $tournamentId): array
    {
        $results = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $items = $this->getJson(
                '/tournaments/' . $tournamentId . '/results',
                [
                    'includeTeamMembers' => 1,
                    'includeMasksAndControversials' => 1,
                    'itemsPerPage' => self::PAGE_SIZE,
                    'page' => $page,
                ],
            );

            if (!array_is_list($items)) {
                throw new UnexpectedValueException(
                    'Unexpected results format for tournament ' . $tournamentId . ': a list was expected.',
                );
            }

            foreach ($items as $item) {
                $results[] = $item;
            }

            if (count($items) < self::PAGE_SIZE) {
                return $results;
            }
        }

        throw new UnexpectedValueException(
            'Results of tournament ' . $tournamentId . ' exceed ' . self::MAX_PAGES . ' pages.',
        );
    }

    /**
     * @param string $path
     * @param array<string, scalar> $query
     *
     * @return array<mixed>
     *
     * @throws ClientExceptionInterface
     * @throws DecodingExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    private function getJson(string $path, array $query = []): array
    {
        $response = $this->httpClient->request(
            'GET',
            self::BASE_URL . $path,
            [
                'query' => $query,
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::REQUEST_TIMEOUT_SECONDS,
            ],
        );

        return $response->toArray();
    }
}
