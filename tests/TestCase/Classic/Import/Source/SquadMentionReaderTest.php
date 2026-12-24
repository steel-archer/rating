<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Source;

use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\SquadMentionReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

class SquadMentionReaderTest extends TestCase
{
    use TemporaryDirectoryTrait;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectory();
        parent::tearDown();
    }

    /**
     * @throws RandomException
     */
    public function testReadsGameSquadsWithSeveralSubstitutesInOneCell(): void
    {
        $path = $this->createTemporaryDirectory() . '/squads.csv';
        file_put_contents($path, <<<'CSV'
            Назва команди,ПІБ капітана,ПІБ гравця 2,ПІБ гравця 3,ПІБ гравця 4,ПІБ гравця 5,ПІБ гравця 6,ПІБ гравців заміни
            Мінус один ,Островський Володимир, Спектор Євген,Саввін Антон,,,,"Бірман Олексій, Добрянський Ярослав Ігоревич;  Бондаренко Оксана"
            ,Без Команди,,,,,,
            Lorem City,Данилюк Ірина,Філатов Євген
            CSV);

        $mentions = $this->createReader()->readGameSquads($path, 'Турнір');

        self::assertEquals(
            [
                new PersonMentionDTO('Островський Володимир', 'Мінус один', MentionRole::Captain, 'Турнір'),
                new PersonMentionDTO('Спектор Євген', 'Мінус один', MentionRole::Player, 'Турнір'),
                new PersonMentionDTO('Саввін Антон', 'Мінус один', MentionRole::Player, 'Турнір'),
                new PersonMentionDTO('Бірман Олексій', 'Мінус один', MentionRole::Substitute, 'Турнір'),
                new PersonMentionDTO('Добрянський Ярослав Ігоревич', 'Мінус один', MentionRole::Substitute, 'Турнір'),
                new PersonMentionDTO('Бондаренко Оксана', 'Мінус один', MentionRole::Substitute, 'Турнір'),
                new PersonMentionDTO('Данилюк Ірина', 'Lorem City', MentionRole::Captain, 'Турнір'),
                new PersonMentionDTO('Філатов Євген', 'Lorem City', MentionRole::Player, 'Турнір'),
            ],
            $mentions,
        );
    }

    /**
     * @throws RandomException
     */
    public function testReadsBaseSquadsWhereTheCaptainFollowsTheCity(): void
    {
        $path = $this->createTemporaryDirectory() . '/base-squads.csv';
        file_put_contents($path, <<<'CSV'
            Назва команди,Місто,ПІБ капітана,ПІБ гравця 2,ПІБ гравця 3
            Nervous Energy,збірна,Коберник Михайло,Фомін Олександр,Куперман Антон
            CSV);

        $mentions = $this->createReader()->readBaseSquads($path, 'базові склади');

        self::assertEquals(
            [
                new PersonMentionDTO('Коберник Михайло', 'Nervous Energy', MentionRole::Captain, 'базові склади'),
                new PersonMentionDTO('Фомін Олександр', 'Nervous Energy', MentionRole::Player, 'базові склади'),
                new PersonMentionDTO('Куперман Антон', 'Nervous Energy', MentionRole::Player, 'базові склади'),
            ],
            $mentions,
        );
    }

    private function createReader(): SquadMentionReader
    {
        return new SquadMentionReader(new CsvFileReader(), new ImportTextNormalizer());
    }
}
