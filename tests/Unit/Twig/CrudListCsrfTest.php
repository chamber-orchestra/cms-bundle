<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Integrational\Entity\TestSortArticle;

/**
 * The toggle and the copy are POSTs (forms with the token), the move is a POST of a script (the token is in the link).
 */
final class CrudListCsrfTest extends TestCase
{
    private function render(): string
    {
        $app = new class {
            public Request $request;

            public function __construct()
            {
                $this->request = Request::create('/');
            }
        };
        $entity = new class {
            public string $id = '7';
            public bool $enabled = true;
            public string $title = 'T';
        };

        return TwigHarness::create()->render('@ChamberOrchestraCms/crud/index.html.twig', [
            'app' => $app,
            'entities' => [$entity],
            'fields' => ['title' => []],
            'formats' => [],
            'class' => TestSortArticle::class,
            'toggle' => ['route' => 'a_toggle', 'route_params' => []],
            'copy' => ['route' => 'a_copy', 'route_params' => []],
            'move' => ['route' => 'a_move', 'route_params' => []],
        ]);
    }

    public function testToggleAndCopyAreFormsWithTheToken(): void
    {
        $html = $this->render();

        self::assertMatchesRegularExpression('#<form method="post" action="/a_toggle\?id=7"[^>]*>\s*<input type="hidden" name="_token" value="tok-cms_toggle">\s*<button type="submit"#', $html);
        self::assertMatchesRegularExpression('#<form method="post" action="/a_copy\?id=7"[^>]*>\s*<input type="hidden" name="_token" value="tok-cms_copy">#', $html);
        self::assertStringNotContainsString('<a href="/a_toggle', $html);
        self::assertStringNotContainsString('<a href="/a_copy', $html);
    }

    /**
     * The forms answer with a redirect to an HTML page: the AJAX handler of the form component (JSON envelope) must leave them to the browser.
     */
    public function testToggleAndCopyFormsAreLeftToTheBrowser(): void
    {
        $html = $this->render();

        self::assertSame(2, \preg_match_all('#<form method="post" action="/a_(?:toggle|copy)\?id=7"[^>]* data-type="manual"#', $html));
    }

    public function testMoveLinksCarryTheToken(): void
    {
        $html = $this->render();

        self::assertSame(2, \substr_count($html, 'data-token="tok-cms_move"'));
    }
}
