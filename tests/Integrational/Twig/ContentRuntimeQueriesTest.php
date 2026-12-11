<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Twig;

use ChamberOrchestra\CmsBundle\Entity\ContentEntry;
use ChamberOrchestra\CmsBundle\Entity\ContentType;
use ChamberOrchestra\CmsBundle\Repository\ContentEntryRepository;
use ChamberOrchestra\CmsBundle\Twig\ContentRuntime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Integrational\CmsKernel;
use Tests\Integrational\Entity\TestArticle;
use Tests\Integrational\StatementLog;
use Tests\Unit\Twig\TwigHarness;

/**
 * Rendering the entries of an owner reads their content types: in the one query of the entries, not one more for each type.
 */
final class ContentRuntimeQueriesTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return CmsKernel::class;
    }

    public function testEntriesOfManyTypesAreRenderedWithOneSelect(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $metas = [$em->getClassMetadata(TestArticle::class), $em->getClassMetadata(ContentType::class), $em->getClassMetadata(ContentEntry::class)];
        $tool->dropSchema($metas);
        $tool->createSchema($metas);

        $owner = new TestArticle();
        $em->persist($owner);
        $types = [];
        foreach (['text', 'gallery', 'quote', 'video', 'faq'] as $name) {
            $types[$name] = new ContentType($name);
            $types[$name]->setSchema([['name' => 'body', 'type' => 'text']]);
            $em->persist($types[$name]);
        }
        $em->flush();
        for ($i = 0; $i < 30; ++$i) {
            $entry = new ContentEntry($types[\array_keys($types)[$i % 5]]);
            $entry->setOwnerClass(TestArticle::class);
            $entry->setOwnerId((string) $owner->getId());
            $entry->setData(['body' => 'Text '.$i]);
            $em->persist($entry);
        }
        $em->flush();
        $em->clear();
        $owner = $em->find(TestArticle::class, $owner->getId());

        /** @var ContentEntryRepository $repository */
        $repository = $em->getRepository(ContentEntry::class);
        $runtime = new ContentRuntime($repository, TwigHarness::create(), $em);

        StatementLog::reset();
        $html = '';
        foreach ($runtime->getEntriesFor($owner) as $entry) {
            $html .= $runtime->renderEntry($entry);
        }

        $selects = StatementLog::count('/^SELECT/');
        \fwrite(\STDERR, \sprintf("\n[measure] content entries: 30 entries of 5 types -> %d SELECT statements\n", $selects));
        self::assertStringContainsString('Text 29', $html);
        self::assertSame(1, $selects);
    }
}
