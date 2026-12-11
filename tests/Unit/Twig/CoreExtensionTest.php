<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Twig;

use ChamberOrchestra\CmsBundle\Twig\CoreExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CoreExtensionTest extends TestCase
{
    private function render(string $template, array $context = []): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $template]), ['autoescape' => 'html']);
        $twig->addExtension(new CoreExtension());

        return $twig->render('t', $context);
    }

    /**
     * The replacement of the `spaceless` filter (deprecated in Twig 3.12, removed in Twig 4): whitespace between tags goes, the text and the attributes stay.
     */
    public function testCompactHtmlRemovesWhitespaceBetweenTagsOnly(): void
    {
        self::assertSame(
            '<ul><li>a b</li><li>c</li></ul>',
            $this->render("{% apply cms_compact_html %}\n<ul>\n  <li>a b</li>\n  <li>c</li>\n</ul>\n{% endapply %}"),
        );
    }

    public function testCompactHtmlKeepsTheEscapingOfTheValues(): void
    {
        $html = $this->render("{% apply cms_compact_html %}<p>\n  {{ v }}\n</p>{% endapply %}", ['v' => '<script>x</script>']);

        self::assertSame('<p>&lt;script&gt;x&lt;/script&gt;</p>', \str_replace(["\n", '  '], '', $html));
        self::assertStringNotContainsString('<script>', $html);
    }
}
