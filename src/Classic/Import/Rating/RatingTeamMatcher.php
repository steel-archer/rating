<?php

declare(strict_types=1);

namespace App\Classic\Import\Rating;

use App\Classic\Import\DTO\MatchedRatingTeamDTO;
use App\Classic\Import\DTO\RatingMatchDTO;
use App\Classic\Import\DTO\RatingTeamResultDTO;
use App\Classic\Import\DTO\RatingTournamentDTO;
use App\Classic\Import\DTO\SummaryTeamDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;

/**
 * Finds which results of rating.chgk.info belong to the teams of the summary table. The website lists
 * teams from all over the world, the summary table only the Ukrainian ones. A team is recognised by its
 * points in every tour; the name tells teams with the same points apart.
 */
final readonly class RatingTeamMatcher
{
    public function __construct(
        private ImportTextNormalizer $normalizer,
        private StringSimilarity $similarity,
    ) {
    }

    /**
     * @param list<SummaryTeamDTO>      $summary
     * @param array<string, list<int>>  $knownTeamIds summary name => ids of the teams on rating.chgk.info it was already matched with
     * @param list<string>              $skipTeams    summary names that are left out
     */
    public function match(RatingTournamentDTO $tournament, array $summary, string $label, array $knownTeamIds = [], array $skipTeams = []): RatingMatchDTO
    {
        $skip = array_map($this->normalizer->teamKey(...), $skipTeams);
        $candidatesBySummary = [];
        foreach ($summary as $index => $team) {
            $candidatesBySummary[$index] = [];
            foreach ($tournament->teams as $position => $result) {
                if ($this->tourScores($tournament, $result) === $team->tourScores) {
                    $candidatesBySummary[$index][] = $position;
                }
            }
        }

        // The teams with the fewest candidates choose first, so a tie does not steal a unique match.
        $order = array_keys($summary);
        usort(
            $order,
            static fn(int $first, int $second): int => count($candidatesBySummary[$first]) <=> count($candidatesBySummary[$second]),
        );

        $problems = [];
        $warnings = [];
        $used = [];
        $matched = [];
        foreach ($order as $index) {
            $team = $summary[$index];
            if (in_array($this->normalizer->teamKey($team->name), $skip, true)) {
                $warnings[] = $label . ': "' . $team->name . '" is left out as the project owner decided.';
                continue;
            }
            $candidates = array_values(array_filter(
                $candidatesBySummary[$index],
                static fn(int $position): bool => !isset($used[$position]),
            ));
            if ($candidates === []) {
                $sameName = $this->findBySameName($team, $tournament->teams, $used);
                if ($sameName !== null) {
                    $used[$sameName] = true;
                    $matched[$index] = new MatchedRatingTeamDTO($team->name, $tournament->teams[$sameName], $team->originalName);
                    $warnings[] = $label . ': "' . $team->name . '" has ' . implode(', ', $team->tourScores)
                        . ' in the summary table but ' . implode(', ', $this->tourScores($tournament, $tournament->teams[$sameName]))
                        . ' on rating.chgk.info (the results of the website are imported).';
                    continue;
                }
                if (array_sum($team->tourScores) === 0) {
                    $warnings[] = $label . ': "' . $team->name . '" has no points and is not on rating.chgk.info, it is left out.';
                } else {
                    $problems[] = $label . ': "' . $team->name . '" (' . implode(', ', $team->tourScores)
                        . ') is not found among the results on rating.chgk.info.';
                }
                continue;
            }
            $best = $this->choose($team, $candidates, $tournament->teams, $knownTeamIds);
            if ($best === null) {
                $problems[] = $label . ': "' . $team->name . '" matches several results with the same points ('
                    . implode(', ', array_map(static fn(int $position): string => $tournament->teams[$position]->teamName, $candidates))
                    . '), none can be chosen.';
                continue;
            }
            $used[$best] = true;
            $matched[$index] = new MatchedRatingTeamDTO($team->name, $tournament->teams[$best], $team->originalName);
        }
        ksort($matched);

        return new RatingMatchDTO(array_values($matched), $problems, $warnings);
    }

    /**
     * @param list<RatingTeamResultDTO> $results
     * @param array<int, true>          $used
     */
    private function findBySameName(SummaryTeamDTO $team, array $results, array $used): ?int
    {
        $key = $this->normalizer->teamKey($team->name);
        $found = [];
        foreach ($results as $position => $result) {
            if (!isset($used[$position]) && $this->normalizer->teamKey($result->teamName) === $key) {
                $found[] = $position;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @param list<int>                 $candidates
     * @param list<RatingTeamResultDTO> $results
     * @param array<string, list<int>>  $knownTeamIds
     */
    private function choose(SummaryTeamDTO $team, array $candidates, array $results, array $knownTeamIds): ?int
    {
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        // The team id on rating.chgk.info does not change between tournaments, a name does.
        $own = $knownTeamIds[$team->name] ?? [];
        $ownCandidates = array_values(array_filter(
            $candidates,
            static fn(int $position): bool => in_array($results[$position]->teamId, $own, true),
        ));
        if (count($ownCandidates) === 1) {
            return $ownCandidates[0];
        }
        $foreign = [];
        foreach ($knownTeamIds as $summaryName => $ids) {
            if ($summaryName !== $team->name) {
                array_push($foreign, ...$ids);
            }
        }
        $free = array_values(array_filter(
            $candidates,
            static fn(int $position): bool => !in_array($results[$position]->teamId, $foreign, true),
        ));
        if (count($free) === 1) {
            return $free[0];
        }

        return $this->bestByName($team, $candidates, $results);
    }

    /**
     * @param list<int>                 $candidates
     * @param list<RatingTeamResultDTO> $results
     */
    private function bestByName(SummaryTeamDTO $team, array $candidates, array $results): ?int
    {
        $key = $this->normalizer->teamKey($team->name);
        $best = null;
        $bestRatio = 0.0;
        $tie = false;
        foreach ($candidates as $position) {
            $ratio = $this->similarity->ratio($key, $this->normalizer->teamKey($results[$position]->teamName));
            if ($ratio > $bestRatio) {
                $best = $position;
                $bestRatio = $ratio;
                $tie = false;
            } elseif ($ratio === $bestRatio) {
                $tie = true;
            }
        }

        return $tie || $bestRatio < 0.5 ? null : $best;
    }

    /**
     * @return list<int> points of the team in every tour (removed questions do not count)
     */
    public function tourScores(RatingTournamentDTO $tournament, RatingTeamResultDTO $result): array
    {
        $scores = [];
        $position = 0;
        foreach ($tournament->questionsPerTour as $count) {
            $scores[] = substr_count(substr($result->mask, $position, $count), '1');
            $position += $count;
        }

        return $scores;
    }
}
