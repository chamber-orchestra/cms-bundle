<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Sanitizer;

use ChamberOrchestra\CmsBundle\Sanitizer\RichTextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RichTextSanitizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dangerous(): iterable
    {
        yield 'script' => ['<p>a</p><script>alert(1)</script>', 'script'];
        yield 'event handler' => ['<img src="/a.png" onerror="alert(1)">', 'onerror'];
        yield 'javascript url' => ['<a href="javascript:alert(1)">x</a>', 'javascript:'];
        yield 'data url' => ['<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>', 'data:'];
        yield 'iframe' => ['<iframe src="https://evil.example/"></iframe>', 'iframe'];
        yield 'style attribute' => ['<p style="background:url(javascript:alert(1))">x</p>', 'style='];
        yield 'svg' => ['<svg onload="alert(1)"></svg>', 'svg'];
        yield 'form' => ['<form action="https://evil.example/"><input name="p"></form>', '<form'];
    }

    #[DataProvider('dangerous')]
    public function testDangerousMarkupIsRemoved(string $html, string $forbidden): void
    {
        self::assertStringNotContainsStringIgnoringCase($forbidden, new RichTextSanitizer()->sanitize($html));
    }

    public function testAllowedMarkupStays(): void
    {
        $html = '<h2>Title</h2><p>A <strong>bold</strong>, <em>italic</em> and <a href="https://example.com/x" title="t">a link</a>.</p>'
            .'<ul><li>one</li></ul><img src="/uploads/a.png" alt="pic"><table><tr><td>c</td></tr></table>';
        $out = new RichTextSanitizer()->sanitize($html);

        foreach (['<h2>Title</h2>', '<strong>bold</strong>', '<em>italic</em>', 'href="https://example.com/x"', '<ul><li>one</li></ul>', '<img src="/uploads/a.png" alt="pic" />', '<td>c</td>'] as $needle) {
            self::assertStringContainsString($needle, $out);
        }
    }

    public function testExternalLinkGetsNoOpener(): void
    {
        $out = new RichTextSanitizer()->sanitize('<a href="https://example.com/" target="_blank">x</a>');

        self::assertStringContainsString('rel="noopener noreferrer"', $out);
    }
}
