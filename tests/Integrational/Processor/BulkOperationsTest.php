<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Processor;

use ChamberOrchestra\CmsBundle\Events\DeleteEvent;
use ChamberOrchestra\CmsBundle\Events\UpdateEvent;
use ChamberOrchestra\CmsBundle\Form\Dto\BulkOperationDto;
use ChamberOrchestra\CmsBundle\Form\Dto\BulkUpdateDto;
use ChamberOrchestra\CmsBundle\Processor\CrudProcessor;
use ChamberOrchestra\CmsBundle\Processor\Instantiator;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Entity\TestArticle;
use Tests\Integrational\Entity\TestSoftDeleteArticle;
use Tests\Integrational\StatementLog;

/**
 * The bulk operations stay atomic, dispatch the events of every row and write every row, and the unit of work does not grow with the rows (it is measured).
 */
final class BulkOperationsTest extends KernelTestCase
{
    private const int ROWS = 1000;

    private EntityManagerInterface $em;
    private EventDispatcher $dispatcher;
    private CrudProcessor $processor;

    protected static function getKernelClass(): string
    {
        return CmsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $metas = [$this->em->getClassMetadata(TestArticle::class), $this->em->getClassMetadata(TestSoftDeleteArticle::class)];
        $tool->dropSchema($metas);
        $tool->createSchema($metas);

        $this->dispatcher = new EventDispatcher();
        $instantiator = new Instantiator();
        $this->processor = new CrudProcessor($this->em, $this->dispatcher, new CrudUtils($this->em, $instantiator), $instantiator);
    }

    /**
     * @return list<int>
     */
    private function seed(string $class, int $rows = self::ROWS): array
    {
        for ($i = 1; $i <= $rows; ++$i) {
            $entity = new $class();
            $entity->title = 'Row '.$i;
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ids = \array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.$this->em->getClassMetadata($class)->getTableName().' ORDER BY id'));
        $this->em->clear();

        return $ids;
    }

    public function testBulkUpdateWritesEveryRowDispatchesEveryEventAndKeepsTheUnitOfWorkSmall(): void
    {
        $ids = $this->seed(TestArticle::class);
        $events = 0;
        $this->dispatcher->addListener(UpdateEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $dto = new BulkUpdateDto();
        $dto->entities = \implode(',', $ids);

        StatementLog::reset();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $started = \hrtime(true);
        $changed = $this->processor->bulkUpdate($dto, TestArticle::class, ['title' => 'Changed']);
        $ms = (\hrtime(true) - $started) / 1e6;
        $peak = \memory_get_peak_usage() - $before;
        $managed = $this->em->getUnitOfWork()->size();

        \fwrite(\STDERR, \sprintf("\n[measure] bulkUpdate %d rows: managed entities after = %d, peak memory +%.1f MB, %.0f ms, statements: %d SELECT, %d UPDATE\n", self::ROWS, $managed, $peak / 1048576, $ms, StatementLog::count('/^SELECT/'), StatementLog::count('/^UPDATE/')));

        self::assertSame(self::ROWS, $changed);
        self::assertSame(self::ROWS, $events, 'the event of every row');
        self::assertSame(self::ROWS, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM test_article WHERE title = 'Changed'"));
        self::assertLessThanOrEqual(250, $managed, 'the unit of work does not hold every processed row');
    }

    public function testBulkUpdateIsAtomicAcrossItsBatches(): void
    {
        $ids = $this->seed(TestArticle::class, 450);
        $n = 0;
        $this->dispatcher->addListener(UpdateEvent::class, static function () use (&$n): void {
            if (330 === ++$n) {
                throw new \RuntimeException('a listener of a row fails');
            }
        });
        $dto = new BulkUpdateDto();
        $dto->entities = \implode(',', $ids);

        try {
            $this->processor->bulkUpdate($dto, TestArticle::class, ['title' => 'Changed']);
            self::fail('the failure must go out');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM test_article WHERE title = 'Changed'"), 'nothing of the batches before the failure stays');
        self::assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testBulkDeleteRemovesEveryRowAndIsAtomic(): void
    {
        $ids = $this->seed(TestArticle::class, 450);
        $events = 0;
        $this->dispatcher->addListener(DeleteEvent::class, static function () use (&$events): void {
            ++$events;
        });
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        $this->processor->bulkDelete($dto, TestArticle::class);

        self::assertSame(450, $events);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_article'));
        self::assertLessThanOrEqual(250, $this->em->getUnitOfWork()->size());
    }

    public function testBulkDeleteRollsBackAllOnAFailureInALaterBatch(): void
    {
        $ids = $this->seed(TestArticle::class, 450);
        $n = 0;
        $this->dispatcher->addListener(DeleteEvent::class, static function () use (&$n): void {
            if (330 === ++$n) {
                throw new \RuntimeException('fails');
            }
        });
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        try {
            $this->processor->bulkDelete($dto, TestArticle::class);
            self::fail('the failure must go out');
        } catch (\RuntimeException) {
        }

        self::assertSame(450, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_article'));
    }

    public function testBulkSoftDeleteMarksEveryRow(): void
    {
        $ids = $this->seed(TestSoftDeleteArticle::class, 250);
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        $this->processor->bulkDelete($dto, TestSoftDeleteArticle::class);

        self::assertSame(250, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_soft_delete_article WHERE deleted = true'));
    }
}
