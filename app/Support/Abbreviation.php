<?php

namespace App\Support;

/**
 * The short code an office or document type stands for in a document number
 * when an admin has not typed one: "General Administration Office" → GAO,
 * "Office of Legal Affairs" → OLA, a one-word name such as "Memo" → MEMO.
 */
class Abbreviation
{
    private const SMALL_WORDS = ['OF', 'AND', 'THE', 'FOR', 'OR', 'IN', 'ON', 'A', 'AN', 'TO', 'AT', 'BY'];

    public static function from(?string $name): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', (string) $name, -1, PREG_SPLIT_NO_EMPTY);

        if (! $words) {
            return '';
        }

        if (count($words) === 1) {
            return strtoupper(substr($words[0], 0, 10));
        }

        $significant = array_filter($words, fn ($w) => ! in_array(strtoupper($w), self::SMALL_WORDS, true)) ?: $words;

        return strtoupper(substr(implode('', array_map(
            fn ($w) => ctype_digit($w) ? $w : $w[0],
            $significant,
        )), 0, 20));
    }

    /** An admin-typed code as it is stored: upper case, letters, digits and dashes. */
    public static function clean(?string $code): ?string
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) $code));

        return $code === '' ? null : $code;
    }
}
