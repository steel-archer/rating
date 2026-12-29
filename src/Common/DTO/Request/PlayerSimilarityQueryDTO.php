<?php

declare(strict_types=1);

namespace App\Common\DTO\Request;

use App\Common\Helper\NameNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Person data to look for similar players by. Also the query string of the suggestions on the claim form.
 */
final readonly class PlayerSimilarityQueryDTO
{
    /**
     * Shorter names give too many look-alikes to be of any use.
     */
    private const int MIN_NAME_LENGTH = 2;

    #[Assert\Length(max: 255)]
    public string $lastName;

    #[Assert\Length(max: 255)]
    public string $firstName;

    #[Assert\Length(max: 255)]
    public ?string $patronymic;

    #[Assert\Length(max: 255)]
    public ?string $townName;

    public function __construct(
        string $lastName = '',
        string $firstName = '',
        ?string $patronymic = null,
        ?string $townName = null,
    ) {
        $this->lastName = NameNormalizer::normalizeApostrophes($lastName) ?? '';
        $this->firstName = NameNormalizer::normalizeApostrophes($firstName) ?? '';
        $this->patronymic = NameNormalizer::normalizeApostrophes($patronymic);
        $this->townName = NameNormalizer::normalizeApostrophes($townName);
    }

    /**
     * Whether both names are long enough to look for similar players.
     */
    public function isSearchable(): bool
    {
        return mb_strlen($this->lastName) >= self::MIN_NAME_LENGTH && mb_strlen($this->firstName) >= self::MIN_NAME_LENGTH;
    }
}
