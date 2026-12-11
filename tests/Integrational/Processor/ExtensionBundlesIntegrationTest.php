<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Processor;

use ChamberOrchestra\CmsBundle\Form\Dto\BulkOperationDto;
use ChamberOrchestra\CmsBundle\Form\Dto\EntityDto;
use ChamberOrchestra\CmsBundle\Processor\CrudProcessor;
use ChamberOrchestra\CmsBundle\Processor\Instantiator;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use ChamberOrchestra\MetadataBundle\Mapping\MetadataReader;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Dto\TestCompositeDto;
use Tests\Integrational\Entity\TestComposite;

/**
 * The processor with the metadata, clock, slug, sort and soft delete bundles together (their listeners work on what the processor flushes, also in batches of a bulk operation).
 */
final class ExtensionBundlesIntegrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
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
        $metas = [$this->em->getClassMetadata(TestComposite::class)];
        $tool->dropSchema($metas);
        $tool->createSchema($metas);
        $instantiator = new Instantiator();
        $this->processor = new CrudProcessor($this->em, new EventDispatcher(), new CrudUtils($this->em, $instantiator), $instantiator);
        $this->processor->setMetadataReader(self::getContainer()->get(MetadataReader::class));
    }

    private function create(string $name): TestComposite
    {
        $dto = new TestCompositeDto();
        $dto->name = $name;
        $entity = $this->processor->create($dto);
        \assert($entity instanceof TestComposite);

        return $entity;
    }

    public function testCreateFillsTheClockTheSlugAndTheSortOrder(): void
    {
        $a = $this->create('Hello World');
        $b = $this->create('Hello World');

        self::assertSame('hello-world', $a->getSlug());
        self::assertNotSame($a->getSlug(), $b->getSlug(), 'a slug is unique');
        self::assertNotNull($a->getCreatedDatetime());
        self::assertNotNull($a->getUpdatedDatetime());
        self::assertNotSame($a->getSortOrder(), $b->getSortOrder());
    }

    public function testCopyGetsItsOwnSlugAndPlace(): void
    {
        $a = $this->create('Original');
        $this->processor->copy($a);

        $rows = $this->em->createQuery('SELECT e.slug AS slug, e.sortOrder AS sort_order FROM '.TestComposite::class.' e ORDER BY e.sortOrder')->getArrayResult();
        self::assertCount(2, $rows);
        self::assertNotSame($rows[0]['slug'], $rows[1]['slug']);
        self::assertNotSame($rows[0]['sort_order'], $rows[1]['sort_order']);
    }

    public function testMoveChangesTheOrder(): void
    {
        $a = $this->create('A');
        $b = $this->create('B');
        $before = $b->getSortOrder();

        $this->processor->move($b, 'up');

        self::assertNotSame($before, $b->getSortOrder());
        self::assertLessThan($a->getSortOrder(), $b->getSortOrder());
    }

    public function testBulkSoftDeleteKeepsTheRowsAndMarksThem(): void
    {
        $ids = [];
        for ($i = 0; $i < 120; ++$i) {
            $ids[] = (string) $this->create('Row '.$i)->getId();
        }
        $dto = new BulkOperationDto();
        $dto->entities = \implode(',', $ids);

        $this->processor->bulkDelete($dto, TestComposite::class);

        self::assertSame(120, (int) $this->em->createQuery('SELECT COUNT(e) FROM '.TestComposite::class.' e WHERE e.deletedDatetime IS NOT NULL')->getSingleScalarResult());
        self::assertSame(120, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_composite'));
    }

    public function testUpdateTouchesTheUpdatedTimestamp(): void
    {
        $a = $this->create('Stamp');
        $created = $a->getCreatedDatetime();
        $updated = $a->getUpdatedDatetime();
        \usleep(1100000);

        $dto = new TestCompositeDto();
        $dto->name = 'Stamp renamed';
        $this->processor->update($dto, $a);

        self::assertEquals($created, $a->getCreatedDatetime());
        self::assertGreaterThan($updated, $a->getUpdatedDatetime());
        self::assertSame('Stamp renamed', $a->getName());
    }

    public function testDeleteOfOneRowIsASoftDelete(): void
    {
        $a = $this->create('Gone');
        $this->processor->delete(new EntityDto(TestComposite::class), $a);

        self::assertTrue($a->isDeleted());
    }
}
