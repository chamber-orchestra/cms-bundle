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
use Symfony\Component\HttpFoundation\Response;

final class TestExportController extends AbstractCrudController
{
    public function export(): Response
    {
        $response = $this->doExport();
        \assert($response instanceof Response);

        return $response;
    }
}
