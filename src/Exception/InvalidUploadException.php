<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Exception;

/**
 * An uploaded file is not what the upload policy allows (see UploadPolicy); nothing was stored.
 */
class InvalidUploadException extends RuntimeException
{
}
