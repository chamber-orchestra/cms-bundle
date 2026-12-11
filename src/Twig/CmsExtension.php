<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class CmsExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        // the HTML of the editor, cleaned by the allowlist (see RichTextSanitizer)
        return [
            new TwigFilter('cms_rich_text', [CmsRuntime::class, 'richText'], ['is_safe' => ['html']]),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('_read', [CmsRuntime::class, 'read']),
        ];
    }
}
