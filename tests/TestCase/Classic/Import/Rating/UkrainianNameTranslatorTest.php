<?php

declare(strict_types=1);

namespace App\Tests\TestCase\Classic\Import\Rating;

use App\Classic\Import\Rating\UkrainianNameTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UkrainianNameTranslatorTest extends TestCase
{
    #[DataProvider('dataProvider')]
    public function testTranslate(string $surname, string $name, ?string $patronymic, string $expected): void
    {
        $translator = new UkrainianNameTranslator();

        $translated = trim(
            $translator->surname($surname) . ' ' . $translator->firstName($name) . ' '
            . ($patronymic === null ? '' : (string) $translator->patronymic($patronymic)),
        );

        self::assertSame($expected, $translated);
    }

    /**
     * @return iterable<string, array{string, string, string|null, string}>
     */
    public static function dataProvider(): iterable
    {
        yield 'common man' => ['Островерх', 'Евгений', 'Андреевич', 'Островерх Євген Андрійович'];
        yield 'common woman' => ['Гринченко', 'Наталья', 'Александровна', 'Гринченко Наталія Олександрівна'];
        yield 'father with a soft sign' => ['Попель', 'Алексей', 'Юрьевич', 'Попель Олексій Юрійович'];
        yield 'father Nikolay' => ['Дудник', 'Олег', 'Николаевич', 'Дудник Олег Миколайович'];
        yield 'father Mikhail' => ['Леськив', 'Михаил', 'Олегович', 'Леськів Михайло Олегович'];
        yield 'father Grigoriy' => ['Шевченко', 'Тарас', 'Григорьевич', 'Шевченко Тарас Григорович'];
        yield 'father Igor' => ['Кузнецов', 'Иван', 'Игоревич', 'Кузнецов Іван Ігорович'];
        yield 'surname with ё after a consonant' => ['Королёв', 'Игорь', null, 'Корольов Ігор'];
        yield 'surname with ё after a soft sign' => ['Воробьёв', 'Пётр', null, 'Воробйов Петро'];
        yield 'surname -ская' => ['Чайковская', 'Ольга', 'Анатольевна', 'Чайковська Ольга Анатоліївна'];
        yield 'surname with an apostrophe' => ['Лукьянова', 'Дарья', null, 'Лук\'янова Дар\'я'];
        yield 'surname -ин' => ['Фокин', 'Алла', 'Андреевна', 'Фокін Алла Андріївна'];
        yield 'surname -ев' => ['Корнев', 'Сергей', 'Сергеевич', 'Корнєв Сергій Сергійович'];
        yield 'double surname' => ['Слесаренко-Крайнова', 'Виолетта', 'Владимировна', 'Слесаренко-Крайнова Віолетта Володимирівна'];
        yield 'surname -ив' => ['Вахрив', 'Тарас', 'Зиновьевич', 'Вахрів Тарас Зіновійович'];
        yield 'no patronymic' => ['Рущак', 'Владимир', null, 'Рущак Володимир'];
    }

    public function testSkeletonIgnoresTheDifferencesOfTheTwoLanguages(): void
    {
        $translator = new UkrainianNameTranslator();

        self::assertSame($translator->skeleton('Філатов'), $translator->skeleton('Филатов'));
        self::assertSame($translator->skeleton('Лук\'янов'), $translator->skeleton('Лукьянов'));
        self::assertSame($translator->skeleton("Лук\u{02BC}янов"), $translator->skeleton('Лукьянов'));
        self::assertSame($translator->skeleton("Лук\u{00B4}янов"), $translator->skeleton('Лукьянов'));
        self::assertSame($translator->skeleton('Євген'), $translator->skeleton($translator->firstName('Евгений')));
        self::assertNotSame($translator->skeleton('Шевченко'), $translator->skeleton('Шевчук'));
    }

    public function testUnknownPatronymicFormIsNull(): void
    {
        self::assertNull(new UkrainianNameTranslator()->patronymic('Агаларов'));
    }
}
