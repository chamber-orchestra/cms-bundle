<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Integrational\Entity\TestArticle;

/**
 * The streaming export keeps streaming (a StreamedResponse over a database iterator) and does not hand a formula to the spreadsheet.
 */
final class CsvExportInjectionTest extends CrudControllerTestCase
{
    protected function entityClasses(): array
    {
        return [TestArticle::class];
    }

    public function testExportNeutralisesFormulasAndKeepsNumbersAndText(): void
    {
        foreach (['=HYPERLINK("http://evil","x")', '+cmd|calc', 'Привет; мир', '-12.5'] as $title) {
            $a = new TestArticle();
            $a->title = $title;
            $this->em->persist($a);
        }
        $this->em->flush();
        $this->em->clear();

        $c = $this->controller(TestExportController::class, ['class' => TestArticle::class, 'index' => ['fields' => ['id', 'title']]]);
        $this->pushRequest('GET');
        $response = $c->export();

        self::assertInstanceOf(StreamedResponse::class, $response);
        \ob_start();
        $response->sendContent();
        $csv = (string) \ob_get_clean();

        self::assertStringContainsString("'=HYPERLINK(", $csv);
        self::assertStringContainsString("'+cmd|calc", $csv);
        self::assertStringContainsString('"Привет; мир"', $csv);
        self::assertMatchesRegularExpression('/^\d+;-12\.5$/m', $csv, 'a number is left alone');
        self::assertDoesNotMatchRegularExpression('/(^|;)"?=/m', $csv);
    }
}
