<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Audit;

use ChamberOrchestra\CmsBundle\Audit\Entity\AuditLog;
use ChamberOrchestra\CmsBundle\Controller\AuditController;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Integrational\CmsKernel;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The page of the journal is a list like the others: 32 lines a page, 64 or 128 by `limit` (anything else is 32), a page number within the list, and the pager
 * of a list (`pager`: total, page, pages, limit) for the template.
 */
final class AuditListTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return CmsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $tool = new SchemaTool($this->em);
        $metas = [$this->em->getClassMetadata(AuditLog::class)];
        $tool->dropSchema($metas);
        $tool->createSchema($metas);
        // seventy lines of the journal: rehearsals of one conductor, the newest first by the minute
        $this->connection->executeStatement(
            "INSERT INTO audit_log (id, occurred_at, actor, action, entity_class, entity_id, entity_label)
             SELECT gen_random_uuid(), timestamp '2026-01-01 10:00:00' + (n || ' minutes')::interval, 'conductor@example.com', 'update', 'App\\Rehearsal', n::text, 'Rehearsal ' || n
             FROM generate_series(1, 70) AS n",
        );
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array{pager: array{total: int, page: int, pages: int, limit: int}, rows: int, first: string}
     */
    private function page(array $query, bool $enabled = true): array
    {
        $twig = new Environment(new ArrayLoader(['@ChamberOrchestraCms/audit/index.html.twig' => '{{ {pager: pager, rows: rows|length, first: rows[0].entity_label|default("")}|json_encode|raw }}']));
        $controller = new AuditController($this->connection, $this->em, $this->createStub(TranslatorInterface::class), $enabled);
        $controller->setContainer(new class($twig) implements ContainerInterface {
            public function __construct(private readonly Environment $twig)
            {
            }

            public function get(string $id): mixed
            {
                return $this->twig;
            }

            public function has(string $id): bool
            {
                return 'twig' === $id;
            }
        });

        /** @var array{pager: array{total: int, page: int, pages: int, limit: int}, rows: int, first: string} $shown */
        $shown = \json_decode((string) $controller->index(Request::create('/audit', 'GET', $query))->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $shown;
    }

    public function testAPageHasThirtyTwoLinesAndThePagerSaysSo(): void
    {
        $shown = $this->page([]);

        self::assertSame(['total' => 70, 'page' => 1, 'pages' => 3, 'limit' => 32], $shown['pager']);
        self::assertSame(32, $shown['rows']);
        self::assertSame('Rehearsal 70', $shown['first'], 'the newest line first');
    }

    public function testTheSizeOfAPageIsOneOfTheSizesOfAList(): void
    {
        self::assertSame(['total' => 70, 'page' => 1, 'pages' => 2, 'limit' => 64], $this->page(['limit' => 64])['pager']);
        self::assertSame(64, $this->page(['limit' => 64])['rows']);
        self::assertSame(['total' => 70, 'page' => 1, 'pages' => 1, 'limit' => 128], $this->page(['limit' => 128])['pager']);
        foreach ([1000, 0, -5, 33] as $junk) {
            self::assertSame(32, $this->page(['limit' => $junk])['pager']['limit'], 'any other size is the usual one: '.$junk);
        }
    }

    public function testThePageStaysWithinTheListAndFollowsTheSize(): void
    {
        $last = $this->page(['page' => 3]);
        self::assertSame([3, 6, 'Rehearsal 6'], [$last['pager']['page'], $last['rows'], $last['first']]);
        self::assertSame(3, $this->page(['page' => 99])['pager']['page'], 'a number past the end is the last page');
        self::assertSame(1, $this->page(['page' => -1])['pager']['page']);
        $second = $this->page(['page' => 2, 'limit' => 64]);
        self::assertSame([2, 6, 'Rehearsal 6'], [$second['pager']['page'], $second['rows'], $second['first']]);
        $found = $this->page(['q' => 'Rehearsal 7', 'limit' => 64]);
        self::assertSame(['total' => 2, 'page' => 1, 'pages' => 1, 'limit' => 64], $found['pager'], 'the filter and the size together');
    }

    public function testWithoutTheJournalThereIsNoPage(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->page([], enabled: false);
    }
}
