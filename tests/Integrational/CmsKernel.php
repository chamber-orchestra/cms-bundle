<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\DoctrineClockBundle\ChamberOrchestraDoctrineClockBundle;
use ChamberOrchestra\DoctrineExtensionsBundle\ChamberOrchestraDoctrineExtensionsBundle;
use ChamberOrchestra\DoctrineSortBundle\ChamberOrchestraDoctrineSortBundle;
use ChamberOrchestra\MetadataBundle\ChamberOrchestraMetadataBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The kernel of the tests of the controllers: the entities of the bundle and the sort, clock and soft delete extensions they use, sessions and CSRF protection.
 */
final class CmsKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new DoctrineBundle(),
            new ChamberOrchestraMetadataBundle(),
            new ChamberOrchestraDoctrineExtensionsBundle(),
            new ChamberOrchestraDoctrineClockBundle(),
            new ChamberOrchestraDoctrineSortBundle(),
            new \ChamberOrchestra\FileBundle\ChamberOrchestraFileBundle(),
            new \ChamberOrchestra\DoctrineSlugBundle\ChamberOrchestraDoctrineSlugBundle(),
            new \ChamberOrchestra\PaginationBundle\ChamberOrchestraPaginationBundle(),
        ];
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test_secret',
            'test' => true,
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'router' => ['utf8' => true],
            'http_method_override' => false,
        ]);
        $dbUrl = $_ENV['CMS_BUNDLE_TEST_DB_URL'] ?? $_SERVER['CMS_BUNDLE_TEST_DB_URL'] ?? null;
        $container->extension('doctrine', [
            'dbal' => null !== $dbUrl ? ['url' => $dbUrl] : ['driver' => 'pdo_pgsql', 'host' => '/var/run/postgresql', 'dbname' => 'cms_bundle_test', 'user' => \get_current_user(), 'server_version' => '17'],
            'orm' => [
                'filters' => [\ChamberOrchestra\DoctrineExtensionsBundle\Filter\SoftDeleteFilter::class => ['class' => \ChamberOrchestra\DoctrineExtensionsBundle\Filter\SoftDeleteFilter::class, 'enabled' => false]],
                'mappings' => [
                    'Tests' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/tests/Integrational/Entity', 'prefix' => 'Tests\\Integrational\\Entity', 'is_bundle' => false],
                    'Cms' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/src/Entity', 'prefix' => 'ChamberOrchestra\\CmsBundle\\Entity', 'is_bundle' => false],
                    'CmsAudit' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/src/Audit/Entity', 'prefix' => 'ChamberOrchestra\\CmsBundle\\Audit\\Entity', 'is_bundle' => false],
                ],
            ],
        ]);
        $container->extension('chamber_orchestra_metadata', []);
        $container->extension('chamber_orchestra_doctrine_extensions', []);
        $container->extension('chamber_orchestra_doctrine_clock', []);
        $container->extension('chamber_orchestra_doctrine_sort', []);
        $container->extension('chamber_orchestra_doctrine_slug', []);
        $container->extension('chamber_orchestra_pagination', []);
        $container->extension('chamber_orchestra_file', ['storages' => ['default' => ['driver' => 'file_system', 'path' => \realpath(\sys_get_temp_dir()).'/cms_bundle_file_test', 'uri_prefix' => '/uploads']]]);
        $container->services()
            ->set(\ChamberOrchestra\FormBundle\Type\HiddenEntityType::class)->autowire()->tag('form.type');
        $container->services()
            ->set(\ChamberOrchestra\CmsBundle\Form\Type\DeleteType::class)->autowire()->tag('form.type');
        foreach ([\ChamberOrchestra\CmsBundle\Repository\ContentEntryRepository::class, \ChamberOrchestra\CmsBundle\Repository\ContentTypeRepository::class] as $repository) {
            $container->services()->set($repository)->autowire()->tag('doctrine.repository_service')->public();
        }
        // the statements of the connection are counted by the tests that measure SQL (StatementLog)
        $container->services()->set('test.statement_log', StatementLog::class);
        $container->services()->set('test.sql_middleware', \Doctrine\DBAL\Logging\Middleware::class)->args([new \Symfony\Component\DependencyInjection\Reference('test.statement_log')])->tag('doctrine.middleware');
        $container->services()->alias('test.outbox', \ChamberOrchestra\FileBundle\Outbox\Outbox::class)->public();
        $container->services()->alias('test.form_factory', 'form.factory')->public();
        $container->services()
            ->alias('test.csrf_token_manager', 'security.csrf.token_manager')
            ->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // where a controller redirects to after an operation
        $routes->add('cms_test_sort_article_index', '/articles')->controller('kernel::index');
        $routes->add('cms_test_article_entries_index', '/articles/{id}/entries')->controller('kernel::index');
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/cms_'.$this->environment;
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }
}
