<?php

namespace App\Support;

use App\Models\DocumentType;
use App\Models\Folder;
use App\Services\DocumentCodeGenerator;

/**
 * Checks a document number someone typed over the generated one (document
 * types set to Override) against Settings → Document Numbering: it must have
 * the shape of the format, and its {OFFICE} and {TYPE} parts must be the code
 * of an office and of a document type that exist. GAO-MEMO-2026-0007 passes
 * when there is an office GAO and a type MEMO; XYZ-MEMO-2026-0007 does not.
 *
 * The codes are matched as a whole against the list rather than split on the
 * dashes, because a code may itself hold a dash (HR-2).
 */
class DocumentNumberLookup
{
    /** A code as Abbreviation::clean() stores it, while we do not know which one. */
    private const ANY_CODE = '[A-Za-z0-9-]+?';

    /** @var array<int, string>|null */
    private ?array $officeCodes = null;

    /** @var array<int, string>|null */
    private ?array $typeCodes = null;

    /**
     * Why this number is not a valid document number, or null when it is.
     * With the format cleared (random numbers) there is nothing to check.
     */
    public function problem(string $number, ?string $format = null): ?string
    {
        $number = trim($number);
        $format ??= DocumentCodeGenerator::numberingFormat();

        if ($format === '' || $number === '') {
            return null;
        }

        $offices = $this->officeCodes();
        $types   = $this->typeCodes();

        if ($this->matches($format, $number, $offices, $types)) {
            return null;
        }

        $parts = $this->parts($format, $number);

        if ($parts === null) {
            return 'This does not follow the numbering format ' . self::readable($format) . '.';
        }

        $officeOk = $this->matches($format, $number, $offices, null);
        $typeOk   = $this->matches($format, $number, null, $types);

        return match (true) {
            ! $officeOk && ! $typeOk => "There is no office with the code “{$parts['office']}” and no document type with the code “{$parts['type']}”.",
            ! $officeOk              => "There is no office with the code “{$parts['office']}”.",
            ! $typeOk                => "There is no document type with the code “{$parts['type']}”.",
            default                  => 'The office and document type codes do not fit the numbering format ' . self::readable($format) . '.',
        };
    }

    /** The format as people read it: {OFFICE}-{TYPE}-{YYYY}-{NNNN} → OFFICE-TYPE-YYYY-NNNN. */
    public static function readable(string $format): string
    {
        return str_replace(['{', '}'], '', $format);
    }

    /**
     * Whether the number fits the format, with {OFFICE} and {TYPE} limited to
     * the given codes (null: any code).
     *
     * @param  array<int, string>|null  $offices
     * @param  array<int, string>|null  $types
     */
    private function matches(string $format, string $number, ?array $offices, ?array $types): bool
    {
        return (bool) preg_match($this->pattern($format, $offices, $types), $number);
    }

    /**
     * The office and type codes as typed, for the message. Null when the
     * number does not even have the shape of the format.
     *
     * @return array{office: string, type: string}|null
     */
    private function parts(string $format, string $number): ?array
    {
        if (! preg_match($this->pattern($format, null, null), $number, $m)) {
            return null;
        }

        return ['office' => strtoupper($m['office'] ?? ''), 'type' => strtoupper($m['type'] ?? '')];
    }

    /**
     * @param  array<int, string>|null  $offices
     * @param  array<int, string>|null  $types
     */
    private function pattern(string $format, ?array $offices, ?array $types): string
    {
        $pieces = preg_split('/(\{(?:OFFICE|TYPE|YYYY|YY|MM|DD|N+)\})/', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        $regex = '';
        foreach ($pieces as $piece) {
            $regex .= match (true) {
                $piece === '{OFFICE}'                 => '(?<office>' . self::alternatives($offices) . ')',
                $piece === '{TYPE}'                   => '(?<type>' . self::alternatives($types) . ')',
                $piece === '{YYYY}'                   => '\d{4}',
                in_array($piece, ['{YY}', '{MM}', '{DD}'], true) => '\d{2}',
                (bool) preg_match('/^\{N+\}$/', $piece) => '\d+',
                default                               => preg_quote($piece, '~'),
            };
        }

        // J: a format may use {OFFICE} or {TYPE} twice. i: codes are stored in
        // upper case, but gao-memo-2026-0001 names the same office and type.
        return '~^(?J)' . $regex . '$~i';
    }

    /** @param  array<int, string>|null  $codes */
    private static function alternatives(?array $codes): string
    {
        if ($codes === null) {
            return self::ANY_CODE;
        }

        if ($codes === []) {
            return '(?!)';
        }

        // Longest first, so HR-2 is tried before HR.
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));

        return implode('|', array_map(fn ($c) => preg_quote($c, '~'), $codes));
    }

    /** @return array<int, string> */
    private function officeCodes(): array
    {
        return $this->officeCodes ??= Folder::all()->map->numberCode()->filter()->unique()->values()->all();
    }

    /** @return array<int, string> */
    private function typeCodes(): array
    {
        return $this->typeCodes ??= DocumentType::all()->map->numberCode()->filter()->unique()->values()->all();
    }
}
