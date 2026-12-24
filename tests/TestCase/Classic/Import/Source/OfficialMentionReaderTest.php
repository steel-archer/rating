<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Source;

use App\Classic\Import\DTO\PersonMentionDTO;
use App\Classic\Import\Enum\MentionRole;
use App\Classic\Import\Source\OfficialMentionReader;
use App\Classic\Import\Text\ImportTextNormalizer;
use App\Tests\TemporaryDirectoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use UnexpectedValueException;

class OfficialMentionReaderTest extends TestCase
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
    public function testReadsEveryRoleOfEveryTournament(): void
    {
        $directory = $this->createTemporaryDirectory();
        file_put_contents($directory . '/tournaments.yaml', <<<'YAML'
            owner: 'Філатов Євген Сергійович'
            venue_representatives: ['Філатов Євген Сергійович', 'Євгеній Сибіряк']
            tournaments:
                -   name: 'Зимовий Major'
                    host: 'Олексій Сільвестров'
                    co_organizers: ['Євгеній Сибіряк']
                    editors:
                        1: ['Андрій Гахун']
                        2: ['Андрій Грищук', 'Тарас Вахрів']
                    game_jury: ['Євгеній Сибіряк', 'Олексій Сільвестров']
                    appeal_jury: ['Дмитро Шевляков']
                -   name: 'Без людей'
            YAML);

        $mentions = new OfficialMentionReader(new ImportTextNormalizer())->read($directory);

        self::assertEquals(
            [
                new PersonMentionDTO('Філатов Євген Сергійович', null, MentionRole::Official, 'власник'),
                new PersonMentionDTO('Філатов Євген Сергійович', null, MentionRole::Official, 'представник майданчика'),
                new PersonMentionDTO('Євгеній Сибіряк', null, MentionRole::Official, 'представник майданчика'),
                new PersonMentionDTO('Олексій Сільвестров', null, MentionRole::Official, 'Зимовий Major: ведучий'),
                new PersonMentionDTO('Євгеній Сибіряк', null, MentionRole::Official, 'Зимовий Major: співорганізатор'),
                new PersonMentionDTO('Євгеній Сибіряк', null, MentionRole::Official, 'Зимовий Major: ігрове журі'),
                new PersonMentionDTO('Олексій Сільвестров', null, MentionRole::Official, 'Зимовий Major: ігрове журі'),
                new PersonMentionDTO('Дмитро Шевляков', null, MentionRole::Official, 'Зимовий Major: апеляційне журі'),
                new PersonMentionDTO('Андрій Гахун', null, MentionRole::Official, 'Зимовий Major: редактор, тур 1'),
                new PersonMentionDTO('Андрій Грищук', null, MentionRole::Official, 'Зимовий Major: редактор, тур 2'),
                new PersonMentionDTO('Тарас Вахрів', null, MentionRole::Official, 'Зимовий Major: редактор, тур 2'),
            ],
            $mentions,
        );
    }

    /**
     * @throws RandomException
     */
    public function testMissingFileIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('File not found');

        new OfficialMentionReader(new ImportTextNormalizer())->read($this->createTemporaryDirectory());
    }

    /**
     * @throws RandomException
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidYamlIsRejected(string $yaml, string $expectedMessage): void
    {
        $directory = $this->createTemporaryDirectory();
        file_put_contents($directory . '/tournaments.yaml', $yaml);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        new OfficialMentionReader(new ImportTextNormalizer())->read($directory);
    }

    /**
     * @return iterable<string, array{yaml: string, expectedMessage: string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'a tournament without a name' => [
            'yaml' => "tournaments:\n    -   host: 'А Б'\n",
            'expectedMessage' => 'every tournament needs a name',
        ];

        yield 'editors that are not a map' => [
            'yaml' => "tournaments:\n    -   name: 'T'\n        editors: 'А Б'\n",
            'expectedMessage' => 'must be a map of tours',
        ];

        yield 'a person that is not a name' => [
            'yaml' => "tournaments:\n    -   name: 'T'\n        game_jury: [1, 2]\n",
            'expectedMessage' => 'must contain names',
        ];
    }
}
