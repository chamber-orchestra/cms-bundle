<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Integrational\Entity\TestSortArticle;

/**
 * toggle, copy and move change data with a bare POST (no form): they need the CSRF token, and without a valid one nothing is changed.
 */
final class CsrfMutationsTest extends CrudControllerTestCase
{
    protected function entityClasses(): array
    {
        return [TestSortArticle::class];
    }

    private function article(): TestSortArticle
    {
        $a = new TestSortArticle();
        $a->title = 'A';
        $this->em->persist($a);
        $this->em->flush();

        return $a;
    }

    private function rows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM test_sort_article');
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return ['class' => TestSortArticle::class];
    }

    public function testToggleWithoutTokenIsRejectedAndChangesNothing(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest();

        try {
            $c->toggle($a);
            self::fail('a toggle without a token must be rejected');
        } catch (AccessDeniedHttpException) {
        }
        $this->em->clear();
        self::assertTrue($this->em->find(TestSortArticle::class, $a->getId())->isEnabled());
    }

    public function testToggleWithAForeignTokenIsRejected(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest()->request->set('_token', $this->token('cms_move'));

        $this->expectException(AccessDeniedHttpException::class);
        $c->toggle($a);
    }

    public function testToggleWithTheTokenWorksOnce(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest()->request->set('_token', $this->token('cms_toggle'));

        $response = $c->toggle($a);
        // a redirect to an HTML page, not a JSON envelope: the form is a native one (data-type="manual" in the list)
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(302, $response->getStatusCode());
        $this->em->clear();
        self::assertFalse($this->em->find(TestSortArticle::class, $a->getId())->isEnabled());
    }

    public function testCopyWithoutTokenIsRejectedAndCopiesNothing(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest();

        try {
            $c->copy($a);
            self::fail('a copy without a token must be rejected');
        } catch (AccessDeniedHttpException) {
        }
        self::assertSame(1, $this->rows());
    }

    public function testCopyWithAnInvalidTokenIsRejectedAndCopiesNothing(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest()->request->set('_token', 'forged');

        try {
            $c->copy($a);
            self::fail('a copy with an invalid token must be rejected');
        } catch (AccessDeniedHttpException) {
        }
        self::assertSame(1, $this->rows());
    }

    public function testCopyWithTheTokenCopiesOnce(): void
    {
        $a = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest()->request->set('_token', $this->token('cms_copy'));

        $c->copy($a);
        self::assertSame(2, $this->rows());
    }

    public function testMoveWithoutTokenIsRejected(): void
    {
        $a = $this->article();
        $b = $this->article();
        $before = [$a->getSortOrder(), $b->getSortOrder()];
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest();

        try {
            $c->move($b, 'up');
            self::fail('a move without a token must be rejected');
        } catch (AccessDeniedHttpException) {
        }
        $this->em->clear();
        self::assertSame($before, [$this->em->find(TestSortArticle::class, $a->getId())->getSortOrder(), $this->em->find(TestSortArticle::class, $b->getId())->getSortOrder()]);
    }

    public function testMoveWithTheTokenInTheHeaderWorks(): void
    {
        $a = $this->article();
        $b = $this->article();
        $c = $this->controller(TestSortController::class, $this->options());
        $this->pushRequest()->headers->set('X-CSRF-Token', $this->token('cms_move'));

        $c->move($b, 'up');
        $this->em->clear();
        self::assertLessThan($this->em->find(TestSortArticle::class, $a->getId())->getSortOrder(), $this->em->find(TestSortArticle::class, $b->getId())->getSortOrder());
    }
}
