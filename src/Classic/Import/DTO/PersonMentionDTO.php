<?php

declare(strict_types=1);

namespace App\Classic\Import\DTO;

use App\Classic\Import\Enum\MentionRole;

/**
 * A person written in a source file.
 */
final readonly class PersonMentionDTO
{
    /**
     * @param string      $rawName  the name as written, with annotations
     * @param string|null $teamName team (canonical name) the person is mentioned with, null for officials
     * @param string      $source   human readable place of the mention
     */
    public function __construct(
        public string $rawName,
        public ?string $teamName,
        public MentionRole $role,
        public string $source,
    ) {
    }
}
