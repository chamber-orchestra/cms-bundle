<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Form\Type;

use ChamberOrchestra\CmsBundle\Entity\ContentEntry;
use ChamberOrchestra\CmsBundle\Form\Dto\DeleteDto;
use ChamberOrchestra\FormBundle\Type\HiddenEntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class DeleteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var object|null $owner */
        $owner = $options['owner'];
        $builder
            ->add('entity', HiddenEntityType::class, [
                'class' => $options['class'],
                'required' => true,
                'constraints' => $this->entityConstraints($owner),
            ])
            ->add('targetPath', HiddenType::class, [
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'DELETE',
            // forced like in the bulk forms: a delete must not depend on the global form setting
            'csrf_protection' => true,
            'class' => null,
            // the owner of the content entries that may be deleted with this form: a hidden id of an entry of another owner is rejected
            'owner' => null,
            'data_class' => DeleteDto::class,
        ]);
        $resolver->setAllowedTypes('owner', ['null', 'object']);

        $resolver->setRequired('class');
    }

    /**
     * @return list<Constraint>
     */
    private function entityConstraints(?object $owner): array
    {
        $constraints = [new NotBlank()];
        if (null !== $owner) {
            $constraints[] = new Callback(static function (mixed $entity, ExecutionContextInterface $context) use ($owner): void {
                if (!$entity instanceof ContentEntry || !$entity->isOwnedBy($owner)) {
                    $context->buildViolation('This value is not valid.')->addViolation();
                }
            });
        }

        return $constraints;
    }
}
