<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Audit;

use ChamberOrchestra\CmsBundle\Audit\AuditSigner;
use ChamberOrchestra\CmsBundle\Audit\AuditSubscriber;
use ChamberOrchestra\CmsBundle\Audit\AuditWriter;
use ChamberOrchestra\CmsBundle\Audit\Entity\AuditLog;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Entity\TestAuditedItem;
use Tests\Integrational\StatementLog;

/**
 * A flush of many journalled rows writes the journal with one INSERT per batch, not one per row (the lines, their seals and their order are the same).
 */
final class AuditBatchTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return CmsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $metas = [$this->em->getClassMetadata(TestAuditedItem::class), $this->em->getClassMetadata(AuditLog::class)];
        $tool->dropSchema($metas);
        $tool->createSchema($metas);
    }

    private function subscribe(bool $integrity = false): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('admin@example.com', null));
        $requests = new RequestStack();
        $requests->push(Request::create('/admin/items'));
        /** @var Connection $connection */
        $connection = $this->em->getConnection();
        $subscriber = new AuditSubscriber($security, $requests, new AuditWriter($connection, new AuditSigner($integrity, 'secret')), '/', silentFailures: false);
        $this->em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $subscriber);
    }

    public function testManyRowsAreWrittenWithFewStatements(): void
    {
        $this->subscribe();
        $rows = 120;
        for ($i = 1; $i <= $rows; ++$i) {
            $item = new TestAuditedItem();
            $item->title = 'Item '.$i;
            $this->em->persist($item);
        }

        StatementLog::reset();
        $this->em->flush();

        $inserts = StatementLog::count('/^INSERT INTO audit_log/');
        \fwrite(\STDERR, \sprintf("\n[measure] audit: %d rows -> %d INSERT INTO audit_log statements\n", $rows, $inserts));
        self::assertSame($rows, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log'));
        self::assertSame(1, $inserts);
    }

    public function testBatchesHaveALimit(): void
    {
        $this->subscribe();
        for ($i = 1; $i <= 450; ++$i) {
            $item = new TestAuditedItem();
            $item->title = 'Item '.$i;
            $this->em->persist($item);
        }

        StatementLog::reset();
        $this->em->flush();

        self::assertSame(3, StatementLog::count('/^INSERT INTO audit_log/'), '450 lines are 200 + 200 + 50');
        self::assertSame(450, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log'));
    }

    public function testLinesKeepTheirContentAndTheirSeal(): void
    {
        $this->subscribe(true);
        $item = new TestAuditedItem();
        $item->title = 'Seal me';
        $this->em->persist($item);
        $this->em->flush();

        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM audit_log');
        self::assertIsArray($row);
        self::assertSame('admin@example.com', $row['actor']);
        self::assertSame('create', $row['action']);
        self::assertSame(TestAuditedItem::class, $row['entity_class']);
        self::assertSame('Seal me', $row['entity_label']);
        self::assertSame(64, \strlen((string) $row['signature']));
        $signer = new AuditSigner(true, 'secret');
        self::assertTrue($signer->verify($row['signature'], $row['id'], $row['occurred_at'], $row['actor'], $row['action'], $row['entity_class'], $row['entity_id'], $row['entity_label'], \json_decode((string) $row['changes'], true), $row['ip']));
    }
}
