<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Form\Type;

use ChamberOrchestra\CmsBundle\Upload\UploadPolicy;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ImageType extends FileType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);

        $resolver->setDefaults([
            'required' => false,
            'attr' => ['accept' => 'image/*'],
            'mime_types' => UploadPolicy::IMAGE_TYPES,
            'extensions' => UploadPolicy::IMAGE_EXTENSIONS,
            // type, extension, bytes and pixels as the upload of the editor has them
            'constraints' => [UploadPolicy::image()],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'dev_image';
    }
}
