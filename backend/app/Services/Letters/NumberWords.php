<?php

namespace App\Services\Letters;

use InvalidArgumentException;

/** Whole numbers in English words, for amounts and notice periods. (PHP's intl extension is not required.) */
final class NumberWords
{
    private const ONES = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
        'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    private const TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    private const SCALES = [1_000_000 => 'million', 1_000 => 'thousand'];

    public static function of(int $number): string
    {
        if ($number < 0 || $number > 999_999_999) {
            throw new InvalidArgumentException('Only numbers from 0 to 999,999,999 can be written in words.');
        }
        if ($number < 20) {
            return self::ONES[$number];
        }
        if ($number < 100) {
            return self::TENS[intdiv($number, 10)].($number % 10 ? '-'.self::ONES[$number % 10] : '');
        }
        if ($number < 1000) {
            return self::ONES[intdiv($number, 100)].' hundred'.($number % 100 ? ' '.self::of($number % 100) : '');
        }
        foreach (self::SCALES as $size => $name) {
            if ($number >= $size) {
                return self::of(intdiv($number, $size))." {$name}".($number % $size ? ' '.self::of($number % $size) : '');
            }
        }

        return '';
    }
}
