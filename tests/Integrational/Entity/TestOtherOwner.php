<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Another owner of content entries with the same numeric ids as TestArticle. */
#[ORM\Entity]
#[ORM\Table(name: 'test_other_owner')]
class TestOtherOwner
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
