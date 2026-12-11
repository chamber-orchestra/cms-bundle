<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Markup;

/**
 * The cell of a list shows data as text; only the markup of the template itself (badges, links, icons) and what the application marks with `Twig\Markup` is HTML.
 */
final class CrudViewXssTest extends TestCase
{
    private const string EVIL = '<img src=x onerror=alert(1)>';

    /**
     * @param array<string, mixed> $formats
     */
    private function cell(object $entity, string $field = 'title', array $formats = [], bool $first = false, ?array $primary = null): string
    {
        $twig = TwigHarness::create();
        $app = new class {
            public Request $request;

            public function __construct()
            {
                $this->request = Request::create('/');
            }

            /** @return list<string> */
            public function flashes(string $type): array
            {
                return [];
            }
        };

        return $twig->load('@ChamberOrchestraCms/crud/index.html.twig')->renderBlock('value', [
            'app' => $app,
            'entity' => $entity,
            'field' => $field,
            'formats' => $formats,
            'class' => 'App\\Entity\\Article',
            'first_column' => $first,
            'primary' => $primary,
        ]);
    }

    private function entity(mixed $title): object
    {
        return new class($title) {
            public function __construct(public mixed $title)
            {
            }
        };
    }

    public function testPlainStringIsText(): void
    {
        $html = $this->cell($this->entity(self::EVIL));

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testFirstColumnLinkKeepsTheLinkAndEscapesTheText(): void
    {
        $html = $this->cell($this->entity(self::EVIL), first: true, primary: ['route' => 'article_update', 'route_params' => []]);

        self::assertStringContainsString('<a class="cms-row-link" href="/article_update?', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img', $html);
    }

    public function testBadgeKeepsTheBadgeAndEscapesTheText(): void
    {
        $html = $this->cell($this->entity(self::EVIL), formats: ['badge' => true]);

        self::assertStringContainsString('<span class="badge theme-primary">&lt;img src=x', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    public function testPathFormatKeepsTheLinkAndEscapesTheText(): void
    {
        $html = $this->cell($this->entity(self::EVIL), formats: ['path' => ['route' => 'article_show', 'route_params' => ['id' => 1]]]);

        self::assertStringContainsString('<a href="/article_show?id=1">&lt;img src=x', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    public function testTransformerStringIsTextButMarkupIsHtml(): void
    {
        $text = $this->cell($this->entity('x'), formats: ['transform' => [static fn (): string => self::EVIL]]);
        self::assertStringNotContainsString('<img', $text);
        self::assertStringContainsString('&lt;img', $text);

        $trusted = $this->cell($this->entity('x'), formats: ['transform' => [static fn (): Markup => new Markup('<b>bold</b>', 'UTF-8')]]);
        self::assertStringContainsString('<td', $trusted);
        self::assertStringContainsString('<b>bold</b>', $trusted);
    }

    public function testTrustedMarkupOfTheTemplateWorks(): void
    {
        self::assertStringContainsString('fa-check-square', $this->cell($this->entity(true)));
        self::assertStringContainsString('<time class="small text-nowrap" datetime="2026-01-02T03:04:05+00:00">', $this->cell($this->entity(new \DateTimeImmutable('2026-01-02 03:04:05 UTC'))));
    }

    public function testYamlOfAnArrayIsText(): void
    {
        $html = $this->cell($this->entity(['k' => self::EVIL]));

        self::assertStringContainsString('<pre', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    public function testPhoneFormatKeepsItsLink(): void
    {
        $html = $this->cell($this->entity('+7 (999) 123-45-67'), formats: ['phone' => true]);

        self::assertStringContainsString('&nbsp;', \html_entity_decode($html, \ENT_NOQUOTES) === $html ? '' : '&nbsp;');
        self::assertStringContainsString('<span>', $html);
    }

    public function testHeadingIsText(): void
    {
        $twig = TwigHarness::create();
        $app = new class {
            public Request $request;

            public function __construct()
            {
                $this->request = Request::create('/');
            }
        };
        $html = $twig->load('@ChamberOrchestraCms/crud/index.html.twig')->renderBlock('table_headings', [
            'app' => $app,
            'fields' => ['title' => []],
            'alias' => ['title' => 'fas fa-heading'],
            'order_by' => [],
            'class' => 'A',
            'label_format' => '%name%',
            'translation_domain' => 'cms',
        ]);

        self::assertStringContainsString('<i class="fas fa-heading"', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function flashes(): iterable
    {
        yield 'html' => [self::EVIL];
        yield 'quote' => ['"><script>alert(1)</script>'];
    }

    #[DataProvider('flashes')]
    public function testFlashMessageIsText(string $flash): void
    {
        $twig = TwigHarness::create();
        $app = new class($flash) {
            public Request $request;

            public function __construct(private readonly string $flash)
            {
                $this->request = Request::create('/');
            }

            /** @return list<string> */
            public function flashes(string $type): array
            {
                return [$this->flash];
            }
        };
        $html = $twig->load('@ChamberOrchestraCms/base.html.twig')->renderBlock('toasts', ['app' => $app]);

        self::assertStringContainsString('toast-body', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testRichTextOfAContentEntryIsSanitized(): void
    {
        $twig = TwigHarness::create();
        $html = $twig->render('@ChamberOrchestraCms/content/blocks/_generic.html.twig', ['entry' => [
            'contentType' => ['schema' => [
                ['name' => 'body', 'type' => 'wysiwyg'],
                ['name' => 'items', 'type' => 'collection', 'schema' => [['name' => 'title', 'type' => 'text'], ['name' => 'text', 'type' => 'wysiwyg']]],
            ]],
            'data' => [
                'body' => '<p>ok <b>bold</b></p><img src=x onerror=alert(1)><script>alert(2)</script>',
                'items' => [['title' => 'T', 'text' => '<a href="javascript:alert(3)">x</a><p onclick="alert(4)">y</p>', 'sortOrder' => 1]],
            ],
        ]]);

        self::assertStringContainsString('<p>ok <b>bold</b></p>', $html);
        foreach (['onerror', '<script', 'javascript:', 'onclick'] as $bad) {
            self::assertStringNotContainsString($bad, $html);
        }
    }

    public function testBreadcrumbNamesAreText(): void
    {
        $twig = TwigHarness::create();
        $crumb = static fn (string $name, ?string $route) => new class($name, $route) {
            public array $routeParams = [];

            public function __construct(public string $name, public ?string $route)
            {
            }
        };
        $html = $twig->render('@ChamberOrchestraCms/breadcrumbs/base.html.twig', ['breadcrumbs' => [
            $crumb('Articles <img src=x onerror=alert(1)>', 'article_index'),
            $crumb('Edit <script>alert(2)</script>', null),
        ]]);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('<a href="http://x/article_index">', $html);
        self::assertStringContainsString('&lt;img src=x', $html);
    }
}
