<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;

/**
 * The form component (component/form) sends EVERY form by XHR and expects a JSON envelope, unless the form has data-type="manual".
 * A form that answers with a redirect or HTML (list actions, bulk, filter, audit, login, search) must opt out, or the click is
 * a double submit and an unhandled rejection. Only the listed templates hold envelope (AJAX) forms.
 */
final class FormsOptOutTest extends TestCase
{
    private const AJAX_TEMPLATES = [
        'crud/create.html.twig', 'crud/create.quick.html.twig', 'crud/update.fragment.html.twig',
        'crud/delete.modal.html.twig', 'crud/delete.fragment.html.twig', 'form/layout.html.twig',
    ];

    public function testEveryFormOptsOutUnlessItIsAnAjaxForm(): void
    {
        $dir = \dirname(__DIR__, 3).'/src/Resources/views';
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = \substr($file->getPathname(), \strlen($dir) + 1);
            $source = (string) \file_get_contents($file->getPathname());
            self::assertStringNotContainsString('data-manual', $source, $name.': the component reads data-type="manual" only');
            if (\in_array($name, self::AJAX_TEMPLATES, true)) {
                continue;
            }
            \preg_match_all('/<form\b[^>]*>|form_start\((?:[^()]|\([^()]*\))*\)/s', $source, $m);
            foreach ($m[0] as $call) {
                ++$checked;
                self::assertMatchesRegularExpression('/data-type(?:"|\')?\s*[:=]\s*(?:"|\')manual/', $call, $name.': '.$call);
            }
        }
        self::assertGreaterThanOrEqual(9, $checked);
    }
}
