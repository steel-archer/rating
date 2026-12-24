<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Report;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Report\PlayerMappingWriter;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\PlayerMappingReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

class PlayerMappingWriterTest extends TestCase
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
    public function testCreatesTheFileWithAHeaderAndTheRows(): void
    {
        $path = $this->createTemporaryDirectory() . '/player-mapping.csv';

        $this->createWriter()->save($path, [
            new PlayerMappingDTO('Альбіна Кіт', null, null, new PersonNameDTO('Кіт', 'Альбіна', null)),
            new PlayerMappingDTO('Шевченко Тарас', 'Альфа', 5, null),
        ]);

        self::assertSame(
            [
                ['source_name', 'team', 'player_id', 'last_name', 'first_name', 'patronymic'],
                ['Альбіна Кіт', '', 'new', 'Кіт', 'Альбіна', ''],
                ['Шевченко Тарас', 'Альфа', '5', '', '', ''],
            ],
            new CsvFileReader()->read($path),
        );
    }

    /**
     * @throws RandomException
     */
    public function testNewDecisionsReplaceOldOnesForTheSameNameAndKeepTheOthers(): void
    {
        $path = $this->createTemporaryDirectory() . '/player-mapping.csv';
        $writer = $this->createWriter();
        $writer->save($path, [
            new PlayerMappingDTO('Павлюк Сергій', null, null, null),
            new PlayerMappingDTO('Петренко Іван', 'А', 1, null),
            new PlayerMappingDTO('Петренко Іван', 'Б', 2, null),
        ]);

        $writer->save($path, [
            new PlayerMappingDTO('ПАВЛЮК  сергій', null, 9, new PersonNameDTO('Павлюк', 'Сергій', 'Петрович')),
            new PlayerMappingDTO('Петренко Іван', 'А', 3, null),
        ]);

        $mappings = $this->readMappings($path);
        self::assertCount(3, $mappings);
        self::assertEquals(
            [
                new PlayerMappingDTO('ПАВЛЮК сергій', null, 9, new PersonNameDTO('Павлюк', 'Сергій', 'Петрович')),
                new PlayerMappingDTO('Петренко Іван', 'А', 3, null),
                new PlayerMappingDTO('Петренко Іван', 'Б', 2, null),
            ],
            $mappings,
        );
    }

    /**
     * @return list<PlayerMappingDTO>
     */
    private function readMappings(string $path): array
    {
        return new PlayerMappingReader(new CsvFileReader(), new ImportTextNormalizer())->read($path);
    }

    private function createWriter(): PlayerMappingWriter
    {
        $normalizer = new ImportTextNormalizer();

        return new PlayerMappingWriter(new PlayerMappingReader(new CsvFileReader(), $normalizer), $normalizer);
    }
}
