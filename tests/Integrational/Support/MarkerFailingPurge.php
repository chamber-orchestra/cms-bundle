<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Support;

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;

/**
 * Runs before the image-bundle purge of the variants and fails while the marker file exists (the purge is then not done).
 */
final class MarkerFailingPurge
{
    public function __construct(private readonly string $marker)
    {
    }

    public function __invoke(FileInvalidationEvent $event): void
    {
        if (\is_file($this->marker)) {
            throw new \RuntimeException('purge down');
        }
    }
}
