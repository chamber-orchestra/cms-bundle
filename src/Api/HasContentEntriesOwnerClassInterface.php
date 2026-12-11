<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Api;

/**
 * The class of the entity the content entries belong to. With it the entries are found by the class and the id together; the id alone (HasContentEntriesInterface)
 * mixes the entries of two entity classes that have the same id.
 */
interface HasContentEntriesOwnerClassInterface extends HasContentEntriesInterface
{
    /**
     * @return class-string
     */
    public function getOwnerClass(): string;
}
