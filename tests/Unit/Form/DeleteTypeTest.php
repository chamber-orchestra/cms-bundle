<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Form;

use ChamberOrchestra\CmsBundle\Form\Type\DeleteType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class DeleteTypeTest extends TestCase
{
    public function testCsrfIsForcedOnWhateverTheApplicationSetsGlobally(): void
    {
        // the form CSRF extension only fills the option when the type did not set it: the default of the type wins over `framework.form.csrf_protection: false`
        $resolver = new OptionsResolver();
        new DeleteType()->configureOptions($resolver);

        self::assertTrue($resolver->resolve(['class' => \stdClass::class])['csrf_protection']);
    }
}
