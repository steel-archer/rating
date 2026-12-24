<?php

declare(strict_types=1);

namespace App\Classic\Import\Person;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\ResolvedPlayerDTO;

/**
 * Working object of PlayerIdentityResolver: all mentions that are the same person.
 */
final class PlayerGroup
{
    /**
     * @var array<string, array{name: PersonNameDTO, count: int}> forms of the name by "last|first"
     */
    private array $forms = [];

    /**
     * @var array<string, int> patronymic => how many times it was written
     */
    private array $patronymics = [];

    /**
     * @var array<string, int> spelling => how many times it was written
     */
    private array $spellings = [];

    /**
     * @var array<string, true>
     */
    private array $teams = [];

    /**
     * @var array<int, true>
     */
    private array $ratingIds = [];

    private int $mentionCount = 0;

    private int $mappedCount = 0;

    private bool $correctsExisting = false;

    private ?int $existingId;

    public function __construct(public readonly string $key, ?int $existingId)
    {
        $this->existingId = $existingId;
    }

    public function add(
        PersonNameDTO $name,
        string $spelling,
        ?string $team,
        ?int $ratingId,
        bool $mapped,
    ): void {
        $formKey = $name->lastName . '|' . $name->firstName;
        $this->forms[$formKey] ??= ['name' => $name, 'count' => 0];
        $this->forms[$formKey]['count']++;

        if ($name->patronymic !== null) {
            $this->patronymics[$name->patronymic] = ($this->patronymics[$name->patronymic] ?? 0) + 1;
        }

        $this->spellings[$spelling] = ($this->spellings[$spelling] ?? 0) + 1;
        if ($team !== null) {
            $this->teams[$team] = true;
        }
        if ($ratingId !== null) {
            $this->ratingIds[$ratingId] = true;
        }

        $this->mentionCount++;
        if ($mapped) {
            $this->mappedCount++;
        }
    }

    /**
     * Takes over everything known about another group of the same person.
     */
    public function absorb(self $other): void
    {
        foreach ($other->forms as $formKey => $form) {
            $this->forms[$formKey] ??= ['name' => $form['name'], 'count' => 0];
            $this->forms[$formKey]['count'] += $form['count'];
        }
        foreach ($other->patronymics as $patronymic => $count) {
            $this->patronymics[$patronymic] = ($this->patronymics[$patronymic] ?? 0) + $count;
        }
        foreach ($other->spellings as $spelling => $count) {
            $this->spellings[$spelling] = ($this->spellings[$spelling] ?? 0) + $count;
        }

        $this->teams += $other->teams;
        $this->ratingIds += $other->ratingIds;
        $this->mentionCount += $other->mentionCount;
        $this->mappedCount += $other->mappedCount;
        $this->existingId ??= $other->existingId;
        $this->correctsExisting = $this->correctsExisting || $other->correctsExisting;
    }

    /**
     * The owner gave the exact name of the database player: the name is a correction.
     */
    public function markCorrectsExisting(): void
    {
        $this->correctsExisting = true;
    }

    public function existingId(): ?int
    {
        return $this->existingId;
    }

    public function matchExisting(int $id): void
    {
        $this->existingId = $id;
    }

    /**
     * True when the project owner has decided every mention of this person.
     */
    public function isExplicit(): bool
    {
        return $this->mentionCount > 0 && $this->mappedCount === $this->mentionCount;
    }

    /**
     * The most frequent form of the name with the most frequent patronymic
     * (the longer one on a tie).
     */
    public function name(): PersonNameDTO
    {
        $forms = $this->forms;
        uasort($forms, static fn(array $first, array $second): int => $second['count'] <=> $first['count']);
        $form = reset($forms);
        if ($form === false) {
            return new PersonNameDTO('', '', null);
        }

        $patronymics = $this->patronymics;
        uksort(
            $patronymics,
            fn(string $first, string $second): int => [$patronymics[$second], mb_strlen($second)]
                <=> [$patronymics[$first], mb_strlen($first)],
        );

        return new PersonNameDTO(
            $form['name']->lastName,
            $form['name']->firstName,
            array_key_first($patronymics),
        );
    }

    /**
     * @return list<string>
     */
    public function patronymics(): array
    {
        return array_keys($this->patronymics);
    }

    /**
     * @return list<string> names as written in the sources, the most frequent first
     */
    public function spellings(): array
    {
        $spellings = $this->spellings;
        arsort($spellings);

        return array_keys($spellings);
    }

    /**
     * @return list<string>
     */
    public function teams(): array
    {
        return array_keys($this->teams);
    }

    public function toResolvedPlayer(): ResolvedPlayerDTO
    {
        $spellings = $this->spellings;
        arsort($spellings);

        return new ResolvedPlayerDTO(
            $this->name(),
            $this->existingId,
            array_keys($spellings),
            array_keys($this->teams),
            array_keys($this->ratingIds),
            $this->mentionCount,
            $this->correctsExisting,
        );
    }
}
