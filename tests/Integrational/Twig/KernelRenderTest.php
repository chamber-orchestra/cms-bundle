<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Twig;

use ChamberOrchestra\MenuBundle\Menu\MenuBuilder;
use ChamberOrchestra\MenuBundle\Navigation\ClosureNavigation;
use ChamberOrchestra\PaginationBundle\Pagination\View\PaginationView;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Tests\Integrational\Entity\TestSortArticle;
use Tests\Integrational\TwigRenderKernel;
use Twig\Environment;

/**
 * The templates of the admin rendered by the real Twig of a Symfony kernel (routing, assets, translation, forms, CSRF, sign-out URL, intl, the menu, image and
 * pagination bundles): what an application gets. The same scenarios run on the stable Twig 3 and on the Twig 4 beta (see README, "Twig").
 */
final class KernelRenderTest extends KernelTestCase
{
    private const string EVIL = '<img src=x onerror=alert(1)>';

    protected static function getKernelClass(): string
    {
        return TwigRenderKernel::class;
    }

    private function twig(): Environment
    {
        \ChamberOrchestra\CmsBundle\Twig\CmsRuntime::reset();
        \ChamberOrchestra\CmsBundle\Twig\CmsRuntime::configure('test');
        self::bootKernel(['environment' => 'test', 'debug' => true]);
        $container = self::getContainer();
        $request = Request::create('/article?page=2&q='.\rawurlencode(self::EVIL));
        $request->attributes->set('_route', 'article_index');
        $request->attributes->set('_route_params', []);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);

        // the pages of the admin are the pages of a signed-in administrator
        $admin = new class implements UserInterface {
            public string $systemName = 'Admin <b>name</b>';

            public function getRoles(): array
            {
                return ['ROLE_ADMIN'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'admin';
            }
        };
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        /** @var Environment $twig */
        $twig = $container->get('test.twig');

        return $twig;
    }

    private static function page(Environment $twig, array $context = []): string
    {
        $entity = new class {
            public string $id = '7';
            public bool $enabled = true;
            public string $title = '<img src=x onerror=alert(1)>';
            public \DateTimeImmutable $createdAt;

            public function __construct()
            {
                $this->createdAt = new \DateTimeImmutable('2026-01-02 03:04:05 UTC');
            }
        };
        $nav = new ClosureNavigation(static function (MenuBuilder $b): void {
            $b->add('evil', ['label' => '<i class="fa-x"></i>Evil', 'route' => 'article_index', 'attr' => ['title' => '"><script>alert(3)</script>']]);
            $b->add('home', ['label' => 'Home', 'route' => 'home']);
        });
        $pagination = new PaginationView();
        $pagination->vars = ['current' => 2, 'pagesCount' => 9, 'elementsCount' => 85, 'start' => 1, 'end' => 5, 'previous' => 1, 'next' => 3, 'pages' => [1, 2, 3, 4, 5], 'parameter' => 'page'];

        return $twig->render('@ChamberOrchestraCms/crud/index.html.twig', $context + [
            'title' => 'Articles & <b>co</b>',
            'translation_domain' => 'cms',
            'label_format' => '%name%',
            'alias' => [],
            'parent' => null,
            'parent_entity_label' => null,
            'parent_entity_title' => null,
            'breadcrumbs' => [],
            'delete_form' => null,
            'update' => ['route' => 'article_update', 'route_params' => []],
            'export' => null,
            'entries' => null,
            'bulk_nav' => null,
            'bulk_operation_form' => null,
            'bulk_update_form' => null,
            'bulk_update' => null,
            'bulk_delete' => null,
            'form_themes' => [],
            'actions' => static fn (): ClosureNavigation => new ClosureNavigation(static function (MenuBuilder $b): void {
                $b->add('edit', ['label' => '<i>edit</i>', 'route' => 'article_update', 'route_params' => ['id' => 7], 'attr' => ['title' => '"><script>alert(4)</script>']]);
            }),
            'order_by' => [],
            'primary' => null,
            'entities' => [$entity],
            'fields' => ['title' => [], 'createdAt' => []],
            'formats' => [],
            'class' => TestSortArticle::class,
            'toggle' => ['route' => 'a_toggle', 'route_params' => []],
            'copy' => ['route' => 'a_copy', 'route_params' => []],
            'move' => ['route' => 'a_move', 'route_params' => []],
            'nav' => $nav,
            'pagination' => $pagination,
        ]);
    }

    public function testListPageRendersWithTheRealExtensions(): void
    {
        $twig = $this->twig();
        $html = self::page($twig);

        // routing: path() of the routes of the kernel; the CSRF token is a real one of the session
        self::assertStringContainsString('action="/a/7/toggle"', $html);
        /** @var CsrfTokenManagerInterface $csrf */
        $csrf = self::getContainer()->get('test.csrf_token_manager');
        self::assertSame(1, \preg_match('#action="/a/7/toggle"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"#', $html, $toggle));
        self::assertTrue($csrf->isTokenValid(new CsrfToken('cms_toggle', $toggle[1])));
        self::assertSame(1, \preg_match('#data-token="([^"]+)"#', $html, $move));
        self::assertTrue($csrf->isTokenValid(new CsrfToken('cms_move', $move[1])));
        // the sign-out URL of the security bundle, the intl filters of Twig, the translations of the bundle
        self::assertStringContainsString('/logout', $html);
        self::assertMatchesRegularExpression('#<time class="small text-nowrap" datetime="2026-01-02T03:04:05\+00:00">[^<]*2026[^<]*</time>#', $html);
        // the pagination bundle with the template of the admin: the links of the real router keep the query string, encoded
        self::assertStringContainsString('<nav class="text-center pagination-container', $html);
        self::assertMatchesRegularExpression('#href="/article\?page=3&amp;q=%3Cimg#', $html);
        // the menu bundle: the items of the navigation are rendered by the real render_menu()
        self::assertStringContainsString('Home', $html);
    }

    public function testEveryValueIsEscapedWhateverTheTwigVersion(): void
    {
        $html = self::page($this->twig());

        foreach (['<img src=x', '<script>alert', 'onerror=alert(1)>'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        // the label of a menu item is the markup of the application (an icon and a text): it stays HTML; the attributes of the item are text
        self::assertStringContainsString('<i class="fa-x"></i>Evil', $html);
        self::assertStringContainsString('title="&quot;&gt;&lt;script&gt;alert(3)&lt;/script&gt;"', $html);
        // the page is one document: nothing of the markup of the layout was escaped into text
        self::assertStringStartsWith('<!doctype html>', $html);
        self::assertStringNotContainsString('&lt;div class=&quot;cms-shell', $html);
        self::assertStringNotContainsString('&lt;form method', $html);
    }

    public function testMenuAndBreadcrumbTemplatesRenderTheNavigation(): void
    {
        $twig = $this->twig();
        $nav = new ClosureNavigation(static function (MenuBuilder $b): void {
            $b->add('evil', ['label' => '<b>x</b>', 'route' => 'article_index', 'attr' => ['data-x' => '"><script>alert(5)</script>']]);
        });

        foreach (['nav', 'nav_head', 'sidebar', 'actions'] as $name) {
            $html = $twig->createTemplate('{{ render_menu(nav, "@ChamberOrchestraCms/menu/'.$name.'.html.twig") }}')->render(['nav' => $nav]);
            self::assertStringNotContainsString('<script', $html, $name);
            self::assertStringNotContainsString('&lt;a ', $html, $name);
        }
    }

    public function testFormThemeRendersTheFormWithEscapedValues(): void
    {
        $twig = $this->twig();
        /** @var FormFactoryInterface $factory */
        $factory = self::getContainer()->get('test.form_factory');
        $form = $factory->createBuilder(FormType::class, ['title' => self::EVIL])
            ->add('title', TextType::class, ['label' => '<b>Title</b>', 'help' => '<i>help</i>', 'attr' => ['placeholder' => '"><script>alert(1)</script>']])
            ->getForm();
        $html = $twig->createTemplate('{{ form_start(form) }}{{ form_row(form.title) }}{{ form_end(form) }}')->render(['form' => $form->createView()]);

        self::assertStringContainsString('<form', $html);
        self::assertStringContainsString('<input', $html);
        foreach (['<img src=x', '<script>alert', '<b>Title</b>'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function formIdCases(): iterable
    {
        yield 'form_attr true' => [['form_attr' => true], [], 'form_post'];
        yield 'string identifier' => [['form_attr' => 'my-form'], [], 'my-form'];
        yield 'explicit attr.id' => [['form_attr' => true, 'attr' => ['id' => 'explicit']], [], 'explicit'];
        yield 'nested descendant form_attr' => [[], ['form_attr' => true], 'form_post'];
    }

    /**
     * @param array<string, mixed> $rootOptions
     * @param array<string, mixed> $childOptions
     */
    #[DataProvider('formIdCases')]
    public function testFormStartIdMatchesTheFormAttrOfTheFields(array $rootOptions, array $childOptions, string $expected): void
    {
        $twig = $this->twig();
        /** @var FormFactoryInterface $factory */
        $factory = self::getContainer()->get('test.form_factory');
        $form = $factory->createNamedBuilder('post', FormType::class, null, $rootOptions)
            ->add('title', TextType::class, $childOptions)
            ->getForm();
        $html = $twig->createTemplate('{{ form_start(form, {attr: {"data-type": "manual"}}) }}{{ form_widget(form.title) }}{{ form_end(form, {render_rest: false}) }}')->render(['form' => $form->createView()]);

        self::assertStringContainsString(' id="'.$expected.'"', \explode('>', $html, 2)[0]);
        self::assertStringContainsString('data-type="manual"', $html);
        self::assertStringContainsString(' form="'.$expected.'"', $html);
    }

    public function testFormStartKeepsTheNameIdWithoutFormAttr(): void
    {
        $twig = $this->twig();
        /** @var FormFactoryInterface $factory */
        $factory = self::getContainer()->get('test.form_factory');
        $form = $factory->createNamedBuilder('post')->add('title', TextType::class)->getForm();
        $html = $twig->createTemplate('{{ form_start(form) }}{{ form_widget(form.title) }}')->render(['form' => $form->createView()]);

        self::assertStringContainsString(' id="post"', \explode('>', $html, 2)[0]);
        self::assertStringNotContainsString(' form="', $html);
    }

    public function testImageMacroRendersWithTheRealAssetsAndImageBundle(): void
    {
        $twig = $this->twig();
        $html = $twig->createTemplate(
            '{% import "@ChamberOrchestraImage/macro/image.html.twig" as image %}{{ image.fit(src, 100, 50, {alt: alt}) }}{{ image.fill(src, 100, 50, {alt: alt}) }}<i {{ image.css_fit(src, 10, 10) }}></i>'
        )->render(['src' => 'a/b c.jpg', 'alt' => self::EVIL]);

        self::assertSame(2, \substr_count($html, '<picture'));
        self::assertStringContainsString('src="/_media/default/', $html);
        self::assertStringContainsString('alt="&lt;img src=x onerror=alert(1)&gt;"', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('--bg-url:', $html);
    }

    public function testImageMacroWithoutTheOptionalAttributes(): void
    {
        $html = $this->twig()->createTemplate('{% import "@ChamberOrchestraImage/macro/image.html.twig" as image %}{{ image.fit(src, 100, 50) }}{{ image.fill(src, 100, 50) }}')->render(['src' => 'a.jpg']);

        self::assertSame(2, \substr_count($html, '<picture'));
    }

    /**
     * `title` and `placeholder` of the attributes are translated (the macro reads `translation_domain` of its own scope: nothing, the default domain).
     */
    public function testImageMacroTranslatesTheTitleAttribute(): void
    {
        $html = $this->twig()->createTemplate('{% import "@ChamberOrchestraImage/macro/image.html.twig" as image %}{{ image.fit(src, 100, 50, {title: title}) }}')->render(['src' => 'a.jpg', 'title' => self::EVIL]);

        self::assertStringContainsString('title="&lt;img src=x onerror=alert(1)&gt;"', $html);
    }

    public function testHtmlAttributesMacroTranslatesTheTitleAttribute(): void
    {
        $html = $this->twig()->createTemplate('{% import "@ChamberOrchestraCms/macro/html.html.twig" as html %}<i {{ html.attributes({title: "common.copy", class: cls, hidden: true, disabled: false}) }}></i>')->render(['cls' => '"><script>alert(1)</script>']);

        self::assertStringContainsString('title="common.copy"', $html); // the default domain has no such key
        self::assertStringContainsString('title="Copy"', $this->twig()->createTemplate('{% import "@ChamberOrchestraCms/macro/html.html.twig" as html %}<i {{ html.attributes({title: "common.copy"}, "cms") }}></i>')->render());
        self::assertStringContainsString('hidden="hidden"', $html);
        self::assertStringNotContainsString('disabled', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testLoginPageEscapesTheError(): void
    {
        $twig = $this->twig();
        $html = $twig->render('@ChamberOrchestraCms/security/login.html.twig', ['last_username' => self::EVIL, 'error' => new \Symfony\Component\Security\Core\Exception\AuthenticationException(self::EVIL)]);

        self::assertStringNotContainsString('<img src=x', $html);
    }
}
