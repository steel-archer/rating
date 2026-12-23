<?php

declare(strict_types=1);

namespace App\Classic\Import\Team;

use App\Classic\Import\DTO\ResolvedTeamDTO;
use App\Classic\Import\DTO\SimilarTeamPairDTO;
use App\Classic\Import\DTO\SourceTeamNameDTO;
use App\Classic\Import\DTO\TeamAliasDTO;
use App\Classic\Import\DTO\TeamResolutionDTO;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Classic\Import\Text\StringSimilarity;
use UnexpectedValueException;

/**
 * Merges the spellings of team names into teams. Only trivial differences are
 * merged automatically (see ImportTextNormalizer::teamKey()); every other
 * variant has to be agreed in team-aliases.csv. Names that look alike but are
 * not agreed yet are reported as similar pairs.
 */
final readonly class TeamNameResolver
{
    public const float SIMILARITY_THRESHOLD = 0.72;

    public function __construct(
        private ImportTextNormalizer $normalizer,
        private StringSimilarity $similarity,
    ) {
    }

    /**
     * @param list<SourceTeamNameDTO> $names
     * @param list<TeamAliasDTO>      $aliases
     *
     * @throws UnexpectedValueException
     */
    public function resolve(array $names, array $aliases): TeamResolutionDTO
    {
        $canonicalByKey = $this->indexCanonicalNames($aliases);
        $townByTeamKey = $this->indexTowns($aliases);

        /** @var array<string, array{spellings: array<string, int>, sources: array<string, true>, cities: array<string, true>, canonical: ?string}> $groups */
        $groups = [];
        foreach ($names as $source) {
            $canonical = $canonicalByKey[$this->normalizer->teamKey($source->name)] ?? null;
            $teamKey = $this->normalizer->teamKey($canonical ?? $source->name);

            $groups[$teamKey] ??= ['spellings' => [], 'sources' => [], 'cities' => [], 'canonical' => null];
            $groups[$teamKey]['canonical'] ??= $canonical;
            $groups[$teamKey]['spellings'][$source->name] = ($groups[$teamKey]['spellings'][$source->name] ?? 0) + 1;
            $groups[$teamKey]['sources'][$source->source] = true;
            if ($source->city !== null) {
                $groups[$teamKey]['cities'][$source->city] = true;
            }
        }

        $teams = [];
        foreach ($groups as $teamKey => $group) {
            $spellings = $group['spellings'];
            arsort($spellings);
            $teams[$teamKey] = new ResolvedTeamDTO(
                $group['canonical'] ?? (string) array_key_first($spellings),
                array_keys($group['spellings']),
                array_keys($group['sources']),
                array_keys($group['cities']),
                $townByTeamKey[$teamKey] ?? null,
            );
        }

        uasort(
            $teams,
            static fn(ResolvedTeamDTO $first, ResolvedTeamDTO $second): int => mb_strtolower($first->canonicalName)
                <=> mb_strtolower($second->canonicalName),
        );

        return new TeamResolutionDTO(
            array_values($teams),
            $this->findSimilarPairs($teams, $this->agreedKeys($aliases)),
        );
    }

    /**
     * @param list<TeamAliasDTO> $aliases
     *
     * @return array<string, string> trivially normalized spelling => canonical name
     *
     * @throws UnexpectedValueException
     */
    private function indexCanonicalNames(array $aliases): array
    {
        $canonicalByKey = [];
        foreach ($aliases as $alias) {
            $key = $this->normalizer->teamKey($alias->alias);
            if (isset($canonicalByKey[$key]) && $canonicalByKey[$key] !== $alias->canonical) {
                throw new UnexpectedValueException(
                    'Alias "' . $alias->alias . '" is mapped to different names: "'
                    . $canonicalByKey[$key] . '" and "' . $alias->canonical . '".',
                );
            }

            $canonicalByKey[$key] = $alias->canonical;
        }

        return $canonicalByKey;
    }

    /**
     * @param list<TeamAliasDTO> $aliases
     *
     * @return array<string, string> team key => explicitly chosen town name
     *
     * @throws UnexpectedValueException
     */
    private function indexTowns(array $aliases): array
    {
        $towns = [];
        foreach ($aliases as $alias) {
            if ($alias->town === null) {
                continue;
            }

            $teamKey = $this->normalizer->teamKey($alias->canonical);
            if (isset($towns[$teamKey]) && $towns[$teamKey] !== $alias->town) {
                throw new UnexpectedValueException('Team "' . $alias->canonical . '" has different towns in team-aliases.csv.');
            }

            $towns[$teamKey] = $alias->town;
        }

        return $towns;
    }

    /**
     * Keys of the teams that have an explicit row in team-aliases.csv.
     *
     * @param list<TeamAliasDTO> $aliases
     *
     * @return array<string, true>
     */
    private function agreedKeys(array $aliases): array
    {
        $keys = [];
        foreach ($aliases as $alias) {
            $keys[$this->normalizer->teamKey($alias->canonical)] = true;
        }

        return $keys;
    }

    /**
     * @param array<string, ResolvedTeamDTO> $teams       teams by their key
     * @param array<string, true>            $agreedKeys
     *
     * @return list<SimilarTeamPairDTO>
     */
    private function findSimilarPairs(array $teams, array $agreedKeys): array
    {
        $keys = array_map(strval(...), array_keys($teams));

        $pairs = [];
        foreach ($keys as $index => $firstKey) {
            foreach (array_slice($keys, $index + 1) as $secondKey) {
                if (isset($agreedKeys[$firstKey], $agreedKeys[$secondKey])) {
                    continue;
                }

                $ratio = $this->similarity->ratio($firstKey, $secondKey);
                if ($ratio >= self::SIMILARITY_THRESHOLD) {
                    $pairs[] = new SimilarTeamPairDTO(
                        $teams[$firstKey]->canonicalName,
                        $teams[$secondKey]->canonicalName,
                        round($ratio, 2),
                    );
                }
            }
        }

        usort(
            $pairs,
            static fn(SimilarTeamPairDTO $first, SimilarTeamPairDTO $second): int => $second->ratio <=> $first->ratio,
        );

        return $pairs;
    }
}
