<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Generator;

use ChamberOrchestra\CmsBundle\Generator\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvCellTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cells(): iterable
    {
        yield 'formula' => ['=1+1', "'=1+1"];
        yield 'formula with a call' => ['=HYPERLINK("http://evil","x")', "'=HYPERLINK(\"http://evil\",\"x\")"];
        yield 'plus' => ['+7 999 123-45-67', "'+7 999 123-45-67"];
        yield 'minus' => ['-cmd|calc', "'-cmd|calc"];
        yield 'at' => ['@SUM(1)', "'@SUM(1)"];
        yield 'tab' => ["\t=1", "'\t=1"];
        yield 'carriage return' => ["\r=1", "'\r=1"];
        yield 'space then formula' => [' =1+1', "' =1+1"];
        yield 'plain text' => ['Hello', 'Hello'];
        yield 'text with an equals inside' => ['a=b', 'a=b'];
        yield 'unicode' => ['Привет, мир ✓', 'Привет, мир ✓'];
        yield 'unicode after a plus is a formula' => ['+Привет', "'+Привет"];
        yield 'integer' => ['42', '42'];
        yield 'negative number' => ['-12', '-12'];
        yield 'decimal' => ['-12.50', '-12.50'];
        yield 'signed decimal comma' => ['+3,5', '+3,5'];
        yield 'exponent' => ['-1.5e10', '-1.5e10'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('cells')]
    public function testCell(string $value, string $expected): void
    {
        self::assertSame($expected, CsvCell::safe($value));
    }

    public function testNumbersAndNullStayWhatTheyAre(): void
    {
        self::assertSame(-5, CsvCell::safe(-5));
        self::assertSame(1.5, CsvCell::safe(1.5));
        self::assertNull(CsvCell::safe(null));
    }

    public function testCsvEscapingIsLeftToFputcsv(): void
    {
        $out = \fopen('php://memory', 'w+');
        \fputcsv($out, [CsvCell::safe('=a;"b"'), CsvCell::safe("two\nlines")], ';', '"', '\\');
        \rewind($out);

        self::assertSame("\"'=a;\"\"b\"\"\";\"two\nlines\"\n", \stream_get_contents($out));
    }
}
