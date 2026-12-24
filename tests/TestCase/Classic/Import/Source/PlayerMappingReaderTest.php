<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Source;

use App\Classic\Import\DTO\PersonNameDTO;
use App\Classic\Import\DTO\PlayerMappingDTO;
use App\Classic\Import\Source\CsvFileReader;
use App\Classic\Import\Source\PlayerMappingReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use UnexpectedValueException;

class PlayerMappingReaderTest extends TestCase
{
    use TemporaryDirectoryTrait;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectory();
        parent::tearDown();
    }

    /**
     * @param list<PlayerMappingDTO> $expected
     *
     * @throws RandomException
     */
    #[DataProvider('readProvider')]
    public function testRead(string $content, array $expected): void
    {
        $path = $this->createTemporaryDirectory() . '/player-mapping.csv';
        file_put_contents($path, $content);

        self::assertEquals($expected, $this->createReader()->read($path));
    }

    /**
     * @return iterable<string, array{content: string, expected: list<PlayerMappingDTO>}>
     */
    public static function readProvider(): iterable
    {
        yield 'a database id, "new", names and a team' => [
            'content' => "source_name,team,player_id,last_name,first_name,patronymic\n"
                . "Криволапов Валерій Ігоревич,,17,,,\n"
                . "Альбіна Кіт,Highlander,new,Кіт,Альбіна,\n"
                . "Павлюк Сергй,,NEW,Павлюк,Сергій,Петрович\n",
            'expected' => [
                new PlayerMappingDTO('Криволапов Валерій Ігоревич', null, 17, null),
                new PlayerMappingDTO('Альбіна Кіт', 'Highlander', null, new PersonNameDTO('Кіт', 'Альбіна', null)),
                new PlayerMappingDTO('Павлюк Сергй', null, null, new PersonNameDTO('Павлюк', 'Сергій', 'Петрович')),
            ],
        ];

        yield 'rows without a player_id are not decided yet and are skipped' => [
            'content' => "source_name,player_id\nПавлюк Сергій,\nПавлюк Сергй,new\n",
            'expected' => [new PlayerMappingDTO('Павлюк Сергй', null, null, null)],
        ];

        yield 'the template columns reason and candidates are ignored' => [
            'content' => "source_name,team,player_id,last_name,first_name,patronymic,reason,candidates\n"
                . "Петренко Іван,,5,,,,looks like a player in the database,Петренко Іван (id 5)\n",
            'expected' => [new PlayerMappingDTO('Петренко Іван', null, 5, null)],
        ];

        yield 'the column order and spaces do not matter' => [
            'content' => "player_id,source_name\n 5 ,  Петренко   Іван \n",
            'expected' => [new PlayerMappingDTO('Петренко Іван', null, 5, null)],
        ];

        yield 'an empty file' => [
            'content' => '',
            'expected' => [],
        ];
    }

    /**
     * @throws RandomException
     */
    public function testMissingFileMeansNoDecisions(): void
    {
        self::assertSame([], $this->createReader()->read($this->createTemporaryDirectory() . '/player-mapping.csv'));
    }

    /**
     * @throws RandomException
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidFileIsRejected(string $content, string $expectedMessage): void
    {
        $path = $this->createTemporaryDirectory() . '/player-mapping.csv';
        file_put_contents($path, $content);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $this->createReader()->read($path);
    }

    /**
     * @return iterable<string, array{content: string, expectedMessage: string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'a missing column' => [
            'content' => "name,id\nA,1\n",
            'expectedMessage' => 'header must contain "source_name" and "player_id"',
        ];

        yield 'a player_id that is not a number' => [
            'content' => "source_name,player_id\nA,abc\n",
            'expectedMessage' => 'row 2: player_id must be a positive number or "new"',
        ];

        yield 'a zero player_id' => [
            'content' => "source_name,player_id\nA,0\n",
            'expectedMessage' => 'player_id must be a positive number',
        ];

        yield 'only a last name' => [
            'content' => "source_name,player_id,last_name,first_name\nA,new,Іваненко,\n",
            'expectedMessage' => 'last_name and first_name must be given together',
        ];
    }

    private function createReader(): PlayerMappingReader
    {
        return new PlayerMappingReader(new CsvFileReader(), new ImportTextNormalizer());
    }
}
