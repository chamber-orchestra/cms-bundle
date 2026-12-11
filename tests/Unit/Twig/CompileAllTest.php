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
        TwigHarness::$stubbed = [];
        $deprecations = [];
        \set_error_handler(static function (int $no, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED | \E_DEPRECATED);
        try {
            $twig = TwigHarness::create();
            $this->compileAll($twig);
        } finally {
            \restore_error_handler();
        }

        // the templates use only what Twig and the extensions provide, and nothing the current Twig deprecates (it is removed in Twig 4)
        self::assertSame([], $deprecations);
        self::assertSame([], \array_keys(TwigHarness::$stubbed));
    }

    private function compileAll(\Twig\Environment $twig): void
    {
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
