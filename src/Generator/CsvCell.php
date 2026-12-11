<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Generator;

/**
 * The policy of the CSV export against formula injection (a cell that a spreadsheet runs as a formula):
 *
 *  - a text cell that starts with `=`, `+`, `-`, `@`, a tab, a carriage return or a line feed (also after leading spaces) gets a `'` in front: the spreadsheet shows the text;
 *  - a number stays a number: PHP ints and floats are not touched, and a string that is only a number (`-12.50`, `+3,5`, `1e5`; a decimal of the database comes as a string)
 *    is left as it is;
 *  - everything else (Unicode, quotes, separators, line breaks inside) is not changed: the quoting is the work of `fputcsv`.
 *
 * A phone number with a plus (`+7 999...`) is text and gets the `'`: it is the price of the policy; the export of such a column can write it without the plus.
 */
final class CsvCell
{
    private const string NUMBER = '/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)(?:[eE][+-]?\d+)?$/';

    public static function safe(string|int|float|bool|null $value): string|int|float|bool|null
    {
        if (!\is_string($value) || '' === $value || 1 === \preg_match(self::NUMBER, $value)) {
            return $value;
        }

        $first = $value[0];
        if (\in_array($first, ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            return "'".$value;
        }

        // a formula after spaces: some spreadsheets and importers trim the cell
        $trimmed = \ltrim($value, " \0");
        if ($trimmed !== $value && '' !== $trimmed && \in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }
}
