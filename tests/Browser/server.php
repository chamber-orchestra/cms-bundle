<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use ChamberOrchestra\CmsBundle\Processor\CrudProcessor;
use ChamberOrchestra\CmsBundle\Processor\Instantiator;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use ChamberOrchestra\MetadataBundle\Mapping\MetadataReader;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Controller\TestSortController;
use Tests\Integrational\Entity\TestSortArticle;
use Tests\Unit\Twig\TwigHarness;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$_SERVER['APP_ENV'] = 'test';
$kernel = new CmsKernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
/** @var EntityManagerInterface $em */
$em = $container->get(EntityManagerInterface::class);
$log = sys_get_temp_dir().'/cms_browser_hits.log'; // one line per POST that reached a mutation
$request = Request::createFromGlobals();
$request->setSession(new Session(new NativeSessionStorage(['cookie_samesite' => 'lax'])));
$container->get('request_stack')->push($request);
$path = rawurldecode($request->getPathInfo());

$json = static fn (array $d): Response => new Response(json_encode($d, \JSON_THROW_ON_ERROR), 200, ['Content-Type' => 'application/json']);
$state = static fn (): array => [
    'rows' => $em->getConnection()->fetchAllAssociative('SELECT id, title, enabled FROM test_sort_article ORDER BY id'),
    'hits' => is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [],
];

if ('/reset' === $path) {
    $metas = [$em->getClassMetadata(TestSortArticle::class)];
    $tool = new SchemaTool($em);
    $tool->dropSchema($metas);
    $tool->createSchema($metas);
    $a = new TestSortArticle();
    $a->title = 'Alpha';
    $em->persist($a);
    $em->flush();
    @unlink($log);
    $response = $json($state());
} elseif ('/state' === $path) {
    $response = $json($state());
} elseif (preg_match('#^/articles/([0-9a-f-]+)/(toggle|copy)$#', $path, $m) && $request->isMethod('POST')) {
    // 'bad_token=1' sends the form with a wrong token: the controller must refuse and change nothing
    $instantiator = new Instantiator();
    $processor = new CrudProcessor($em, $container->get(EventDispatcherInterface::class), new CrudUtils($em, $instantiator), $instantiator);
    $processor->setMetadataReader($container->get(MetadataReader::class));
    $controller = new TestSortController($processor, ['class' => TestSortArticle::class]);
    $controller->setContainer($container);
    $controller->withEntityManager($em);
    $controller->withTranslator($container->get(TranslatorInterface::class));
    $entity = $em->find(TestSortArticle::class, $m[1]);
    file_put_contents($log, $m[2].' '.$m[1].' '.($request->request->has('_token') ? 'token' : 'notoken')."\n", \FILE_APPEND);
    try {
        $response = $controller->{$m[2]}($entity);
    } catch (HttpException $e) {
        $response = new Response('refused', $e->getStatusCode());
    }
} elseif ('/articles' === $path) {
    $csrf = $container->get('test.csrf_token_manager');
    $twig = TwigHarness::create();
    $twig->addExtension(new class($csrf) extends AbstractExtension {
        public function __construct(private readonly object $csrf)
        {
        }

        public function getFunctions(): array
        {
            return [
                new TwigFunction('path', static fn (string $route, array $p = []): string => match ($route) {
                    'h_toggle' => '/articles/'.$p['id'].'/toggle',
                    'h_copy' => '/articles/'.$p['id'].'/copy',
                    default => '/'.$route,
                }),
                new TwigFunction('csrf_token', fn (string $id): string => $this->csrf->getToken($id)->getValue()),
                new TwigFunction('vite_entry_link_tags', static fn (): string => '<script>window.__errs=[];addEventListener("error",e=>__errs.push(e.message));addEventListener("unhandledrejection",e=>__errs.push("rej:"+(e.reason&&e.reason.message||e.reason)));const ce=console.error;console.error=(...a)=>{__errs.push("console:"+a.join(" "));ce(...a)}</script>'.implode('', array_map(static fn (string $f): string => '<link rel="stylesheet" href="/dist/assets/'.basename($f).'">', glob(__DIR__.'/dist/assets/cms-*.css') ?: [])), ['is_safe' => ['html']]),
                new TwigFunction('vite_entry_script_tags', static fn (): string => '<script type="module" src="/dist/cms.js"></script>', ['is_safe' => ['html']]),
            ];
        }
    });
    $app = new class($request) {
        public function __construct(public Request $request)
        {
        }
    };
    $entities = $em->getRepository(TestSortArticle::class)->findBy([], ['id' => 'ASC']);
    $response = new Response($twig->render('@ChamberOrchestraCms/crud/index.html.twig', [
        'app' => $app,
        'entities' => $entities,
        'fields' => ['title' => []],
        'formats' => [],
        'class' => TestSortArticle::class,
        'toggle' => ['route' => 'h_toggle', 'route_params' => []],
        'copy' => ['route' => 'h_copy', 'route_params' => []],
    ]));
} elseif (str_starts_with($path, '/dist/') && !str_contains($path, '..') && is_file($file = __DIR__.$path)) {
    $response = new Response((string) file_get_contents($file), 200, ['Content-Type' => str_ends_with($file, '.css') ? 'text/css' : 'text/javascript']);
} else {
    $response = new Response('not found', 404);
}

$response->prepare($request)->send();
