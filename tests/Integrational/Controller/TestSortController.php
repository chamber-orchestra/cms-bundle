<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use ChamberOrchestra\CmsBundle\Controller\AbstractCrudController;
use ChamberOrchestra\CmsBundle\Controller\SupportsCopyOperation;
use ChamberOrchestra\CmsBundle\Controller\SupportsMoveOperation;
use ChamberOrchestra\CmsBundle\Controller\SupportsToggleOperation;

final class TestSortController extends AbstractCrudController
{
    use SupportsCopyOperation;
    use SupportsMoveOperation;
    use SupportsToggleOperation;
}
