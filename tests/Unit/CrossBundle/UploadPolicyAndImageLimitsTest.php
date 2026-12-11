<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\CrossBundle;

use ChamberOrchestra\CmsBundle\Upload\UploadPolicy;
use ChamberOrchestra\ImageBundle\Exception\SourceLimitExceededException;
use ChamberOrchestra\ImageBundle\Imagine\Filter\SourceLimits;
use ChamberOrchestra\ImageBundle\Model\FileBinary;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validation;

/**
 * What the admin accepts as a picture the image bundle can process with its default source limits (bytes, pixels, frames), and what it refuses is not left to the image bundle.
 */
final class UploadPolicyAndImageLimitsTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        @\unlink($this->path);
    }

    private function png(int $side): UploadedFile
    {
        $im = new \Imagick();
        $im->newImage($side, $side, 'white', 'png');
        $this->path = \tempnam(\sys_get_temp_dir(), 'img-') ?: throw new \RuntimeException('tmp');
        \file_put_contents($this->path, $im->getImageBlob());

        return new UploadedFile($this->path, 'a.png', null, \UPLOAD_ERR_OK, true);
    }

    public function testAPictureAtTheLimitOfTheAdminIsAcceptableToTheImageBundle(): void
    {
        $side = (int) \floor(\sqrt(UploadPolicy::MAX_PIXELS));
        $file = $this->png($side);

        self::assertNull(UploadPolicy::violation(Validation::createValidator(), $file));
        new SourceLimits()->assertAcceptable(new FileBinary($this->path, 'image/png', 'png'));
        $this->addToAssertionCount(1);
    }

    public function testAPictureOverTheLimitOfTheAdminIsRefusedByTheAdminFirst(): void
    {
        $file = $this->png((int) \ceil(\sqrt(UploadPolicy::MAX_PIXELS)) + 10);

        self::assertNotNull(UploadPolicy::violation(Validation::createValidator(), $file));
        // the image bundle's own limit is wider: the admin's is the stricter gate
        new SourceLimits()->assertAcceptable(new FileBinary($this->path, 'image/png', 'png'));
        $this->addToAssertionCount(1);
    }

    public function testTheLimitOfTheImageBundleIsStillThere(): void
    {
        $this->png(2);
        $this->expectException(SourceLimitExceededException::class);
        new SourceLimits(maxPixels: 1)->assertAcceptable(new FileBinary($this->path, 'image/png', 'png'));
    }
}
