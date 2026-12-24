<?php

declare(strict_types=1);

namespace App\Classic\Import\Dialog;

use App\Classic\Import\DTO\DialogResultDTO;
use App\Classic\Import\DTO\ExistingPlayerDTO;
use App\Classic\Import\DTO\ImportSourcesDTO;
use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerDecisionDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Enum\DialogAction;
use App\Classic\Import\Enum\PlayerDecisionReason;
use App\Classic\Import\Person\PlayerAnswerBuilder;
use App\Classic\Import\Person\PlayerResolutionRunner;
use App\Classic\Import\Report\PlayerMappingWriter;
use App\Classic\Import\Source\PlayerMappingReader;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use UnexpectedValueException;

/**
 * Asks the project owner about the people that cannot be decided automatically and saves
 * every answer into player-mapping.csv at once. The owner chooses the right spelling or
 * the right word instead of typing database ids. Questions already answered do not come back,
 * so the dialog can be stopped and continued later.
 */
final readonly class PlayerDecisionDialog
{
    private const string SKIP = 'Пропустити це питання';

    private const string QUIT = 'Зберегти й вийти';

    private const string MANUAL = 'Інше (ввести вручну)';

    private const string DIFFERENT_PEOPLE = 'Це різні люди';

    private const int MAX_TEAMS_SHOWN = 4;

    public function __construct(
        private PlayerResolutionRunner $runner,
        private PlayerAnswerBuilder $answers,
        private PlayerMappingWriter $writer,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    public function run(SymfonyStyle $io, ImportSourcesDTO $sources, string $directory, bool $checkGuessed): DialogResultDTO
    {
        $path = $directory . '/' . PlayerMappingReader::FILE_NAME;
        $answered = 0;
        $skipped = [];
        $asked = [];

        while (true) {
            $resolution = $this->runner->run($sources, $directory);
            $pending = array_values(array_filter(
                $resolution->decisions,
                fn(PlayerDecisionDTO $decision): bool => !isset($skipped[$this->key($decision)]),
            ));
            if ($pending === []) {
                break;
            }

            $decision = $pending[0];
            if (isset($asked[$this->key($decision)])) {
                // The answer did not settle the question: do not ask it again and again.
                $skipped[$this->key($decision)] = true;
                $io->warning('Відповідь не розв\'язала питання «' . $decision->sourceName . '», воно пропущене.');

                continue;
            }
            $asked[$this->key($decision)] = true;

            $io->section('Лишилось питань: ' . count($pending));
            $answer = $this->ask($io, $decision);
            if ($answer === DialogAction::Quit) {
                return new DialogResultDTO($answered, count($skipped), count($pending), true);
            }
            if ($answer === DialogAction::Skip) {
                $skipped[$this->key($decision)] = true;

                continue;
            }

            $this->writer->save($path, $answer);
            $answered++;
            $io->text('Записано.');
        }

        $stopped = false;
        if ($checkGuessed) {
            $guessedResult = $this->checkGuessedOrders($io, $sources, $directory, $answered);
            $answered = $guessedResult->answered;
            $stopped = $guessedResult->stoppedByUser;
        }

        return new DialogResultDTO($answered, count($skipped), count($skipped), $stopped);
    }

    /**
     * @return list<PlayerMappingDTO>|DialogAction
     */
    private function ask(SymfonyStyle $io, PlayerDecisionDTO $decision): array|DialogAction
    {
        return match ($decision->reason) {
            PlayerDecisionReason::OrderUnclear => $this->askOrder($io, $decision),
            PlayerDecisionReason::NearSource => $this->askNearSource($io, $decision),
            PlayerDecisionReason::NearExisting, PlayerDecisionReason::AmbiguousExisting => $this->askExisting($io, $decision),
            PlayerDecisionReason::PatronymicConflict => $this->askPatronymic($io, $decision),
        };
    }

    /**
     * @return list<PlayerMappingDTO>|DialogAction
     */
    private function askOrder(SymfonyStyle $io, PlayerDecisionDTO $decision): array|DialogAction
    {
        $words = explode(' ', $decision->sourceName);
        if (count($words) !== 2) {
            $name = $this->askName($io, '«' . $decision->sourceName . '» (' . $this->teams($decision) . '): не зрозуміло, де прізвище.');

            return $this->answers->withName($decision, $name);
        }

        $choice = $this->choose(
            $io,
            '«' . $decision->sourceName . '» (' . $this->teams($decision) . '). Яке слово є прізвищем?',
            [$words[0], $words[1], self::MANUAL],
        );
        if ($choice instanceof DialogAction) {
            return $choice;
        }

        $name = $choice === 2
            ? $this->askName($io, 'Правильне написання:')
            : $this->answers->bySurnameWord($words, $choice);

        return $this->answers->withName($decision, $name);
    }

    /**
     * @return list<PlayerMappingDTO>|DialogAction
     */
    private function askNearSource(SymfonyStyle $io, PlayerDecisionDTO $decision): array|DialogAction
    {
        [$first, $second] = [$decision->names[0], $decision->names[1]];
        $choice = $this->choose(
            $io,
            "Схоже на одну людину (" . $this->teams($decision) . "). Яке написання правильне?",
            [$first->fullName(), $second->fullName(), self::DIFFERENT_PEOPLE, self::MANUAL],
        );
        if ($choice instanceof DialogAction) {
            return $choice;
        }

        return match ($choice) {
            0 => $this->answers->withName($decision, $this->answers->completeWithPatronymic($first, [$second])),
            1 => $this->answers->withName($decision, $this->answers->completeWithPatronymic($second, [$first])),
            2 => $this->answers->differentPeople($decision),
            default => $this->answers->withName($decision, $this->askName($io, 'Правильне написання:')),
        };
    }

    /**
     * @return list<PlayerMappingDTO>|DialogAction
     */
    private function askExisting(SymfonyStyle $io, PlayerDecisionDTO $decision): array|DialogAction
    {
        $written = $decision->names[0];
        $candidates = $decision->existingPlayers;
        $question = '«' . $written->fullName() . '» (' . $this->teams($decision) . ') схоже на гравця, який уже є в базі.';

        if (count($candidates) === 1) {
            $existing = $candidates[0];
            $choice = $this->choose($io, $question . ' Що правильно?', [
                'Це він, лишити написання з бази: «' . $existing->name->fullName() . '»',
                'Це він, правильне написання «' . $written->fullName() . '» (виправити в базі)',
                'Це інша людина',
            ]);
            if ($choice instanceof DialogAction) {
                return $choice;
            }

            return match ($choice) {
                0 => $this->answers->sameAsExisting($decision, $existing, null),
                1 => $this->answers->sameAsExisting($decision, $existing, $written),
                default => $this->answers->differentPeople($decision),
            };
        }

        $options = array_map(
            static fn(ExistingPlayerDTO $existing): string => 'Це «' . $existing->name->fullName() . '» (id ' . $existing->id . ')',
            $candidates,
        );
        $choice = $this->choose($io, $question . ' Хто це?', [...$options, 'Це нова людина']);
        if ($choice instanceof DialogAction) {
            return $choice;
        }

        if ($choice === count($candidates)) {
            return $this->answers->differentPeople($decision);
        }

        $existing = $candidates[$choice];
        $rename = $existing->name->fullName() !== $written->fullName()
            && $io->confirm('Виправити написання в базі на «' . $written->fullName() . '»?', false);

        return $this->answers->sameAsExisting($decision, $existing, $rename ? $written : null);
    }

    /**
     * @return list<PlayerMappingDTO>|DialogAction
     */
    private function askPatronymic(SymfonyStyle $io, PlayerDecisionDTO $decision): array|DialogAction
    {
        $name = $decision->names[0];
        $choice = $this->choose(
            $io,
            '«' . $name->lastName . ' ' . $name->firstName . '» (' . $this->teams($decision) . '): різні написання по батькові. Яке правильне?',
            [...$decision->candidates, self::MANUAL],
        );
        if ($choice instanceof DialogAction) {
            return $choice;
        }

        $patronymic = $choice === count($decision->candidates)
            ? (string) $io->ask('Правильне по батькові', null, $this->requiredWord(...))
            : $decision->candidates[$choice];

        return $this->answers->withName($decision, $this->answers->withPatronymic($name, $patronymic));
    }

    /**
     * Asks to confirm the names whose word order was only guessed by the endings.
     *
     * @param int $answered answers given before this phase
     *
     * @return DialogResultDTO the total number of answers and whether the owner left
     *
     * @throws RuntimeException
     * @throws UnexpectedValueException
     */
    private function checkGuessedOrders(SymfonyStyle $io, ImportSourcesDTO $sources, string $directory, int $answered): DialogResultDTO
    {
        $guessedOrders = $this->runner->run($sources, $directory)->guessedOrders;
        if (
            $guessedOrders === []
            || !$io->confirm('Перевірити ще ' . count($guessedOrders) . ' імен, де прізвище лише вгадане за закінченнями?', true)
        ) {
            return new DialogResultDTO($answered, 0, 0, false);
        }

        foreach ($guessedOrders as $number => $guessed) {
            $io->section('Перевірка порядку слів: ' . ($number + 1) . ' з ' . count($guessedOrders));
            $choice = $this->choose(
                $io,
                '«' . $guessed->sourceName . '»: прізвище — ' . $guessed->name->lastName . ', ім\'я — ' . $guessed->name->firstName . '. Правильно?',
                ['Так', 'Ні, навпаки', self::MANUAL],
            );
            if ($choice === DialogAction::Quit) {
                return new DialogResultDTO($answered, 0, 0, true);
            }
            if ($choice === DialogAction::Skip) {
                continue;
            }

            $name = match ($choice) {
                0 => $guessed->name,
                1 => new PersonNameDTO($guessed->name->firstName, $guessed->name->lastName, null),
                default => $this->askName($io, 'Правильне написання:'),
            };
            $this->writer->save(
                $directory . '/' . PlayerMappingReader::FILE_NAME,
                [new PlayerMappingDTO($guessed->sourceName, null, null, $name)],
            );
            $answered++;
        }

        return new DialogResultDTO($answered, 0, 0, false);
    }

    /**
     * @param list<string> $options
     *
     * @return int|DialogAction index of the chosen option
     */
    private function choose(SymfonyStyle $io, string $question, array $options): int|DialogAction
    {
        $labels = $this->uniqueLabels([...$options, self::SKIP, self::QUIT]);
        $choices = [];
        foreach ($labels as $index => $label) {
            $choices[$index + 1] = $label;
        }

        $selected = $io->askQuestion(new ChoiceQuestion($question, $choices));
        $index = array_search($selected, $labels, true);

        return match (true) {
            $index === count($options) => DialogAction::Skip,
            $index === count($options) + 1 => DialogAction::Quit,
            default => (int) $index,
        };
    }

    /**
     * @param list<string> $labels
     *
     * @return list<string>
     */
    private function uniqueLabels(array $labels): array
    {
        $seen = [];
        $result = [];
        foreach ($labels as $label) {
            $seen[$label] = ($seen[$label] ?? 0) + 1;
            $result[] = $seen[$label] === 1 ? $label : $label . ' (' . $seen[$label] . ')';
        }

        return $result;
    }

    private function askName(SymfonyStyle $io, string $question): PersonNameDTO
    {
        return $io->ask(
            $question . ' Введіть: Прізвище Ім\'я [По батькові]',
            null,
            function (?string $answer): PersonNameDTO {
                $name = $this->answers->parseFullName((string) $answer);
                if ($name === null) {
                    throw new InvalidArgumentException('Потрібно два слова (Прізвище Ім\'я) або три (з по батькові).');
                }

                return $name;
            },
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private function requiredWord(?string $answer): string
    {
        $word = trim((string) $answer);
        if ($word === '' || str_contains($word, ' ')) {
            throw new InvalidArgumentException('Потрібне одне слово.');
        }

        return $word;
    }

    private function teams(PlayerDecisionDTO $decision): string
    {
        $teams = array_slice($decision->teams, 0, self::MAX_TEAMS_SHOWN);
        $more = count($decision->teams) - count($teams);

        return $teams === [] ? 'без команди' : implode(', ', $teams) . ($more > 0 ? ' і ще ' . $more : '');
    }

    private function key(PlayerDecisionDTO $decision): string
    {
        return $decision->reason->value . '|' . implode('|', $decision->spellings);
    }
}
