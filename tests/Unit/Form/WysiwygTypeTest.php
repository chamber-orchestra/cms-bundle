<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Form;

use ChamberOrchestra\CmsBundle\Form\Type\WysiwygType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class WysiwygTypeTest extends TestCase
{
    public function testTheEditorGetsTheUploadTokenForItsRequests(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('/abc/upload/x');
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->expects(self::once())->method('getToken')->with('cms_upload')->willReturn(new CsrfToken('cms_upload', 'secret-value'));

        $view = new FormView();
        new WysiwygType($urls, $csrf)->finishView($view, $this->createStub(FormInterface::class), []);

        self::assertSame('secret-value', $view->vars['attr']['data-wysiwyg-token']);
        self::assertSame('/abc/upload/x', $view->vars['attr']['data-wysiwyg-upload-url']);
    }
}
