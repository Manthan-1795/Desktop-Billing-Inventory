<?php

declare(strict_types=1);

namespace App\Helpers;

final class AmountInWords
{
    private const ONES = [
        0 => '', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four',
        5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine',
        10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen', 14 => 'Fourteen',
        15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Thirteen', 18 => 'Eighteen', 19 => 'Nineteen',
    ];

    private const TENS = [
        2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty',
        6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety',
    ];

    public static function toIndianRupees(string|float|int $amount): string
    {
        $num = round((float) $amount, 2);
        $rupees = (int) floor($num);
        $paise = (int) round(($num - $rupees) * 100);

        if ($rupees === 0 && $paise === 0) {
            return 'Rupees Zero Only';
        }

        $parts = [];
        if ($rupees > 0) {
            $parts[] = 'Rupees ' . self::convertIndianNumber($rupees);
        }
        if ($paise > 0) {
            $parts[] = 'and Paise ' . self::convertTwoDigits($paise);
        }

        return implode(' ', $parts) . ' Only';
    }

    private static function convertIndianNumber(int $num): string
    {
        $crore = intdiv($num, 10000000);
        $num %= 10000000;
        $lakh = intdiv($num, 100000);
        $num %= 100000;
        $thousand = intdiv($num, 1000);
        $num %= 1000;
        $hundred = intdiv($num, 100);
        $rest = $num % 100;

        $words = [];
        if ($crore > 0) {
            $words[] = self::convertIndianNumber($crore) . ' Crore';
        }
        if ($lakh > 0) {
            $words[] = self::convertTwoDigits($lakh) . ' Lakh';
        }
        if ($thousand > 0) {
            $words[] = self::convertTwoDigits($thousand) . ' Thousand';
        }
        if ($hundred > 0) {
            $words[] = self::ONES[$hundred] . ' Hundred';
        }
        if ($rest > 0) {
            $words[] = self::convertTwoDigits($rest);
        }

        return trim(implode(' ', $words));
    }

    private static function convertTwoDigits(int $num): string
    {
        if ($num < 20) {
            if ($num === 17) {
                return 'Seventeen';
            }
            return self::ONES[$num] ?? '';
        }

        $ten = intdiv($num, 10);
        $one = $num % 10;
        return trim((self::TENS[$ten] ?? '') . ($one > 0 ? ' ' . self::ONES[$one] : ''));
    }
}
