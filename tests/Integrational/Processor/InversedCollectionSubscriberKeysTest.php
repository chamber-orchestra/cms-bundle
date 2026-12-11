<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Processor;

use ChamberOrchestra\CmsBundle\Events\CreateEvent;
use ChamberOrchestra\CmsBundle\Events\PostSyncEvent;
use ChamberOrchestra\CmsBundle\EventSubscriber\InversedCollectionSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Integrational\Entity\TestArticle;

/**
 * The snapshot of an entity is kept under the id of the object from its Create event to its PostSync, and only for that object.
 */
final class InversedCollectionSubscriberKeysTest extends KernelTestCase
{
    public function testSnapshotsAreKeyedByTheObjectIdAndCleanedByPostSync(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $meta = $em->getClassMetadata(TestArticle::class);
        $subscriber = new InversedCollectionSubscriber($em);
        $one = new TestArticle();
        $two = new TestArticle();

        $subscriber->onCreate(new CreateEvent($meta, $one));
        $subscriber->onCreate(new CreateEvent($meta, $two));

        $pending = new \ReflectionProperty($subscriber, 'pendingInsertions')->getValue($subscriber);
        self::assertSame([\spl_object_id($one), \spl_object_id($two)], \array_keys($pending));

        $subscriber->onPostSync(new PostSyncEvent($meta, $one));
        $pending = new \ReflectionProperty($subscriber, 'pendingInsertions')->getValue($subscriber);
        self::assertSame([\spl_object_id($two)], \array_keys($pending));
    }
}
