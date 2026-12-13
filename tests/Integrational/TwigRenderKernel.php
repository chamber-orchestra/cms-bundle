<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\CmsBundle\Twig\CmsGlobalsExtension;
use ChamberOrchestra\ImageBundle\ChamberOrchestraImageBundle;
use ChamberOrchestra\MenuBundle\ChamberOrchestraMenuBundle;
use Pentatrion\ViteBundle\PentatrionViteBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

/**
 * The kernel of the render tests: the layout of the admin (the Twig extensions of the bundle) with the real Twig of Symfony (routing, assets, translation, forms, the CSRF tokens and the sign-out URL),
 * the extras of Twig (intl) and the real menu, image and pagination bundles. Nothing of the page is a stub.
 */
final class TwigRenderKernel extends CmsKernel
{
    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new SecurityBundle();
        yield new PentatrionViteBundle();
        yield new ChamberOrchestraMenuBundle();
        yield new ChamberOrchestraImageBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('framework', [
            'secret' => 'test_secret',
            'test' => true,
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'router' => ['utf8' => true],
            'http_method_override' => false,
            'default_locale' => 'en',
            'translator' => ['default_path' => $this->getProjectDir().'/src/Resources/translations', 'fallbacks' => ['en']],
            'assets' => ['packages' => ['file' => ['base_path' => '/uploads']]],
            'form' => ['enabled' => true],
            'validation' => ['enabled' => true],
        ]);
        // the debug mode of an application: strict variables (an undefined variable of a template is an error)
        $container->extension('twig', [
            'strict_variables' => true,
            'default_path' => $this->getProjectDir().'/tests/Integrational/Twig/templates',
            'paths' => [$this->getProjectDir().'/src/Resources/views' => 'ChamberOrchestraCms'],
            'form_themes' => ['@ChamberOrchestraCms/form/layout.html.twig'],
        ]);
        $container->extension('pentatrion_vite', ['public_directory' => $this->getProjectDir().'/tests/Integrational/Twig/vite', 'build_directory' => 'build']);
        $container->extension('chamber_orchestra_menu', ['default_template' => '@ChamberOrchestraCms/menu/nav.html.twig']);
        $container->extension('chamber_orchestra_image', ['driver' => 'gd', 'filters' => ['default' => ['secret' => 'render-secret']]]);
        $container->extension('security', [
            'providers' => ['memory' => ['memory' => null]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'memory', 'logout' => ['path' => 'cms_logout']]],
        ]);
        // what the extension of the bundle registers for Twig: its extensions and runtimes (the other services of the bundle are not a part of a page)
        $services = $container->services()->defaults()->autowire()->autoconfigure()->private();
        $services->load('ChamberOrchestra\\CmsBundle\\Twig\\', $this->getProjectDir().'/src/Twig/')->exclude($this->getProjectDir().'/src/Twig/CmsGlobalsExtension.php');
        $services->set(CmsGlobalsExtension::class)->autowire(false)->args([null, null]);
        $services->alias('test.twig', 'twig')->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        parent::configureRoutes($routes);
        $routes->add('cms_logout', '/logout');
        $routes->add('cms_login', '/login')->controller('kernel::index');
        $routes->import($this->getProjectDir().'/vendor/chamber-orchestra/image-bundle/src/Resources/config/routing.php');
        foreach (['a_toggle' => '/a/{id}/toggle', 'a_copy' => '/a/{id}/copy', 'a_move' => '/a/{id}/move', 'article_update' => '/article/{id}', 'article_show' => '/article/{id}/show', 'article_index' => '/article', 'audit_restore' => '/audit/{id}/restore', 'home' => '/'] as $name => $path) {
            $routes->add($name, $path)->controller('kernel::index');
        }
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/cms_twig_'.$this->environment;
    }
}
