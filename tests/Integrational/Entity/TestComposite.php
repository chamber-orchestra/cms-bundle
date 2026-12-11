<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Entity;

use ChamberOrchestra\CmsBundle\Contracts\Entity\CopyInterface;
use ChamberOrchestra\DoctrineClockBundle\Entity\TimestampTrait;
use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\SoftDeleteInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Entity\GeneratedIdTrait;
use ChamberOrchestra\DoctrineExtensionsBundle\Entity\SoftDeleteTrait;
use ChamberOrchestra\DoctrineSlugBundle\Entity\SlugTrait;
use ChamberOrchestra\DoctrineSortBundle\Contracts\Entity\SortInterface;
use ChamberOrchestra\DoctrineSortBundle\Entity\SortTrait;
use Doctrine\ORM\Mapping as ORM;

/** An entity with the id, the clock, the slug, the sort order and the soft delete of the extension bundles together. */
#[ORM\Entity]
#[ORM\Table(name: 'test_composite')]
class TestComposite implements SortInterface, SoftDeleteInterface, CopyInterface
{
    use GeneratedIdTrait;
    use SlugTrait;
    use SoftDeleteTrait;
    use SortTrait;
    use TimestampTrait;
}
