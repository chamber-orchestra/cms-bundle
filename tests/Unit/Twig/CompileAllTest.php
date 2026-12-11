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

final class CompileAllTest extends TestCase
{
    public function testEveryTemplateCompiles(): void
    {
        $twig = TwigHarness::create();
        $dir = \dirname(__DIR__, 3).'/src/Resources/views';
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = '@ChamberOrchestraCms/'.\ltrim(\substr((string) $file, \strlen($dir)), '/');
            $twig->load($name);
            ++$n;
        }
        self::assertGreaterThan(10, $n);
    }
}
