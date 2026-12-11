<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use ChamberOrchestra\CmsBundle\Controller\UploadController;
use ChamberOrchestra\FileBundle\NamingStrategy\HashingNamingStrategy;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\Validation;

final class UploadControllerCsrfTest extends CrudControllerTestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function entityClasses(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @\unlink($f);
        }
        parent::tearDown();
    }

    private function png(): UploadedFile
    {
        $im = new \Imagick();
        $im->newImage(2, 2, 'white', 'png');
        $path = \tempnam(\sys_get_temp_dir(), 'up-') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $im->getImageBlob());
        $this->tmp[] = $path;

        return new UploadedFile($path, 'a.png', null, \UPLOAD_ERR_OK, true);
    }

    private function call(string $action, ?string $tokenId, int $expectedStores): JsonResponse
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::exactly($expectedStores))->method('upload')->willReturn('editor/a.png');
        $storage->method('resolveUri')->willReturn('/uploads/editor/a.png');
        $resolver = $this->createMock(StorageResolver::class);
        $resolver->method('get')->willReturn($storage);

        $controller = new UploadController();
        $controller->setContainer(self::getContainer());
        $request = $this->pushRequest();
        $request->files->set('file', $this->png());
        if (null !== $tokenId) {
            $request->headers->set('X-CSRF-Token', $this->token($tokenId));
        }

        return $controller->$action($request, $resolver, new HashingNamingStrategy(), Validation::createValidator());
    }

    public function testImageUploadWithoutTokenStoresNothing(): void
    {
        $response = $this->call('image', null, 0);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testImageUploadWithAForeignTokenStoresNothing(): void
    {
        self::assertSame(403, $this->call('image', 'cms_move', 0)->getStatusCode());
    }

    public function testImageUploadWithTheTokenStoresOnce(): void
    {
        $response = $this->call('image', 'cms_upload', 1);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"location":"\/uploads\/editor\/a.png"}', $response->getContent());
    }

    public function testFileUploadWithoutTokenStoresNothing(): void
    {
        self::assertSame(403, $this->call('document', null, 0)->getStatusCode());
    }
}
