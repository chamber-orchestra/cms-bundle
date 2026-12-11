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
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Dto\TestUploadableDto;
use Tests\Integrational\Entity\TestUploadable;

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
        return CmsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->dir = \realpath(\sys_get_temp_dir()).'/cms_bundle_file_test';
        \is_dir($this->dir) || \mkdir($this->dir, 0o777, true);
        $tool = new SchemaTool($this->em);
        $tool->dropSchema($this->em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->dispatcher = new EventDispatcher();
        $instantiator = new Instantiator();
        $this->processor = new CrudProcessor($this->em, $this->dispatcher, new CrudUtils($this->em, $instantiator), $instantiator, $container->get('test.outbox'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (\is_dir($this->dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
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
}
