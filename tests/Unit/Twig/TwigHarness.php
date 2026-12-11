<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Twig;

use ChamberOrchestra\CmsBundle\Twig\CmsExtension;
use ChamberOrchestra\CmsBundle\Twig\CmsRuntime;
use ChamberOrchestra\CmsBundle\Twig\CoreExtension;
use ChamberOrchestra\CmsBundle\Twig\PhoneExtension;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Extension\YamlExtension;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The real templates of the bundle in a bare Twig: only what a page of the application provides (routing, assets, intl, the menu) is a stub.
 */
final class TwigHarness
{
    /** @var array<string, true> the functions and filters that no extension provides and the stubs answered for (a removed Twig API must not hide behind them) */
    public static array $stubbed = [];

    public static function create(): Environment
    {
        $views = \dirname(__DIR__, 3).'/src/Resources/views';
        $loader = new FilesystemLoader();
        $loader->addPath($views, 'ChamberOrchestraCms');
        $loader->addPath(\dirname(__DIR__, 3).'/vendor/chamber-orchestra/image-bundle/src/Resources/views', 'ChamberOrchestraImage');

        $loader->addPath(\dirname(__DIR__, 3).'/vendor/symfony/twig-bridge/Resources/views/Form');
        CmsRuntime::reset();
        CmsRuntime::configure('test');
        $twig = new Environment($loader, ['strict_variables' => false, 'autoescape' => 'html', 'cache' => false]);
        $twig->addExtension(new CmsExtension());
        $twig->addExtension(new CoreExtension());
        $twig->addExtension(new PhoneExtension());
        $twig->addExtension(new \ChamberOrchestra\CmsBundle\Twig\FileInfoExtension());
        $twig->addExtension(new YamlExtension());
        $twig->addExtension(new FormExtension());
        $twig->addExtension(new TranslationExtension(new Translator('en')));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([CmsRuntime::class => static fn () => new CmsRuntime()]));
        $twig->addExtension(new class extends AbstractExtension {
            public function getFunctions(): array
            {
                $stub = static fn (): string => '';

                return [
                    new TwigFunction('path', static fn (string $route, array $params = []): string => '/'.$route.'?'.\http_build_query($params)),
                    new TwigFunction('url', static fn (string $route, array $params = []): string => 'http://x/'.$route),
                    new TwigFunction('asset', static fn (string $path): string => '/a/'.$path),
                    new TwigFunction('logout_path', static fn (): string => '/logout'),
                    new TwigFunction('csrf_token', static fn (string $id): string => 'tok-'.$id),
                    new TwigFunction('render_menu', $stub, ['is_safe' => ['html']]),
                    new TwigFunction('render_pagination', $stub, ['is_safe' => ['html']]),
                    new TwigFunction('vite_entry_link_tags', $stub, ['is_safe' => ['html']]),
                    new TwigFunction('vite_entry_script_tags', $stub, ['is_safe' => ['html']]),
                ];
            }

            public function getFilters(): array
            {
                return [
                    new TwigFilter('humanize', static fn (string $v): string => $v),
                    new TwigFilter('format_datetime', static fn ($v, ?string $pattern = null): string => $v instanceof \DateTimeInterface ? $v->format('c') : (string) $v),
                    new TwigFilter('format_date', static fn ($v, ?string $pattern = null): string => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v),
                    new TwigFilter('format_currency', static fn ($v): string => (string) $v),
                    new TwigFilter('format_number', static fn ($v): string => (string) $v),
                ];
            }
        });

        // whatever else a page of the application provides (intl, vite, the file info...) is an empty stub
        $twig->registerUndefinedFunctionCallback(static function (string $name): TwigFunction {
            self::$stubbed['function:'.$name] = true;

            return new TwigFunction($name, static fn (): string => '', ['is_safe' => ['html']]);
        });
        $twig->registerUndefinedFilterCallback(static function (string $name): TwigFilter {
            self::$stubbed['filter:'.$name] = true;

            return new TwigFilter($name, static fn ($v = null): string => (string) $v);
        });

        return $twig;
    }
}
