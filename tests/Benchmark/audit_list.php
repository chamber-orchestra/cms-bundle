<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * The measurement of the page of the journal (not a test: nothing here has a threshold).
 *
 *   CMS_BUNDLE_TEST_DB_URL=postgresql://... php tests/Benchmark/audit_list.php list [iterations=200]
 *       the page of 128 "deleted" rows on three kinds of entity: SQL statements and the time of the page (median, p95), the identity map cleared before each
 *   CMS_BUNDLE_TEST_DB_URL=postgresql://... php tests/Benchmark/audit_list.php volume [rows=1500000]
 *       a journal of that many rows: EXPLAIN (ANALYZE, BUFFERS) of count(*) and of a deep OFFSET (it drops and fills audit_log of the database!)
 */

use ChamberOrchestra\CmsBundle\Audit\Entity\AuditLog;
use ChamberOrchestra\CmsBundle\Controller\AuditController;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Entity\TestArticle;
use Tests\Integrational\Entity\TestComposite;
use Tests\Integrational\Entity\TestSoftDeleteArticle;
use Tests\Integrational\StatementLog;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$kernel = new CmsKernel('test', false);
$kernel->boot();
/** @var EntityManagerInterface $em */
$em = $kernel->getContainer()->get('doctrine.orm.entity_manager');
/** @var Connection $connection */
$connection = $em->getConnection();
$tool = new SchemaTool($em);
$mode = $argv[1] ?? 'list';

if ('volume' === $mode) {
    $rows = (int) ($argv[2] ?? 1_500_000);
    $metas = [$em->getClassMetadata(AuditLog::class)];
    $tool->dropSchema($metas);
    $tool->createSchema($metas);
    $connection->executeStatement(
        "INSERT INTO audit_log (id, occurred_at, actor, action, entity_class, entity_id, entity_label)
         SELECT gen_random_uuid(), timestamp '2024-01-01' + (n * 20 || ' seconds')::interval, 'user' || (n % 50) || '@example.com', (ARRAY['create','update','update','update','delete'])[1 + n % 5], 'App\\Entity' || (n % 7), (n % 100000)::text, 'Label ' || n
         FROM generate_series(1, ?::int) AS n",
        [$rows],
    );
    $connection->executeStatement('ANALYZE audit_log');
    printf("rows: %d, table+indexes: %s\n", $rows, $connection->fetchOne("SELECT pg_size_pretty(pg_total_relation_size('audit_log'))"));
    print_r($connection->fetchFirstColumn("SELECT indexdef FROM pg_indexes WHERE tablename = 'audit_log'"));
    $plans = [
        'count(*) (no filter)' => 'SELECT count(*) FROM audit_log a WHERE true',
        'count(*) action=delete' => "SELECT count(*) FROM audit_log a WHERE true AND a.action = 'delete'",
        'page 1' => 'SELECT a.id::text, a.occurred_at, a.actor FROM audit_log a WHERE true ORDER BY a.occurred_at DESC, a.id DESC LIMIT 32 OFFSET 0',
        'deep OFFSET (page 40000 of 32)' => sprintf('SELECT a.id::text, a.occurred_at, a.actor FROM audit_log a WHERE true ORDER BY a.occurred_at DESC, a.id DESC LIMIT 32 OFFSET %d', intdiv($rows, 32) * 32 - 32),
        'deep OFFSET + action=delete' => sprintf("SELECT a.id::text, a.occurred_at, a.actor FROM audit_log a WHERE a.action = 'delete' ORDER BY a.occurred_at DESC, a.id DESC LIMIT 32 OFFSET %d", intdiv($rows, 5) - 3200),
        'DISTINCT actor' => 'SELECT DISTINCT actor FROM audit_log ORDER BY actor',
        'DISTINCT entity_class' => 'SELECT DISTINCT entity_class FROM audit_log ORDER BY entity_class',
    ];
    foreach ($plans as $title => $sql) {
        echo "\n== {$title}\n".implode("\n", $connection->fetchFirstColumn('EXPLAIN (ANALYZE, BUFFERS) '.$sql))."\n";
    }
    exit(0);
}

$metas = array_map($em->getClassMetadata(...), [AuditLog::class, TestSoftDeleteArticle::class, TestComposite::class, TestArticle::class]);
$tool->dropSchema($metas);
$tool->createSchema($metas);
$entries = [];
for ($i = 1; $i <= 20; ++$i) {
    $article = new TestSoftDeleteArticle();
    $article->title = 'A'.$i;
    $composite = new TestComposite();
    $composite->setName('Composite '.$i);
    $plain = new TestArticle();
    $plain->title = 'P'.$i;
    $em->persist($article);
    $em->persist($composite);
    $em->persist($plain);
    0 === $i % 2 && [$article->delete(), $composite->delete()];
    $entries[] = [$article, $composite, $plain];
}
$em->flush();
$ids = [];
foreach ($entries as $i => [$article, $composite, $plain]) {
    array_push($ids, ['App\Gone', 'g'.$i], [TestArticle::class, (string) $plain->getId()], [TestSoftDeleteArticle::class, (string) $article->getId()], [TestComposite::class, (string) $composite->getId()]);
}
$ids[] = [TestSoftDeleteArticle::class, '999999'];
$ids[] = [TestComposite::class, '00000000-0000-4000-8000-000000000000'];
for ($n = 0; $n < 128; ++$n) {
    [$class, $id] = $ids[$n % count($ids)];
    $connection->executeStatement("INSERT INTO audit_log (id, occurred_at, actor, action, entity_class, entity_id, entity_label) VALUES (gen_random_uuid(), timestamp '2026-01-01 10:00:00' + (? || ' minutes')::interval, 'conductor@example.com', 'delete', ?, ?, 'row')", [$n, $class, $id]);
}
$twig = new Environment(new ArrayLoader(['@ChamberOrchestraCms/audit/index.html.twig' => '{{ rows|map(r => r.deleted ? 1 : 0)|join("") }}']));
$translator = new class implements TranslatorInterface {
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return $id;
    }

    public function getLocale(): string
    {
        return 'en';
    }
};
$container = new class($twig) implements ContainerInterface {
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
};
$iterations = (int) ($argv[2] ?? 200);
$times = [];
$statements = $status = 0;
$flags = '';
for ($i = -10; $i < $iterations; ++$i) { // ten rounds to warm up are not counted
    $em->clear();
    $controller = new AuditController($connection, $em, $translator, true);
    $controller->setContainer($container);
    StatementLog::reset();
    $t = hrtime(true);
    $flags = (string) $controller->index(Request::create('/audit', 'GET', ['limit' => 128]))->getContent();
    $ms = (hrtime(true) - $t) / 1e6;
    if ($i >= 0) {
        $times[] = $ms;
    }
    $statements = count(StatementLog::$statements);
    $status = StatementLog::count('/FROM (test_soft_delete_article|test_composite|test_article)\b/');
}
sort($times);
printf("rows 128, flags md5 %s, statements per page: %d (status queries: %d), iterations %d\nmedian %.2f ms, p95 %.2f ms, min %.2f ms, peak memory %.1f MB\n", md5($flags), $statements, $status, $iterations, $times[intdiv(count($times), 2)], $times[(int) ceil(0.95 * count($times)) - 1], $times[0], memory_get_peak_usage(true) / 1048576);
