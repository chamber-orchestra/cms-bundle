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
use ChamberOrchestra\CmsBundle\Form\Dto\BulkOperationDto;
use ChamberOrchestra\CmsBundle\Form\Dto\EntityDto;
use ChamberOrchestra\CmsBundle\Processor\CrudProcessor;
use ChamberOrchestra\CmsBundle\Processor\Instantiator;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Integrational\Dto\TestUploadableDto;
use Tests\Integrational\Entity\TestUploadable;
use Tests\Integrational\OutboxImageKernel;

/**
 * The CRUD processor and the transactional outbox of the file bundle: a replaced or deleted file is removed only after the transaction that replaced or deleted it has
 * committed; an outer transaction that is rolled back leaves the old file where it is.
 */
final class FileOutboxIntegrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private EventDispatcher $dispatcher;
    private CrudProcessor $processor;
    private string $dir;

    protected static function getKernelClass(): string
    {
        return OutboxImageKernel::class;
    }

    protected function setUp(): void
    {
        $this->dir = OutboxImageKernel::root().'/public/uploads';
        \is_dir($this->dir) || \mkdir($this->dir, 0o777, true);
        $this->boot();
        $tool = new SchemaTool($this->em);
        $tool->dropSchema($this->em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    /** a new container over the same database and disk: the state of a restarted process */
    private function boot(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $this->dispatcher = new EventDispatcher();
        $instantiator = new Instantiator();
        $this->processor = new CrudProcessor($this->em, $this->dispatcher, new CrudUtils($this->em, $instantiator), $instantiator, $container->get('test.outbox'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (\is_dir($root = OutboxImageKernel::root())) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @\rmdir($f->getPathname()) : @\unlink($f->getPathname());
            }
        }
    }

    private function upload(string $content, string $name): UploadedFile
    {
        $path = \tempnam(\sys_get_temp_dir(), 'upload') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }

    private function create(string $content = 'old'): TestUploadable
    {
        $dto = new TestUploadableDto();
        $dto->file = $this->upload($content, 'old.txt');
        /** @var TestUploadable $entity */
        $entity = $this->processor->create($dto);

        return $entity;
    }

    private function outboxRows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox');
    }

    public function testUpdateInsideAnOuterTransactionThatIsRolledBackKeepsTheOldFile(): void
    {
        $entity = $this->create();
        $old = $this->dir.$entity->getFilePath();
        self::assertFileExists($old);

        $this->em->beginTransaction();
        $dto = new TestUploadableDto();
        $dto->file = $this->upload('new', 'new.txt');
        $this->processor->update($dto, $entity);
        self::assertFileExists($old, 'nothing is removed while the outer transaction is open');
        $this->em->rollback();

        self::assertFileExists($old, 'the old file stays after the rollback');
        self::assertSame(0, $this->outboxRows(), 'no cleanup row survives a rollback');
        self::assertSame(0, self::getContainer()->get('test.outbox')->drain($this->em->getConnection()));
        self::assertFileExists($old);
    }

    public function testDeleteInsideAnOuterTransactionThatIsRolledBackKeepsTheFile(): void
    {
        $entity = $this->create();
        $path = $this->dir.$entity->getFilePath();

        $this->em->beginTransaction();
        $this->processor->delete(new EntityDto(TestUploadable::class), $entity);
        $this->em->rollback();

        self::assertFileExists($path);
        self::assertSame(0, $this->outboxRows());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_uploadable'));
    }

    public function testUpdateRemovesTheOldFileRightAfterItsOwnTransactionCommitted(): void
    {
        $entity = $this->create();
        $old = $this->dir.$entity->getFilePath();
        $dto = new TestUploadableDto();
        $dto->file = $this->upload('new', 'new.txt');

        $this->processor->update($dto, $entity);

        self::assertFileDoesNotExist($old, 'cleanup is not left for the end of the request');
        self::assertFileExists($this->dir.$entity->getFilePath());
        self::assertSame(0, $this->outboxRows());
    }

    public function testDeleteRemovesTheFileRightAfterItsOwnTransactionCommitted(): void
    {
        $entity = $this->create();
        $path = $this->dir.$entity->getFilePath();

        $this->processor->delete(new EntityDto(TestUploadable::class), $entity);

        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->outboxRows());
    }

    public function testDeleteDoesNotRemoveAFileThatReplacedTheOriginalBeforeTheRemoval(): void
    {
        $entity = $this->create();
        $path = $this->dir.$entity->getFilePath();
        self::getContainer()->get('event_dispatcher')->addListener(PreRemoveEvent::class, static function () use ($path): void {
            \unlink($path);
            \file_put_contents($path, 'stored by someone else under the same name');
        });

        $this->processor->delete(new EntityDto(TestUploadable::class), $entity);

        self::assertSame('stored by someone else under the same name', \file_get_contents($path));
        self::assertSame(0, $this->outboxRows());
    }

    public function testBulkDeleteThatFailsInALaterBatchKeepsEveryFile(): void
    {
        $ids = [];
        $paths = [];
        for ($i = 0; $i < 150; ++$i) {
            $entity = $this->create('f'.$i);
            $ids[] = $entity->getId();
            $paths[] = $this->dir.$entity->getFilePath();
        }
        $n = 0;
        $this->dispatcher->addListener(DeleteEvent::class, static function () use (&$n): void {
            if (120 === ++$n) {
                throw new \RuntimeException('fails in the second batch');
            }
        });
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        try {
            $this->processor->bulkDelete($dto, TestUploadable::class);
            self::fail('the failure goes out');
        } catch (\RuntimeException) {
        }

        foreach ($paths as $path) {
            self::assertFileExists($path);
        }
        self::assertSame(0, $this->outboxRows());
        self::assertSame(150, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_uploadable'));
    }

    public function testBulkDeleteRemovesTheFilesAfterTheCommit(): void
    {
        $paths = [];
        $ids = [];
        for ($i = 0; $i < 30; ++$i) {
            $entity = $this->create('f'.$i);
            $ids[] = $entity->getId();
            $paths[] = $this->dir.$entity->getFilePath();
        }
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        $this->processor->bulkDelete($dto, TestUploadable::class);

        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertInstanceOf(Outbox::class, self::getContainer()->get('test.outbox'));
    }

    // ---- the cross-bundle scenarios: real file-bundle outbox + image-bundle (Imagick) + PostgreSQL --------------------------------------------------------

    private function createImage(string $seed): TestUploadable
    {
        $image = new \Imagick();
        $image->newImage(120, 120, new \ImagickPixel(\sprintf('#%06x', \crc32($seed) & 0xFFFFFF)));
        $image->setImageFormat('jpeg');
        $path = \tempnam(\sys_get_temp_dir(), 'img') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $image->getImageBlob().$seed);
        $dto = new TestUploadableDto();
        $dto->file = new UploadedFile($path, 'pic.jpg', 'image/jpeg', null, true);
        /** @var TestUploadable $entity */
        $entity = $this->processor->create($dto);

        return $entity;
    }

    /** generates the public variants of the source with the real image pipeline and returns their files */
    private function variants(TestUploadable $entity): array
    {
        $files = [];
        foreach (['thumb', 'wide'] as $filter) {
            $url = self::getContainer()->get('test.filter_service')->getProcessedImageUrl('uploads'.$entity->getFilePath(), $filter, []);
            $file = OutboxImageKernel::root().'/public'.$url;
            self::assertFileExists($file);
            $files[] = $file;
        }

        return $files;
    }

    private function assertAllExist(array $files): void
    {
        foreach ($files as $file) {
            self::assertFileExists($file);
        }
    }

    private function assertNoneExists(array $files): void
    {
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    private function flag(string $name, bool $on): void
    {
        $file = OutboxImageKernel::root().'/'.$name;
        $on ? \file_put_contents($file, '1') : @\unlink($file);
    }

    /** the backoff of a failed row is over */
    private function due(): void
    {
        $this->em->getConnection()->executeStatement('UPDATE chamber_file_outbox SET available_at = 0, locked_until = 0');
    }

    /** @return list<array{removed: int|string, invalidated: int|string}> */
    private function stages(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT removed, invalidated FROM chamber_file_outbox ORDER BY id');
    }

    private function worker(string $action): string
    {
        $process = \proc_open([\PHP_BINARY, __DIR__.'/outbox_worker.php', $action], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = \stream_get_contents($pipes[1]);
        $err = \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), 'the worker process failed: '.$err.$out);

        return (string) $out;
    }

    private function deleteEntity(TestUploadable $entity): void
    {
        $this->processor->delete(new EntityDto(TestUploadable::class), $entity);
    }

    #[Test]
    public function theNeighboursAreLoadedFromTheirCurrentSources(): void
    {
        self::assertTrue(\class_exists(\ChamberOrchestra\FileBundle\Events\FileInvalidationEvent::class), 'a file-bundle that delivers the invalidation without an entity');
        $cms = \dirname(__DIR__, 3);
        $expected = [
            Outbox::class => \dirname($cms).'/file-bundle/src/',
            \ChamberOrchestra\FileBundle\Handler\Handler::class => \dirname($cms).'/file-bundle/src/',
            \ChamberOrchestra\ImageBundle\EventSubscriber\FileRemoveSubscriber::class => \dirname($cms).'/image-bundle/src/',
        ];
        if (!\is_dir(\dirname($cms).'/file-bundle') || !\is_dir(\dirname($cms).'/image-bundle')) {
            self::markTestSkipped('the sibling checkouts of file-bundle and image-bundle (path-repository fixture) are not next to this package');
        }
        $worker = \json_decode($this->worker('info'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($expected as $class => $dir) {
            $file = new \ReflectionClass($class)->getFileName();
            self::assertStringStartsWith(\realpath($dir).'/', (string) $file, $class.' of the test process');
            self::assertStringStartsWith(\realpath($dir).'/', \realpath($worker[$class]), $class.' of the worker process');
        }
    }

    #[Test]
    public function aSourceThatCouldNotBeRemovedIsRemovedWithEveryVariantByARetryInAnotherProcess(): void
    {
        $entity = $this->create();
        $image = $this->createImage('a');
        $other = $this->createImage('b');
        $source = $this->dir.$image->getFilePath();
        $variants = $this->variants($image);
        $otherVariants = $this->variants($other);

        $this->flag('fail_remove', true);
        $this->deleteEntity($image);

        self::assertFileExists($source, 'the storage failed: the source stays');
        $this->assertAllExist($variants);
        self::assertSame([['removed' => 0, 'invalidated' => 0]], $this->stages(), 'the task is not done: no stage is recorded');
        self::assertSame(1, $this->outboxRows());

        $this->flag('fail_remove', false);
        $this->due();
        self::assertStringContainsString('Processed 1 file operation(s).', $this->worker('command'));

        self::assertFileDoesNotExist($source);
        $this->assertNoneExists($variants);
        $this->assertAllExist($otherVariants);
        self::assertFileExists($this->dir.$other->getFilePath());
        self::assertFileExists($this->dir.$entity->getFilePath());
        self::assertSame(0, $this->outboxRows());
    }

    #[Test]
    public function aRemovedSourceWhosePurgeFailedKeepsTheRowAndTheRetryRepeatsThePurge(): void
    {
        $image = $this->createImage('a');
        $source = $this->dir.$image->getFilePath();
        $variants = $this->variants($image);

        $this->flag('fail_purge', true);
        $this->deleteEntity($image);

        self::assertFileDoesNotExist($source, 'the storage removal is done');
        $this->assertAllExist($variants);
        self::assertSame([['removed' => 1, 'invalidated' => 0]], $this->stages(), 'the task is not done before the purge is');

        // a newer object takes the freed pathname before the retry
        \file_put_contents($source, 'a newer, different object');
        $this->flag('fail_purge', false);
        $this->due();
        self::assertStringContainsString('Processed 1 file operation(s).', $this->worker('command'));

        self::assertSame('a newer, different object', \file_get_contents($source), 'the new source is not damaged');
        $this->assertNoneExists($variants);
        self::assertSame(0, $this->outboxRows());
        self::assertStringContainsString('Processed 0 file operation(s).', $this->worker('command'), 'a repeated run has nothing left to do');
    }

    #[Test]
    public function aRestartedProcessFinishesTheRowsOfTheDeadOne(): void
    {
        $image = $this->createImage('a');
        $source = $this->dir.$image->getFilePath();
        $variants = $this->variants($image);

        $this->flag('fail_remove', true);
        $this->deleteEntity($image);
        self::assertFileExists($source);
        $this->flag('fail_remove', false);
        $this->due();

        $this->boot(); // new container: no entity, no Outbox state in memory
        self::assertSame(1, self::getContainer()->get('test.outbox')->drainAll($this->em->getConnection()));

        self::assertFileDoesNotExist($source);
        $this->assertNoneExists($variants);
        self::assertSame(0, $this->outboxRows());
    }

    #[Test]
    public function aRedeliveredRowDoesNotRemoveANewSourceUnderTheSamePathname(): void
    {
        $image = $this->createImage('a');
        $source = $this->dir.$image->getFilePath();
        $variants = $this->variants($image);

        $this->flag('fail_purge', true);
        $this->deleteEntity($image);
        // the same operation delivered a second time, from before the removal
        $this->em->getConnection()->executeStatement("INSERT INTO chamber_file_outbox (id, operation, storage, entity_class, path, uri, version, archived, removed, invalidated, attempts, available_at, locked_until, created_at) SELECT 'duplicate', operation, storage, entity_class, path, uri, version, archived, 0, 0, attempts, available_at, locked_until, created_at FROM chamber_file_outbox");
        self::assertSame(2, $this->outboxRows());

        \file_put_contents($source, 'new');
        $this->flag('fail_purge', false);
        $this->due();
        self::assertStringContainsString('Processed 2 file operation(s).', $this->worker('command'));

        self::assertSame('new', \file_get_contents($source));
        $this->assertNoneExists($variants);
        self::assertSame(0, $this->outboxRows());
    }

    #[Test]
    public function aQueueOfMoreThanOneBatchIsCompletedByTheCommand(): void
    {
        $watched = [];
        $sources = [];
        $this->em->beginTransaction();
        for ($i = 0; $i < 130; ++$i) {
            $entity = $this->createImage('q'.$i);
            $sources[] = $this->dir.$entity->getFilePath();
            if (0 === $i % 40) {
                $watched = [...$watched, ...$this->variants($entity)];
            }
            $this->deleteEntity($entity);
        }
        self::assertSame(130, $this->outboxRows());
        $this->em->commit();

        // the process died before the terminate: nothing of the 130 rows was drained, the command takes them batch after batch
        self::assertStringContainsString('Processed 130 file operation(s).', $this->worker('command'));
        self::assertSame(0, $this->outboxRows());
        foreach ($sources as $source) {
            self::assertFileDoesNotExist($source);
        }
        $this->assertNoneExists($watched);
    }

    #[Test]
    public function theRequestPathDrainCompletesAQueueOfMoreThanOneBatch(): void
    {
        $sources = [];
        $this->em->beginTransaction();
        for ($i = 0; $i < 130; ++$i) {
            $entity = $this->createImage('r'.$i);
            $sources[] = $this->dir.$entity->getFilePath();
            $this->deleteEntity($entity);
        }
        self::assertSame(130, $this->outboxRows());
        $this->em->commit();

        self::getContainer()->get('test.outbox')->drainWritten(); // the terminate of the request: the budget of file-bundle 8.2.1 is 1000 rows

        self::assertSame(0, $this->outboxRows());
        foreach ($sources as $source) {
            self::assertFileDoesNotExist($source);
        }
    }

    #[Test]
    public function anOuterTransactionPublishesTheCleanupOfTheSourceAndItsVariantsOnlyWhenItCommits(): void
    {
        $image = $this->createImage('a');
        $source = $this->dir.$image->getFilePath();
        $variants = $this->variants($image);
        $id = $image->getId();

        $this->em->beginTransaction();
        $this->deleteEntity($image);
        $this->em->rollback();
        self::getContainer()->get('test.outbox')->drainWritten();
        self::assertFileExists($source);
        $this->assertAllExist($variants);
        self::assertSame(0, $this->outboxRows());

        $image = $this->em->find(TestUploadable::class, $id);
        $this->em->beginTransaction();
        $this->deleteEntity($image);
        $this->em->commit();
        self::assertFileExists($source, 'nothing before the terminate of the request');
        self::getContainer()->get('test.outbox')->drainWritten();

        self::assertFileDoesNotExist($source);
        $this->assertNoneExists($variants);
        self::assertSame(0, $this->outboxRows());
    }

    #[Test]
    public function aCommittedRowThatWasNeverProcessedDoesNotRemoveANewObjectThatTookTheName(): void
    {
        $image = $this->createImage('a');
        $source = $this->dir.$image->getFilePath();

        $this->em->beginTransaction();
        $this->deleteEntity($image);
        $this->em->commit();
        // the process died before the terminate; the old file is still there, the name is reused by a newer object
        \unlink($source);
        \file_put_contents($source, 'a newer object');

        $this->worker('command');

        self::assertSame('a newer object', \file_get_contents($source));
    }
}
