<?php

declare(strict_types=1);

namespace App\Classic\Import\Rating;

use App\Common\Helper\NameNormalizer;

/**
 * Turns the Russian spelling of a name on rating.chgk.info into a Ukrainian one. First names and
 * patronymics are reliable (a dictionary plus rules), surnames are only a good guess: a name that is
 * not found among the people we already have should be looked through by a person.
 */
final readonly class UkrainianNameTranslator
{
    private const array FIRST_NAMES = [
        'александр' => 'Олександр', 'александра' => 'Олександра', 'алексей' => 'Олексій', 'алена' => 'Альона', 'алёна' => 'Альона', 'илона' => 'Ілона', 'ганна' => 'Ганна', 'богдана' => 'Богдана', 'назар' => 'Назар', 'орест' => 'Орест', 'янина' => 'Яніна', 'виталина' => 'Віталіна', 'эрика' => 'Ерика',
        'алина' => 'Аліна', 'алиса' => 'Аліса', 'алла' => 'Алла', 'анастасия' => 'Анастасія', 'анатолий' => 'Анатолій',
        'андрей' => 'Андрій', 'анжела' => 'Анжела', 'анжелика' => 'Анжеліка', 'анна' => 'Анна', 'антон' => 'Антон',
        'антонина' => 'Антоніна', 'артем' => 'Артем', 'артём' => 'Артем', 'артур' => 'Артур', 'арина' => 'Аріна',
        'богдан' => 'Богдан', 'борис' => 'Борис', 'вадим' => 'Вадим', 'валентин' => 'Валентин', 'валентина' => 'Валентина',
        'валерий' => 'Валерій', 'валерия' => 'Валерія', 'варвара' => 'Варвара', 'василий' => 'Василь', 'василиса' => 'Василиса',
        'вера' => 'Віра', 'вероника' => 'Вероніка', 'виктор' => 'Віктор', 'виктория' => 'Вікторія', 'виолетта' => 'Віолетта',
        'виталий' => 'Віталій', 'виталия' => 'Віталія', 'влад' => 'Влад', 'владимир' => 'Володимир', 'владислав' => 'Владислав',
        'владислава' => 'Владислава', 'всеволод' => 'Всеволод', 'вячеслав' => 'В\'ячеслав', 'галина' => 'Галина',
        'геннадий' => 'Геннадій', 'георгий' => 'Георгій', 'глеб' => 'Гліб', 'григорий' => 'Григорій', 'даниил' => 'Данило',
        'данил' => 'Данило', 'даниэль' => 'Даніель', 'дарина' => 'Дарина', 'дарья' => 'Дар\'я', 'давид' => 'Давид',
        'денис' => 'Денис', 'диана' => 'Діана', 'дмитрий' => 'Дмитро', 'евгений' => 'Євген', 'евгения' => 'Євгенія',
        'екатерина' => 'Катерина', 'елена' => 'Олена', 'елизавета' => 'Єлизавета', 'ефим' => 'Юхим', 'жанна' => 'Жанна',
        'зинаида' => 'Зінаїда', 'зиновий' => 'Зіновій', 'зоя' => 'Зоя', 'иван' => 'Іван', 'игорь' => 'Ігор', 'илья' => 'Ілля', 'инна' => 'Інна',
        'ирина' => 'Ірина', 'исаак' => 'Ісаак', 'карина' => 'Карина', 'каролина' => 'Кароліна', 'кирилл' => 'Кирило',
        'клавдия' => 'Клавдія', 'константин' => 'Костянтин', 'кристина' => 'Христина', 'ксения' => 'Ксенія', 'лариса' => 'Лариса',
        'лев' => 'Лев', 'леонид' => 'Леонід', 'леся' => 'Леся', 'лидия' => 'Лідія', 'лилия' => 'Лілія', 'лина' => 'Ліна',
        'любовь' => 'Любов', 'людмила' => 'Людмила', 'максим' => 'Максим', 'маргарита' => 'Маргарита', 'марина' => 'Марина',
        'мария' => 'Марія', 'марк' => 'Марк', 'марта' => 'Марта', 'матвей' => 'Матвій', 'михаил' => 'Михайло',
        'милана' => 'Мілана', 'мирон' => 'Мирон', 'мирослав' => 'Мирослав', 'мирослава' => 'Мирослава', 'надежда' => 'Надія',
        'наталия' => 'Наталія', 'наталья' => 'Наталія', 'нина' => 'Ніна', 'никита' => 'Микита', 'николай' => 'Микола',
        'нелли' => 'Неллі', 'оксана' => 'Оксана', 'олег' => 'Олег', 'олеся' => 'Олеся', 'ольга' => 'Ольга', 'павел' => 'Павло',
        'пётр' => 'Петро', 'петр' => 'Петро', 'полина' => 'Поліна', 'раиса' => 'Раїса', 'роберт' => 'Роберт', 'роман' => 'Роман',
        'ростислав' => 'Ростислав', 'руслан' => 'Руслан', 'руслана' => 'Руслана', 'светлана' => 'Світлана', 'святослав' => 'Святослав',
        'семен' => 'Семен', 'семён' => 'Семен', 'сергей' => 'Сергій', 'софия' => 'Софія', 'станислав' => 'Станіслав',
        'степан' => 'Степан', 'стефания' => 'Стефанія', 'татьяна' => 'Тетяна', 'тимофей' => 'Тимофій', 'тимур' => 'Тимур',
        'тарас' => 'Тарас', 'тамара' => 'Тамара', 'ульяна' => 'Уляна', 'федор' => 'Федір', 'фёдор' => 'Федір',
        'филипп' => 'Пилип', 'эдуард' => 'Едуард', 'элина' => 'Еліна', 'эмилия' => 'Емілія', 'эрик' => 'Ерік',
        'юлия' => 'Юлія', 'юрий' => 'Юрій', 'юлиан' => 'Юліан', 'яков' => 'Яків', 'ярослав' => 'Ярослав', 'ярослава' => 'Ярослава',
        'ян' => 'Ян', 'яна' => 'Яна', 'ева' => 'Єва', 'егор' => 'Єгор', 'емельян' => 'Омелян', 'эльвира' => 'Ельвіра',
        'тетяна' => 'Тетяна', 'костянтин' => 'Костянтин', 'костянтын' => 'Костянтин',
    ];

    private const array LETTERS = [
        'а' => 'а', 'б' => 'б', 'в' => 'в', 'г' => 'г', 'д' => 'д', 'ж' => 'ж', 'з' => 'з', 'й' => 'й', 'к' => 'к',
        'л' => 'л', 'м' => 'м', 'н' => 'н', 'о' => 'о', 'п' => 'п', 'р' => 'р', 'с' => 'с', 'т' => 'т', 'у' => 'у',
        'ф' => 'ф', 'х' => 'х', 'ц' => 'ц', 'ч' => 'ч', 'ш' => 'ш', 'щ' => 'щ', 'ы' => 'и', 'э' => 'е', 'ю' => 'ю',
        'я' => 'я', 'ь' => 'ь', 'ъ' => '', 'і' => 'і', 'ї' => 'ї', 'є' => 'є', 'ґ' => 'ґ',
    ];

    private const array SURNAME_ENDINGS = [
        'ский' => 'ський', 'цкий' => 'цький', 'ская' => 'ська', 'цкая' => 'цька', 'ской' => 'ський', 'цкой' => 'цький',
        'ая' => 'а', 'яя' => 'я', 'ова' => 'ова', 'ева' => 'єва', 'ёва' => 'ова', 'ина' => 'іна', 'ына' => 'ина',
        'ов' => 'ов', 'ев' => 'єв', 'ив' => 'ів', 'ёв' => 'ов', 'ин' => 'ін', 'ын' => 'ин',
        'ий' => 'ий', 'ый' => 'ий', 'ой' => 'ой', 'ых' => 'их', 'их' => 'их',
    ];

    private const string VOWELS = 'аеёиіїоуыэюяє';

    public function knowsFirstName(string $russian): bool
    {
        return isset(self::FIRST_NAMES[mb_strtolower(trim($russian))]);
    }

    public function firstName(string $russian): string
    {
        $key = mb_strtolower(trim($russian));
        if (isset(self::FIRST_NAMES[$key])) {
            return self::FIRST_NAMES[$key];
        }

        return $this->capitalize($this->transliterate($key));
    }

    /**
     * Ukrainian patronymic built from the first name of the father, null when the form is not recognised.
     */
    public function patronymic(string $russian): ?string
    {
        $value = mb_strtolower(trim($russian));
        if (preg_match('/^(.+?)(ьевич|евич|ович|ич|ьевна|евна|овна|инична|ична)$/u', $value, $matches) !== 1) {
            return null;
        }
        $feminine = str_ends_with($matches[2], 'на');
        $name = $this->firstName($this->fatherName($matches[1]));
        $lower = mb_strtolower($name);
        $base = mb_substr($lower, 0, -1);
        $result = match (true) {
            $lower === 'григорій' => $feminine ? 'григорівна' : 'григорович',
            $lower === 'микола' => $feminine ? 'миколаївна' : 'миколайович',
            $lower === 'федір' => $feminine ? 'федорівна' : 'федорович',
            $lower === 'яків' => $feminine ? 'яківна' : 'якович',
            $lower === 'ілля' => $feminine ? 'іллівна' : 'ілліч',
            str_ends_with($lower, 'й') => $base . ($feminine ? 'ївна' : 'йович'),
            str_ends_with($lower, 'о') => $base . ($feminine ? 'івна' : 'ович'),
            str_ends_with($lower, 'ь') => $feminine ? $base . 'івна' : $lower . 'ович',
            str_ends_with($lower, 'а') || str_ends_with($lower, 'я') => $base . ($feminine ? 'івна' : 'ович'),
            default => $lower . ($feminine ? 'івна' : 'ович'),
        };

        return $this->capitalize($result);
    }

    public function surname(string $russian): string
    {
        $parts = explode('-', trim($russian));

        return implode('-', array_map($this->surnamePart(...), $parts));
    }

    /**
     * A key that does not change between the Russian and the Ukrainian spelling of the same name.
     */
    public function skeleton(string $text): string
    {
        $text = mb_strtolower(NameNormalizer::normalizeApostrophes($text) ?? '');
        $text = strtr($text, [
            'ё' => 'е', 'є' => 'е', 'э' => 'е', 'ы' => 'и', 'і' => 'и', 'ї' => 'и', 'й' => 'и', 'ґ' => 'г',
            'ь' => '', 'ъ' => '', "'" => '', '-' => '', ' ' => '',
        ]);

        return $text;
    }

    private function surnamePart(string $part): string
    {
        $lower = mb_strtolower($part);
        foreach (self::SURNAME_ENDINGS as $russian => $ukrainian) {
            if (mb_strlen($lower) > mb_strlen($russian) && str_ends_with($lower, $russian)) {
                $root = mb_substr($lower, 0, mb_strlen($lower) - mb_strlen($russian));
                if (str_starts_with($russian, 'ё')) {
                    // After a vowel "ё" is "йо", after a consonant "ьо".
                    $afterSoftSign = str_ends_with($root, 'ь');
                    if ($afterSoftSign) {
                        $root = mb_substr($root, 0, -1);
                    }
                    $afterVowel = $afterSoftSign || mb_strpos(self::VOWELS, mb_substr($root, -1)) !== false;
                    $ukrainian = ($afterVowel ? 'й' : 'ь') . $ukrainian;
                }

                return $this->capitalize($this->transliterate($root) . $ukrainian);
            }
        }

        return $this->capitalize($this->transliterate($lower));
    }

    /**
     * Russian first name of the father reconstructed from the stem of a patronymic.
     */
    private function fatherName(string $stem): string
    {
        $irregular = ['михайл' => 'михаил', 'яковл' => 'яков', 'павл' => 'павел', 'петр' => 'пётр', 'илья' => 'илья', 'иль' => 'илья', 'никит' => 'никита'];
        if (isset($irregular[$stem])) {
            return $irregular[$stem];
        }
        foreach ([$stem, $stem . 'й', $stem . 'ь', $stem . 'ий', $stem . 'ей', $stem . 'а', $stem . 'я'] as $candidate) {
            if (isset(self::FIRST_NAMES[$candidate])) {
                return $candidate;
            }
        }

        return $stem;
    }

    private function transliterate(string $lower): string
    {
        $result = '';
        $previous = '';
        $letters = mb_str_split($lower);
        foreach ($letters as $position => $letter) {
            $next = $letters[$position + 1] ?? '';
            $atWordStart = $previous === '' || $previous === '-' || $previous === ' ';
            $afterVowel = $previous !== '' && mb_strpos(self::VOWELS, $previous) !== false;
            $result .= match (true) {
                $letter === 'е' => $atWordStart || $afterVowel || $previous === 'ь' ? 'є' : 'е',
                $letter === 'ё' && in_array($previous, ['ж', 'ч', 'ш', 'щ'], true) => 'о',
                $letter === 'ё' => $atWordStart || $afterVowel ? 'йо' : 'ьо',
                $letter === 'и' => $atWordStart ? 'і' : ($afterVowel ? 'ї' : 'и'),
                // "ье", "ья", "ью" after a hard consonant is an apostrophe in Ukrainian ("Лук'янов").
                $letter === 'ь' && in_array($next, ['я', 'ю', 'е', 'ё'], true) && mb_strpos('бпвмфркгх', $previous) !== false => "'",
                default => self::LETTERS[$letter] ?? $letter,
            };
            $previous = $letter;
        }

        return $result;
    }

    private function capitalize(string $value): string
    {
        return mb_strtoupper(mb_substr($value, 0, 1)) . mb_substr($value, 1);
    }
}
