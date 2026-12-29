<?php

declare(strict_types=1);

namespace App\Common\Validator;

use App\Common\Helper\NameNormalizer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class UkrainianTownNameValidator extends ConstraintValidator
{
    /**
     * Matches a name with normalized apostrophes (see NameNormalizer).
     */
    private const string PATTERN = "/^[А-ЩЬЮЯЄІЇҐа-щьюяєіїґ' ().,\-]+$/u";

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UkrainianTownName) {
            throw new UnexpectedTypeException($constraint, UkrainianTownName::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!preg_match(self::PATTERN, NameNormalizer::normalizeApostrophes($value) ?? '')) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
