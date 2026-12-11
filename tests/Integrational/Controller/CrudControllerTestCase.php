<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use ChamberOrchestra\CmsBundle\Controller\AbstractCrudController;
use ChamberOrchestra\CmsBundle\Processor\CrudProcessor;
use ChamberOrchestra\CmsBundle\Processor\Instantiator;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use ChamberOrchestra\MetadataBundle\Mapping\MetadataReader;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Integrational\CmsKernel;

/**
 * A controller of the bundle on the real services of a kernel (the database, the session, the CSRF tokens) and a request the test pushes.
 */
abstract class CrudControllerTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;
    protected CsrfTokenManagerInterface $csrf;

    protected static function getKernelClass(): string
    {
        return CmsKernel::class;
    }

    /**
     * @return list<class-string>
     */
    abstract protected function entityClasses(): array;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->csrf = $container->get('test.csrf_token_manager');

        $tool = new SchemaTool($this->em);
        $metas = \array_map(fn (string $class) => $this->em->getClassMetadata($class), $this->entityClasses());
        $tool->dropSchema($metas);
        $tool->createSchema($metas);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function controller(string $class, array $options): AbstractCrudController
    {
        $container = self::getContainer();
        $instantiator = new Instantiator();
        $processor = new CrudProcessor($this->em, $container->get(EventDispatcherInterface::class), new CrudUtils($this->em, $instantiator), $instantiator);
        $processor->setMetadataReader($container->get(MetadataReader::class));
        /** @var AbstractCrudController $controller */
        $controller = new $class($processor, $options);
        $controller->setContainer($container);
        $controller->withEntityManager($this->em);
        $controller->withTranslator($container->get(TranslatorInterface::class));

        return $controller;
    }

    /**
     * @param array<string, mixed> $post
     */
    protected function pushRequest(string $method = 'POST', array $post = [], array $server = []): Request
    {
        $request = Request::create('/admin/articles/1/x', $method, $post, [], [], $server);
        $request->setSession(new Session(new MockArraySessionStorage()));
        /** @var RequestStack $stack */
        $stack = self::getContainer()->get('request_stack');
        while ($stack->getCurrentRequest()) {
            $stack->pop();
        }
        $stack->push($request);

        return $request;
    }

    protected function token(string $id): string
    {
        return $this->csrf->getToken($id)->getValue();
    }
}
