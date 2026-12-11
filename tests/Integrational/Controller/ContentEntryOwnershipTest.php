<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use ChamberOrchestra\CmsBundle\Entity\ContentEntry;
use ChamberOrchestra\CmsBundle\Entity\ContentType;
use ChamberOrchestra\CmsBundle\Form\Dto\DeleteDto;
use ChamberOrchestra\CmsBundle\Form\Type\DeleteType;
use ChamberOrchestra\CmsBundle\Repository\ContentEntryRepository;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Integrational\Entity\TestArticle;
use Tests\Integrational\Entity\TestOtherOwner;

/**
 * An entry of one owner is not reachable through the URL (or the hidden id) of another one; the same numeric id of two owner classes is not the same owner.
 */
final class ContentEntryOwnershipTest extends CrudControllerTestCase
{
    private TestArticle $a;
    private TestArticle $b;
    private TestOtherOwner $other;
    private ContentEntry $entryA;
    private ContentEntry $entryB;
    private ContentEntry $entryOther;

    protected function entityClasses(): array
    {
        return [TestArticle::class, TestOtherOwner::class, ContentType::class, ContentEntry::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $type = new ContentType('text');
        $this->a = new TestArticle();
        $this->b = new TestArticle();
        $this->other = new TestOtherOwner();
        $this->em->persist($type);
        foreach ([$this->a, $this->b, $this->other] as $owner) {
            $this->em->persist($owner);
        }
        $this->em->flush();
        // the same numeric id (1) of two owner classes: TestArticle #1 and TestOtherOwner #1
        self::assertSame($this->a->getId(), $this->other->getId());
        $this->entryA = $this->entry($type, $this->a);
        $this->entryB = $this->entry($type, $this->b);
        $this->entryOther = $this->entry($type, $this->other);
        $this->em->flush();
        $this->em->clear();
    }

    private function entry(ContentType $type, object $owner): ContentEntry
    {
        $entry = new ContentEntry($type);
        $entry->setOwnerClass($owner::class);
        $entry->setOwnerId((string) $owner->getId());
        $this->em->persist($entry);

        return $entry;
    }

    private function controller2(): TestEntriesController
    {
        /** @var TestEntriesController $c */
        $c = $this->controller(TestEntriesController::class, ['class' => TestArticle::class]);

        return $c;
    }

    public function testRepositoryFindsOnlyTheEntryOfTheOwner(): void
    {
        /** @var ContentEntryRepository $repo */
        $repo = $this->em->getRepository(ContentEntry::class);
        $a = $this->em->find(TestArticle::class, $this->a->getId());
        $b = $this->em->find(TestArticle::class, $this->b->getId());

        self::assertSame((string) $this->entryA->getId(), (string) $repo->findOneOfOwner($a, (string) $this->entryA->getId())?->getId());
        self::assertNull($repo->findOneOfOwner($a, (string) $this->entryB->getId()), 'an entry of another owner');
        self::assertNull($repo->findOneOfOwner($b, (string) $this->entryOther->getId()), 'an entry of another owner class with the same numeric id');
        self::assertNull($repo->findOneOfOwner($a, (string) $this->entryOther->getId()), 'the same numeric owner id of another class');
        self::assertNull($repo->findOneOfOwner($a, 'not-a-uuid'));
        self::assertCount(1, $repo->findByOwner($a));
    }

    public function testMoveOfAnEntryOfAnotherOwnerIsNotFound(): void
    {
        $c = $this->controller2();
        $request = $this->pushRequest();
        $request->request->set('_token', $this->token('cms_entries_move'));
        $a = $this->em->find(TestArticle::class, $this->a->getId());

        $this->expectException(NotFoundHttpException::class);
        $c->entriesMove($a, (string) $this->entryB->getId(), 'up');
    }

    /**
     * @return iterable<string, array{0: ?string, 1: class-string<\Throwable>}>
     */
    public static function badMoveTokens(): iterable
    {
        yield 'missing token' => [null, AccessDeniedHttpException::class];
        yield 'token of another id' => ['cms_move', AccessDeniedHttpException::class];
        yield 'array token' => ['array', BadRequestException::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badMoveTokens')]
    public function testMoveWithABadTokenIsRejectedBeforeAnyChange(?string $kind, string $exception): void
    {
        $c = $this->controller2();
        $request = $this->pushRequest();
        if ('array' === $kind) {
            $request->request->set('_token', ['x']);
        } elseif (null !== $kind) {
            $request->request->set('_token', $this->token($kind));
        }
        $a = $this->em->find(TestArticle::class, $this->a->getId());
        $table = $this->em->getClassMetadata(ContentEntry::class)->getTableName();
        $before = $this->em->getConnection()->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', $table));

        try {
            $c->entriesMove($a, (string) $this->entryA->getId(), 'up');
            self::fail('a move with a bad token must be rejected');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }
        self::assertSame($before, $this->em->getConnection()->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', $table)));
    }

    public function testUpdateOfAnEntryOfAnotherOwnerClassIsNotFound(): void
    {
        $c = $this->controller2();
        $this->pushRequest();
        $a = $this->em->find(TestArticle::class, $this->a->getId());

        $this->expectException(NotFoundHttpException::class);
        $c->entriesUpdate($a, (string) $this->entryOther->getId());
    }

    public function testDeleteFormRejectsAHiddenIdOfAnotherOwner(): void
    {
        $this->pushRequest();
        /** @var FormFactoryInterface $forms */
        $forms = self::getContainer()->get('test.form_factory');
        $a = $this->em->find(TestArticle::class, $this->a->getId());

        $foreign = $forms->create(DeleteType::class, new DeleteDto(ContentEntry::class), ['class' => ContentEntry::class, 'owner' => $a, 'csrf_protection' => false]);
        $foreign->submit(['entity' => (string) $this->entryB->getId()]);
        self::assertFalse($foreign->isValid());

        $sameNumber = $forms->create(DeleteType::class, new DeleteDto(ContentEntry::class), ['class' => ContentEntry::class, 'owner' => $a, 'csrf_protection' => false]);
        $sameNumber->submit(['entity' => (string) $this->entryOther->getId()]);
        self::assertFalse($sameNumber->isValid());

        $own = $forms->create(DeleteType::class, new DeleteDto(ContentEntry::class), ['class' => ContentEntry::class, 'owner' => $a, 'csrf_protection' => false]);
        $own->submit(['entity' => (string) $this->entryA->getId()]);
        self::assertTrue($own->isValid(), (string) $own->getErrors(true));
    }

    public function testDeleteThroughTheControllerAnswersWithAValidationFailureAndDeletesNothing(): void
    {
        $c = $this->controller2();
        $request = $this->pushRequest('DELETE');
        $request->request->set('delete', ['entity' => (string) $this->entryB->getId(), '_token' => $this->token('delete')]);
        $a = $this->em->find(TestArticle::class, $this->a->getId());

        $response = $c->entriesDelete($a);

        self::assertInstanceOf(\ChamberOrchestra\ViewBundle\View\ViewInterface::class, $response);
        self::assertInstanceOf(\ChamberOrchestra\FormBundle\View\ValidationFailedView::class, $response);
        $this->em->clear();
        self::assertNotNull($this->em->find(ContentEntry::class, $this->entryB->getId()));
    }

    public function testDeleteThroughTheControllerRemovesTheEntryOfTheOwner(): void
    {
        $c = $this->controller2();
        $request = $this->pushRequest('DELETE');
        $request->request->set('delete', ['entity' => (string) $this->entryA->getId(), '_token' => $this->token('delete')]);
        $a = $this->em->find(TestArticle::class, $this->a->getId());

        $c->entriesDelete($a);

        $this->em->clear();
        $entry = $this->em->find(ContentEntry::class, $this->entryA->getId());
        self::assertTrue(null === $entry || $entry->isDeleted(), 'the entry is deleted (soft)');
        self::assertNotNull($this->em->find(ContentEntry::class, $this->entryOther->getId()));
    }
}
