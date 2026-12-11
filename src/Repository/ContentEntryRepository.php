<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Repository;

use ChamberOrchestra\CmsBundle\Entity\ContentEntry;
use ChamberOrchestra\CmsBundle\Util\RealClass;
use ChamberOrchestra\DoctrineExtensionsBundle\Repository\ServiceEntityRepository;
use ChamberOrchestra\PaginationBundle\PaginationAwareTrait;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

class ContentEntryRepository extends ServiceEntityRepository
{
    use PaginationAwareTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContentEntry::class);
    }

    /**
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByOwner(object $owner, array $orderBy = ['sortOrder' => 'ASC']): array
    {
        // @phpstan-ignore-next-line
        $ownerId = (string) $owner->getId();

        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->where('e.ownerClass = :ownerClass')
            ->andWhere('e.ownerId = :ownerId')
            ->setParameter('ownerClass', RealClass::of($owner))
            ->setParameter('ownerId', $ownerId)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * The entry of this owner by its id: an entry of another owner (another id or another owner class with the same id) is not found.
     */
    public function findOneOfOwner(object $owner, string $entryId): ?ContentEntry
    {
        if (!Uuid::isValid($entryId)) {
            return null;
        }

        // @phpstan-ignore-next-line
        $ownerId = (string) $owner->getId();

        $entry = $this->withContentType()
            ->where('e.id = :id')
            ->andWhere('e.ownerClass = :ownerClass')
            ->andWhere('e.ownerId = :ownerId')
            ->setParameter('id', Uuid::fromString($entryId), UuidType::NAME)
            ->setParameter('ownerClass', RealClass::of($owner))
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->getOneOrNullResult();

        return $entry instanceof ContentEntry ? $entry : null;
    }

    /**
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByTypeName(string $typeName, array $orderBy = ['sortOrder' => 'ASC']): array
    {
        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->andWhere('ct.name = :name')
            ->setParameter('name', $typeName)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByOwnerAndTypeName(object $owner, string $typeName, array $orderBy = ['sortOrder' => 'ASC']): array
    {
        // @phpstan-ignore-next-line
        $ownerId = (string) $owner->getId();

        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->where('e.ownerClass = :ownerClass')
            ->andWhere('e.ownerId = :ownerId')
            ->andWhere('ct.name = :name')
            ->setParameter('ownerClass', RealClass::of($owner))
            ->setParameter('ownerId', $ownerId)
            ->setParameter('name', $typeName)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @deprecated the owner id alone mixes the owners of different classes with the same id: use findByOwnerClassAndId()
     *
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByOwnerId(string $ownerId, array $orderBy = ['sortOrder' => 'ASC']): array
    {
        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->where('e.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByOwnerClassAndId(string $ownerClass, string $ownerId, array $orderBy = ['sortOrder' => 'ASC']): array
    {
        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->where('e.ownerClass = :ownerClass')
            ->andWhere('e.ownerId = :ownerId')
            ->setParameter('ownerClass', $ownerClass)
            ->setParameter('ownerId', $ownerId)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @param array<string, string> $orderBy
     *
     * @return list<ContentEntry>
     */
    public function findByOwnerClassAndTypeName(
        string $ownerClass,
        string $ownerId,
        string $typeName,
        array $orderBy = ['sortOrder' => 'ASC'],
    ): array {
        /** @var list<ContentEntry> $result */
        $result = $this->withContentType()
            ->where('e.ownerClass = :ownerClass')
            ->andWhere('e.ownerId = :ownerId')
            ->andWhere('ct.name = :name')
            ->setParameter('ownerClass', $ownerClass)
            ->setParameter('ownerId', $ownerId)
            ->setParameter('name', $typeName)
            ->orderBy('e.'.(\array_key_first($orderBy) ?? 'sortOrder'), \reset($orderBy) ?: 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Every use of an entry (rendering, the form) reads its content type: it is fetched with the entries, not one query for each type. The alias of the type is `ct`.
     */
    private function withContentType(): QueryBuilder
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.contentType', 'ct')
            ->addSelect('ct');
    }
}
