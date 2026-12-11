<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\ImageBundle\ChamberOrchestraImageBundle;
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Service\FilterService;
use ChamberOrchestra\ViewBundle\ChamberOrchestraViewBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Tests\Integrational\Support\MarkerFailingPurge;
use Tests\Integrational\Support\MarkerFailingStorage;

/**
 * The CMS kernel plus the real image-bundle (Imagick) over the real file-bundle outbox: the source files live in <root>/public/uploads, the variants in
 * <root>/public/media. Failures are switched on by marker files in <root>, so that they survive a process boundary.
 */
final class OutboxImageKernel extends CmsKernel
{
    public static function root(): string
    {
        return \realpath(\sys_get_temp_dir()).'/cms_bundle_outbox_image';
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();
        yield new ChamberOrchestraViewBundle();
        yield new ChamberOrchestraImageBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $root = self::root();
        $container->extension('chamber_orchestra_file', [
            'archive_path' => $root.'/archive',
            'storages' => ['default' => ['driver' => 'file_system', 'path' => $root.'/public/uploads', 'uri_prefix' => '/uploads']],
        ]);
        $container->extension('chamber_orchestra_image', [
            'driver' => 'imagick',
            'async' => false,
            'resolvers' => ['default' => ['type' => 'web_path', 'web_root' => $root.'/public', 'cache_prefix' => 'media']],
            'loaders' => ['default' => ['type' => 'filesystem', 'data_root' => [$root.'/public']]],
            'filters' => [
                'thumb' => ['processors' => ['fit' => ['width' => 32, 'height' => 32]]],
                'wide' => ['processors' => ['fit' => ['width' => 64, 'height' => 64]]],
            ],
        ]);
        $container->services()
            ->set('test.failing_storage', MarkerFailingStorage::class)
            ->decorate('chamber_orchestra_file.storage.default')
            ->args([new Reference('.inner'), $root.'/fail_remove']);
        $container->services()
            ->set(MarkerFailingPurge::class)->args([$root.'/fail_purge'])
            ->tag('kernel.event_listener', ['event' => FileInvalidationEvent::class, 'priority' => 100]);
        $container->services()->alias('test.filter_service', FilterService::class)->public();
        $container->services()->alias('test.cache_manager', CacheManager::class)->public();
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/cms_outbox_image_'.$this->environment;
    }
}
