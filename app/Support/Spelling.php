<?php

namespace App\Support;

/**
 * Tells a typing mistake from another name, for the lookup.
 */
class Spelling
{
    /**
     * Shorter text has too few letters to guess from.
     */
    private const int MIN_LENGTH = 4;

    /**
     * From this length on, the text may have two mistakes instead of one.
     */
    private const int LONG = 8;

    /**
     * Whether the text is long enough to look for names it could be a misspelling of.
     */
    public static function canGuessFrom(string $text): bool
    {
        return mb_strlen($text) >= self::MIN_LENGTH;
    }

    /**
     * How many typing mistakes turn the text into one of the names, into one word of a name, or into a name
     * written without spaces and other separators ("grimhex" for "Grim HEX"). Null when it takes more than the
     * text's length allows, which makes it another name and not a mistake.
     */
    public static function mistakes(string $text, string ...$names): ?int
    {
        if (! self::canGuessFrom($text)) {
            return null;
        }

        $text = mb_strtolower($text);
        $allowed = mb_strlen($text) < self::LONG ? 1 : 2;
        $fewest = $allowed + 1;

        foreach ($names as $name) {
            $name = mb_strtolower($name);
            $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach (array_unique([$name, implode('', $words), ...$words]) as $candidate) {
                $fewest = min($fewest, self::distance($text, $candidate, $allowed));
            }
        }

        return $fewest <= $allowed ? $fewest : null;
    }

    /**
     * How many letters have to be added, left out or replaced to turn one text into the other. Two neighbouring
     * letters in the wrong order count as one mistake, because that is the commonest one. Texts whose lengths
     * differ by more than the limit are not compared: they are further apart than the limit anyway.
     */
    private static function distance(string $one, string $other, int $limit): int
    {
        $from = mb_str_split($one);
        $to = mb_str_split($other);

        if (abs(count($from) - count($to)) > $limit) {
            return $limit + 1;
        }

        $twoRowsUp = [];
        $rowAbove = range(0, count($to));

        foreach ($from as $i => $letter) {
            $row = [$i + 1];

            foreach ($to as $j => $otherLetter) {
                $row[$j + 1] = min($rowAbove[$j + 1] + 1, $row[$j] + 1, $rowAbove[$j] + ($letter === $otherLetter ? 0 : 1));

                if ($i > 0 && $j > 0 && $letter === $to[$j - 1] && $from[$i - 1] === $otherLetter) {
                    $row[$j + 1] = min($row[$j + 1], $twoRowsUp[$j - 1] + 1);
                }
            }

            $twoRowsUp = $rowAbove;
            $rowAbove = $row;
        }

        return $rowAbove[count($to)];
    }
}
