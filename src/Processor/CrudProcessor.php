<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Processor;

use ChamberOrchestra\CmsBundle\Events\CreateEvent;
use ChamberOrchestra\CmsBundle\Events\DeleteEvent;
use ChamberOrchestra\CmsBundle\Events\PostSyncEvent;
use ChamberOrchestra\CmsBundle\Events\SyncEvent;
use ChamberOrchestra\CmsBundle\Events\UpdateEvent;
use ChamberOrchestra\CmsBundle\Form\Dto\BulkOperationDto;
use ChamberOrchestra\CmsBundle\Form\Dto\BulkUpdateDto;
use ChamberOrchestra\CmsBundle\Form\Dto\DeleteDto;
use ChamberOrchestra\CmsBundle\Form\Dto\DtoInterface;
use ChamberOrchestra\CmsBundle\Processor\Utils\CrudUtils;
use ChamberOrchestra\CmsBundle\Util\RealClass;
use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\SoftDeleteInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\ToggleInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Repository\EntityRepository;
use ChamberOrchestra\DoctrineSortBundle\Contracts\Entity\SortInterface;
use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\FileBundle\Mapping\Attribute\UploadableProperty;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use ChamberOrchestra\MetadataBundle\EventSubscriber\MetadataConfigurationTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\OneToOne;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class CrudProcessor implements CrudProcessorInterface
{
    use MetadataConfigurationTrait;
    use SortProcessorTrait;

    /** How many rows of a bulk operation the unit of work holds at once. */
    protected const int BULK_BATCH = 100;

    public function __construct(
        protected EntityManagerInterface $em,
        protected EventDispatcherInterface $dispatcher,
        protected CrudUtils $utils,
        protected Instantiator $instantiator,
        /** removes the files replaced or deleted by a transaction once it has committed (the file bundle): the processor asks it to work after its own commit */
        protected ?Outbox $outbox = null,
    ) {
    }

    public function create(DtoInterface $dto): object
    {
        $meta = $this->em->getClassMetadata($dto->getEntityClass());
        $this->em->beginTransaction();
        try {
            $entity = $this->newInstance($dto, $dto->getEntityClass());
            $this->dispatcher->dispatch(new CreateEvent($meta, $entity));
            $this->sync($dto, $entity);
            $this->dispatcher->dispatch(new SyncEvent($meta, $entity, $dto));
            $this->dispatcher->dispatch(new PostSyncEvent($meta, $entity));
            $this->em->persist($entity);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }

        return $entity;
    }

    public function update(DtoInterface $dto, object $entity): void
    {
        $meta = $this->em->getClassMetadata($dto->getEntityClass());
        $this->em->beginTransaction();
        try {
            $this->dispatcher->dispatch(new UpdateEvent($meta, $entity));
            $this->sync($dto, $entity);
            $this->dispatcher->dispatch(new SyncEvent($meta, $entity, $dto));
            $this->dispatcher->dispatch(new PostSyncEvent($meta, $entity));
            $this->em->persist($entity);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    public function updateEmbeddable(DtoInterface $dto, object $entity, object $embeddable): void
    {
        $meta = $this->em->getClassMetadata(RealClass::of($entity));
        $this->em->beginTransaction();
        try {
            $this->dispatcher->dispatch(new UpdateEvent($meta, $entity));
            $this->sync($dto, $embeddable);
            $this->dispatcher->dispatch(new SyncEvent($meta, $embeddable, $dto));
            $this->dispatcher->dispatch(new PostSyncEvent($meta, $entity));
            $this->em->persist($entity);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    public function delete(DtoInterface $dto, object $entity): void
    {
        $meta = $this->em->getClassMetadata($dto->getEntityClass());
        $this->em->beginTransaction();
        try {
            $this->deleteEntity($meta, $dto, $entity);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    /**
     * @param class-string $class
     */
    public function bulkDelete(BulkOperationDto $dto, string $class): void
    {
        $meta = $this->em->getClassMetadata($class);
        $ids = $this->bulkIds($dto, $class);
        $this->em->beginTransaction();
        try {
            $this->eachBulkBatch($class, $ids, function (object $entity) use ($meta, $class): void {
                $delete = new DeleteDto($class);
                $delete->entity = $entity;
                $this->deleteEntity($meta, $delete, $entity);
            });
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    /**
     * Gives every selected row the same values: the events of an update are dispatched for each, the rows are saved in one transaction (in batches, see {@see self::BULK_BATCH}).
     *
     * @param class-string         $class
     * @param array<string, mixed> $values field => value (properties of the entity, written as the form of an edit writes them)
     *
     * @return int how many rows were changed
     */
    public function bulkUpdate(BulkUpdateDto $dto, string $class, array $values): int
    {
        $meta = $this->em->getClassMetadata($class);
        $ids = $this->bulkIds($dto, $class);
        $count = 0;
        $this->em->beginTransaction();
        try {
            $this->eachBulkBatch($class, $ids, function (object $entity) use ($meta, $values, &$count): void {
                $this->dispatcher->dispatch(new UpdateEvent($meta, $entity));
                foreach ($values as $field => $value) {
                    $meta->getReflectionProperty($field)?->setValue($entity, $value);
                }
                $this->dispatcher->dispatch(new PostSyncEvent($meta, $entity));
                $this->em->persist($entity);
                ++$count;
            });
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }

        return $count;
    }

    /**
     * The ids are read before the transaction opens: it is shorter by that read, and the rows themselves are read inside it, batch by batch.
     *
     * @param class-string $class
     *
     * @return list<mixed>
     */
    private function bulkIds(BulkOperationDto|BulkUpdateDto $dto, string $class): array
    {
        if ($dto->all) {
            /** @var EntityRepository $er */
            $er = $this->em->getRepository($class);

            return $er->indexBy();
        }

        return \explode(',', (string) $dto->entities);
    }

    /**
     * Loads the rows of the ids {@see self::BULK_BATCH} at a time, calls $apply for each, and flushes the batch inside the open transaction: one transaction, so all or nothing, but
     * the unit of work holds one batch, not every row (the saved rows of the batch are detached, nothing else is touched). Events, lifecycle callbacks and the journal work as before.
     *
     * @param class-string           $class
     * @param list<mixed>            $ids
     * @param \Closure(object): void $apply
     */
    private function eachBulkBatch(string $class, array $ids, \Closure $apply): void
    {
        /** @var EntityRepository $er */
        $er = $this->em->getRepository($class);
        foreach (\array_chunk($ids, self::BULK_BATCH) as $batch) {
            $entities = $er->findBy(['id' => $batch]);
            foreach ($entities as $entity) {
                $apply($entity);
            }
            $this->em->flush();
            foreach ($entities as $entity) {
                $this->em->detach($entity);
            }
        }
    }

    /**
     * @param ClassMetadata<object> $meta
     */
    private function deleteEntity(ClassMetadata $meta, DtoInterface $dto, object $entity): void
    {
        if ($entity instanceof SoftDeleteInterface) {
            $this->softDelete($meta, $entity);
        } else {
            $this->dispatcher->dispatch(new DeleteEvent($meta, $entity));
            // nothing to sync here, can be synced in listeners
            $this->dispatcher->dispatch(new SyncEvent($meta, $entity, $dto));
            $this->dispatcher->dispatch(new PostSyncEvent($meta, $entity));
            $this->em->remove($entity);
        }
    }

    public function toggle(ToggleInterface $entity): void
    {
        $this->em->beginTransaction();
        try {
            $entity->toggle();
            $this->em->persist($entity);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    public function sync(object $source, object $target): void
    {
        $this->utils->sync($source, $target);
    }

    /**
     * @return ClassMetadata<object>
     */
    public function getClassMetadata(object $entity): ClassMetadata
    {
        return $this->em->getClassMetadata(RealClass::of($entity));
    }

    protected function getSnapshot(object $entity): object
    {
        return clone $entity;
    }

    protected function newInstance(DtoInterface $dto, string $classname): object
    {
        return $this->instantiator->instantiate($classname, $dto);
    }

    /**
     * @param ClassMetadata<object> $meta
     */
    private function softDelete(ClassMetadata $meta, SoftDeleteInterface $entity): void
    {
        $entity->delete();
        if ($entity instanceof SortInterface) {
            $config = $this->getConfiguration($this->em, $entity, SortConfiguration::class);
            if ($config instanceof SortConfiguration) {
                /** @var class-string $entityName */
                $entityName = $config->getEntityName();
                $er = $this->em->getRepository($entityName);
                $qb = $er->createQueryBuilder('n');
                $field = $config->getSortField();
                $qb->select(\sprintf('MAX(n.%s) + 1', $field));
                $order = (int) $qb->getQuery()->getSingleScalarResult();
                $meta->setFieldValue($entity, $field, $order);
            }
        }

        $this->em->persist($entity);
    }

    public function copy(object $entity): void
    {
        $this->em->beginTransaction();
        try {
            $copied = $this->copyEntity($entity);
            $this->em->persist($copied);
            $this->em->flush();
            $this->em->commit();
            $this->outbox?->drainWritten();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
    }

    public function copyEntity(object $entity): object
    {
        $cloned = clone $entity;

        // Traverse the full class hierarchy to catch private properties from parents
        $refClass = new \ReflectionClass($cloned);
        $properties = [];
        $class = $refClass;
        do {
            foreach ($class->getProperties() as $property) {
                $properties[$property->getName()] ??= $property;
            }
        } while ($class = $class->getParentClass());

        foreach ($properties as $property) {
            $name = $property->getName();
            if ('id' === $name) {
                $property->setValue($cloned, null);
                continue;
            }

            if ('slug' === $name) {
                // a slug is made again for the copy; a property that cannot hold null (the slug bundle's `string $slug = ''`) starts empty, as a new entity does
                $property->setValue($cloned, $property->getType()?->allowsNull() ?? true ? null : '');
                continue;
            }

            if ('enabled' === $name) {
                $property->setValue($cloned, false);
                continue;
            }

            if ($this->hasOneToOneAttribute($property)) {
                $property->setValue($cloned, null);
                continue;
            }

            foreach ($property->getAttributes(UploadableProperty::class) as $attr) {
                /** @var UploadableProperty $uploadableAttr */
                $uploadableAttr = $attr->newInstance();
                $mappedBy = $uploadableAttr->mappedBy;
                if (!$refClass->hasProperty($mappedBy)) {
                    continue;
                }
                $mappedProp = $refClass->getProperty($mappedBy);
                /** @var File|null $oldFile */
                $oldFile = $property->isInitialized($cloned) ? $property->getValue($cloned) : null;
                if (!$oldFile) {
                    continue;
                }

                $newFile = $this->utils->copyFile($oldFile);
                $property->setValue($cloned, $newFile);
                $mappedProp->setValue($cloned, null);
            }
        }

        return $cloned;
    }

    private function hasOneToOneAttribute(\ReflectionProperty $property): bool
    {
        foreach ($property->getAttributes() as $attr) {
            if (OneToOne::class === $attr->getName()) {
                return true;
            }
        }

        return false;
    }
}
