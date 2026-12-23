<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

/**
 * One team after all spellings of its name were merged.
 */
final readonly class ResolvedTeamDTO
{
    /**
     * @param list<string> $spellings every distinct spelling met in the sources
     * @param list<string> $sources   labels of the sources the team was found in
     * @param list<string> $cities    distinct non-empty cities met in the sources
     */
    public function __construct(
        public string $canonicalName,
        public array $spellings,
        public array $sources,
        public array $cities,
        public ?string $townOverride,
    ) {
    }
}
