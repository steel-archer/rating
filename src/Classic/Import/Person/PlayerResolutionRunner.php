<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\DTO\PlayerResolutionDTO;
use App\Classic\Import\Source\PlayerMappingReader;
use RuntimeException;
use UnexpectedValueException;

/**
 * Resolves the people of the sources with the players of the database and the decisions
 * saved in player-mapping.csv. Reads the mapping file again on every call, so it
 * sees decisions written a moment ago.
 */
final readonly class PlayerResolutionRunner
{
    public function __construct(
        private ExistingPlayerProvider $existingPlayerProvider,
        private PlayerMappingReader $mappingReader,
        private PlayerIdentityResolver $identityResolver,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function run(ImportSourcesDTO $sources, string $directory): PlayerResolutionDTO
    {
        return $this->identityResolver->resolve(
            $sources->mentions,
            $this->existingPlayerProvider->all(),
            $this->mappingReader->read($directory . '/' . PlayerMappingReader::FILE_NAME),
        );
    }
}
