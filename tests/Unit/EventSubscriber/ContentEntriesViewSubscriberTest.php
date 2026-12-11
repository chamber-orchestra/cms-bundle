<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\EventSubscriber;

use ChamberOrchestra\CmsBundle\Api\HasContentEntriesOwnerClassInterface;
use ChamberOrchestra\CmsBundle\EventSubscriber\ContentEntriesViewSubscriber;
use ChamberOrchestra\CmsBundle\Repository\ContentEntryRepository;
use ChamberOrchestra\ViewBundle\View\IterableView;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ContentEntriesViewSubscriberTest extends TestCase
{
    public function testEntriesAreFoundByTheOwnerClassAndTheId(): void
    {
        $repository = $this->createMock(ContentEntryRepository::class);
        $repository->expects(self::once())->method('findByOwnerClassAndId')->with('App\\Page', '1')->willReturn([]);
        $repository->expects(self::never())->method('findByOwnerId');

        $view = new class implements HasContentEntriesOwnerClassInterface {
            public ?IterableView $content = null;

            public function getOwnerId(): string
            {
                return '1';
            }

            public function getOwnerClass(): string
            {
                return 'App\\Page';
            }

            public function setContent(IterableView $content): void
            {
                $this->content = $content;
            }
        };

        $event = new ViewEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $view);
        new ContentEntriesViewSubscriber($repository, $this->createStub(EntityManagerInterface::class))($event);

        self::assertInstanceOf(IterableView::class, $view->content);
    }
}
