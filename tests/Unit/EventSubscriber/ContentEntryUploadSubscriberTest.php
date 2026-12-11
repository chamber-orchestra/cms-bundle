<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\EventSubscriber;

use ChamberOrchestra\CmsBundle\Entity\ContentEntry;
use ChamberOrchestra\CmsBundle\Entity\ContentType;
use ChamberOrchestra\CmsBundle\EventSubscriber\ContentEntryUploadSubscriber;
use ChamberOrchestra\CmsBundle\Exception\InvalidUploadException;
use ChamberOrchestra\FileBundle\NamingStrategy\HashingNamingStrategy;
use ChamberOrchestra\FileBundle\Storage\StorageInterface;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * The last guard: a file stored with a content entry follows the same limits as the upload of the editor, also when it did not come through a form.
 */
final class ContentEntryUploadSubscriberTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @\unlink($f);
        }
    }

    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = \tempnam(\sys_get_temp_dir(), 'up-') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $bytes);
        $this->tmp[] = $path;

        return new UploadedFile($path, $name, null, \UPLOAD_ERR_OK, true);
    }

    private function subscriber(int $stores): ContentEntryUploadSubscriber
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects(self::exactly($stores))->method('upload')->willReturn('a/b.png');
        $storage->method('resolveUri')->willReturn('/uploads/a/b.png');
        $resolver = $this->createMock(StorageResolver::class);
        $resolver->method('get')->willReturn($storage);

        return new ContentEntryUploadSubscriber($resolver, new HashingNamingStrategy(), Validation::createValidator());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(ContentEntryUploadSubscriber $subscriber, array $data): ContentEntry
    {
        $entry = new ContentEntry(new ContentType('t'));
        $entry->setData($data);
        $subscriber->prePersist(new PrePersistEventArgs($entry, $this->createStub(EntityManagerInterface::class)));

        return $entry;
    }

    public function testASvgIsRejectedAndNothingIsStored(): void
    {
        $this->expectException(InvalidUploadException::class);
        $this->persist($this->subscriber(0), ['pic' => $this->upload('<svg onload="alert(1)"/>', 'a.svg')]);
    }

    public function testAScriptInANestedCollectionIsRejectedAndNothingIsStored(): void
    {
        $this->expectException(InvalidUploadException::class);
        $this->persist($this->subscriber(0), ['items' => [['file' => $this->upload('<?php system("id");', 'a.php')]]]);
    }

    public function testAPictureIsStored(): void
    {
        $im = new \Imagick();
        $im->newImage(2, 2, 'white', 'png');
        $entry = $this->persist($this->subscriber(1), ['pic' => $this->upload($im->getImageBlob(), 'a.png')]);

        self::assertSame('/uploads/a/b.png', $entry->getData()['pic']);
    }

    public function testABadFileStoresNoneOfItsNeighbours(): void
    {
        $im = new \Imagick();
        $im->newImage(2, 2, 'white', 'png');

        $this->expectException(InvalidUploadException::class);
        $this->persist($this->subscriber(0), ['good' => $this->upload($im->getImageBlob(), 'a.png'), 'bad' => $this->upload('<svg onload="alert(1)"/>', 'a.svg')]);
    }
}
