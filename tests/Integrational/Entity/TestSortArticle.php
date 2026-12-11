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
use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\ToggleInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Entity\GeneratedIdTrait;
use ChamberOrchestra\DoctrineSortBundle\Contracts\Entity\SortInterface;
use ChamberOrchestra\DoctrineSortBundle\Entity\SortTrait;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'test_sort_article')]
class TestSortArticle implements ToggleInterface, SortInterface, CopyInterface
{
    use GeneratedIdTrait;
    use SortTrait;

    #[ORM\Column(type: 'string')]
    public string $title = '';

    #[ORM\Column(type: 'boolean')]
    private bool $enabled = true;

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function toggle(): void
    {
        $this->enabled = !$this->enabled;
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;
    }
}
