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
use ChamberOrchestra\DoctrineExtensionsBundle\Filter\SoftDeleteFilter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Entity\TestArticle;
use Tests\Integrational\Entity\TestComposite;
use Tests\Integrational\Entity\TestSoftDeleteArticle;
use Tests\Integrational\StatementLog;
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
        $metas = \array_map($this->em->getClassMetadata(...), [AuditLog::class, TestSoftDeleteArticle::class, TestComposite::class, TestArticle::class]);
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
        /** @var array{pager: array{total: int, page: int, pages: int, limit: int}, rows: int, first: string} $shown */
        $shown = \json_decode($this->render($query, '{{ {pager: pager, rows: rows|length, first: rows[0].entity_label|default("")}|json_encode|raw }}', $enabled), true, flags: \JSON_THROW_ON_ERROR);

        return $shown;
    }

    /**
     * @param array<string, scalar> $query
     */
    private function render(array $query, string $template, bool $enabled = true): string
    {
        $twig = new Environment(new ArrayLoader(['@ChamberOrchestraCms/audit/index.html.twig' => $template]));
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

        return (string) $controller->index(Request::create('/audit', 'GET', $query))->getContent();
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

    /**
     * 128 rows of "deleted" in the journal, ids repeated, on three kinds of entity (a numeric id, a uuid, no soft delete) and a class that is gone.
     *
     * @return list<string> what the page must show for each row, newest first: 1 (still deleted: restore is offered), 0 (not)
     */
    private function deleteRows(): array
    {
        $articles = $composites = [];
        for ($i = 1; $i <= 20; ++$i) {
            $article = new TestSoftDeleteArticle();
            $article->title = 'A'.$i;
            $this->em->persist($article);
            $composite = new TestComposite();
            $composite->setName('Composite '.$i);
            $this->em->persist($composite);
            $this->em->persist($plain = new TestArticle());
            $plain->title = 'P'.$i;
            if (0 === $i % 2) {
                $article->delete(); // still deleted
                $composite->delete();
            }
            $articles[] = $article;
            $composites[] = $composite;
        }
        $this->em->flush();
        $ids = [];
        foreach ($articles as $i => $article) {
            $ids[] = ['App\\Gone', 'g'.$i, 0]; // the class is not there any more
            $ids[] = [TestArticle::class, (string) ($i + 1), 0]; // no soft delete
            $ids[] = [TestSoftDeleteArticle::class, (string) $article->getId(), $article->isDeleted() ? 1 : 0];
            $ids[] = [TestComposite::class, (string) $composites[$i]->getId(), $composites[$i]->isDeleted() ? 1 : 0];
        }
        $ids[] = [TestSoftDeleteArticle::class, '999999', 0]; // deleted for good
        $ids[] = [TestComposite::class, '00000000-0000-4000-8000-000000000000', 0];
        $this->connection->executeStatement('DELETE FROM audit_log');
        $expected = [];
        for ($n = 0; $n < 128; ++$n) { // 82 distinct, the rest repeat them
            [$class, $id, $flag] = $ids[$n % \count($ids)];
            $this->connection->executeStatement(
                "INSERT INTO audit_log (id, occurred_at, actor, action, entity_class, entity_id, entity_label) VALUES (gen_random_uuid(), timestamp '2026-01-01 10:00:00' + (? || ' minutes')::interval, 'conductor@example.com', 'delete', ?, ?, 'row')",
                [$n, $class, $id],
            );
            $expected[$n] = $flag;
        }
        $this->em->clear();

        return \array_map(\strval(...), \array_reverse($expected));
    }

    private const string FLAGS = '{{ rows|map(r => r.deleted ? 1 : 0)|join("") }}';

    public function testTheDeletedRowsAreChosenByTheStatusOfTheEntity(): void
    {
        $expected = $this->deleteRows();
        StatementLog::reset();
        $flags = $this->render(['limit' => 128], self::FLAGS);

        self::assertSame(\implode('', $expected), $flags);
        self::assertStringContainsString('1', $flags);
        self::assertStringContainsString('0', $flags);
        $status = StatementLog::count('/FROM (test_soft_delete_article|test_composite|test_article)\b/');
        \fwrite(\STDERR, \sprintf("\n[measure] audit list: 128 delete rows -> %d status queries, %d statements in all\n", $status, \count(StatementLog::$statements)));
        // one query per class that has soft delete (two) and per batch of ids: not one per row, and none for the class that is gone or has no soft delete
        self::assertSame(2, $status);
        self::assertCount(6, StatementLog::$statements, 'count(*), the page, the actors, the classes and the two status queries');
    }

    public function testTheFilterIsPutBackAsItWasAlsoWhenTheReadingFails(): void
    {
        $expected = $this->deleteRows();
        $filters = $this->em->getFilters();
        $filter = $filters->enable(SoftDeleteFilter::class);
        \assert($filter instanceof SoftDeleteFilter);
        $filter->disableForEntity('Tests\\Integrational\\Entity\\SomethingElse');
        $before = (string) $filter;

        $flags = $this->render(['limit' => 128], self::FLAGS);
        self::assertSame(\implode('', $expected), $flags, 'the deleted rows are seen through the filter');
        self::assertSame($filter, $filters->getFilter(SoftDeleteFilter::class), 'the same filter, not a new one');
        self::assertSame($before, (string) $filter, 'its classes and parameters as they were');

        $this->connection->executeStatement('DROP TABLE test_composite CASCADE');
        try {
            $this->render(['limit' => 128], self::FLAGS);
            self::fail('the table is gone: the reading fails');
        } catch (\Throwable $e) {
            self::assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }
        self::assertTrue($filters->isEnabled(SoftDeleteFilter::class));
        self::assertSame($before, (string) $filter, 'and after the failure too');
    }
}
