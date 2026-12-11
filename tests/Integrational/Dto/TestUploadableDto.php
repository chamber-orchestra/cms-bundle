<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Dto;

use ChamberOrchestra\CmsBundle\Form\Dto\DtoInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Uid\Uuid;
use Tests\Integrational\Entity\TestUploadable;

class TestUploadableDto implements DtoInterface
{
    public ?File $file = null;

    public function getId(): ?Uuid
    {
        return null;
    }

    public function getEntityClass(): string
    {
        return TestUploadable::class;
    }
}
