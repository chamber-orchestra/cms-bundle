<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Sanitizer;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * The server-side allowlist for the HTML of the editor (`wysiwyg` fields): what the editor makes stays, everything else (scripts, event handlers, `javascript:` and `data:`
 * links, frames, forms, inline styles) is dropped. `strip_tags` is not a protection: it keeps attributes.
 */
final class RichTextSanitizer
{
    private ?HtmlSanitizerInterface $sanitizer = null;

    public function sanitize(string $html): string
    {
        return $this->sanitizer()->sanitize($html);
    }

    private function sanitizer(): HtmlSanitizerInterface
    {
        if (null !== $this->sanitizer) {
            return $this->sanitizer;
        }

        $config = new HtmlSanitizerConfig()
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeMedias()
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(2_000_000);

        foreach (['p', 'br', 'hr', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'small', 'mark', 'blockquote', 'pre', 'code', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figure', 'figcaption', 'thead', 'tbody', 'tfoot', 'tr'] as $element) {
            $config = $config->allowElement($element, ['class']);
        }
        $config = $config
            ->allowElement('a', ['href', 'title', 'target', 'class'])
            ->allowElement('img', ['src', 'alt', 'title', 'width', 'height', 'class'])
            ->allowElement('table', ['class'])
            ->allowElement('th', ['colspan', 'rowspan', 'scope', 'class'])
            ->allowElement('td', ['colspan', 'rowspan', 'class'])
            ->allowElement('col', ['span'])
            ->allowElement('colgroup', ['span']);

        return $this->sanitizer = new HtmlSanitizer($config);
    }
}
