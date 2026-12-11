<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Upload;

use ChamberOrchestra\CmsBundle\Upload\UploadPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class UploadPolicyTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @\unlink($file);
        }
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidator();
    }

    private function upload(string $bytes, string $clientName): UploadedFile
    {
        $path = \tempnam(\sys_get_temp_dir(), 'up-') ?: throw new \RuntimeException('tmp');
        \file_put_contents($path, $bytes);
        $this->files[] = $path;

        return new UploadedFile($path, $clientName, null, \UPLOAD_ERR_OK, true);
    }

    private static function png(int $w = 2, int $h = 2): string
    {
        $im = new \Imagick();
        $im->newImage($w, $h, 'white', 'png');

        return $im->getImageBlob();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejected(): iterable
    {
        yield 'php as jpg' => ['<?php echo 1;', 'shell.jpg'];
        yield 'html as png' => ['<html><script>alert(1)</script></html>', 'x.png'];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'x.svg'];
        yield 'png with a php extension' => [self::png(), 'x.php'];
        yield 'png called pdf' => [self::png(), 'x.pdf'];
    }

    #[DataProvider('rejected')]
    public function testDangerousFilesAreRejected(string $bytes, string $name): void
    {
        $file = $this->upload($bytes, $name);

        self::assertNotNull(UploadPolicy::violation($this->validator(), $file), $name);
    }

    public function testAnImageIsAccepted(): void
    {
        self::assertNull(UploadPolicy::violation($this->validator(), $this->upload(self::png(), 'a.png')));
    }

    public function testATextDocumentIsAccepted(): void
    {
        self::assertNull(UploadPolicy::violation($this->validator(), $this->upload("a;b\n1;2\n", 'a.csv')));
    }

    public function testTooManyPixelsAreRejected(): void
    {
        $side = (int) \ceil(\sqrt(UploadPolicy::MAX_PIXELS)) + 10;
        $file = $this->upload(self::png($side, $side), 'big.png');

        self::assertNotNull(UploadPolicy::violation($this->validator(), $file));
    }

    public function testTooManyBytesAreRejected(): void
    {
        $file = $this->upload(\str_repeat('a', 11 * 1024 * 1024), 'big.txt');

        self::assertNotNull(UploadPolicy::violation($this->validator(), $file));
    }

    public function testImageConstraintsKeepTheLimitsOfTheController(): void
    {
        $image = UploadPolicy::image();

        self::assertSame(UploadPolicy::IMAGE_TYPES, $image->mimeTypes);
        self::assertEquals(UploadPolicy::MAX_PIXELS, $image->maxPixels);
        self::assertTrue($image->detectCorrupted);
    }
}
