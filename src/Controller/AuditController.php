<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Controller;

use ChamberOrchestra\CmsBundle\Audit\AuditSigner;
use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\SoftDeleteInterface;
use ChamberOrchestra\DoctrineExtensionsBundle\Filter\SoftDeleteFilter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Filter\SQLFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The page of the journal (`audit_log`, written by `Audit\AuditSubscriber`; on when `chamber_orchestra_cms.audit.enabled`, 404 otherwise): who changed or deleted what and when, newest first, with a filter, and a way back:
 * a row that was deleted (soft delete) can be restored from here.
 */
final class AuditController extends AbstractController
{
    private const int ID_BATCH = 500; // ids in one `IN (...)` when the status of the deleted rows is read
    private const int PER_PAGE = 32; // the sizes of a page as in every list: 32, 64, 128 (`limit`)

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        #[Autowire('%chamber_orchestra_cms.audit.enabled%')]
        private readonly bool $enabled = false,
        private readonly ?AuditSigner $signer = null,
    ) {
    }

    #[Route('/audit', name: 'audit_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->assertEnabled();
        $where = ['true'];
        $params = [];
        $actor = \trim($request->query->getString('actor'));
        if ('' !== $actor) {
            $where[] = 'a.actor = ?';
            $params[] = $actor;
        }
        $action = $request->query->getString('action');
        if (\in_array($action, ['create', 'update', 'delete', 'restore'], true)) {
            $where[] = 'a.action = ?';
            $params[] = $action;
        }
        $class = $request->query->getString('class');
        if ('' !== $class) {
            $where[] = 'a.entity_class = ?';
            $params[] = $class;
        }
        $text = \trim($request->query->getString('q'));
        if ('' !== $text) {
            $where[] = 'a.entity_label ILIKE ?';
            $params[] = '%'.\addcslashes($text, '%_\\').'%';
        }
        $condition = \implode(' AND ', $where);

        $limit = \in_array($request->query->getInt('limit'), [32, 64, 128], true) ? $request->query->getInt('limit') : self::PER_PAGE;
        $total = (int) (\is_numeric($count = $this->connection->fetchOne('SELECT count(*) FROM audit_log a WHERE '.$condition, $params)) ? $count : 0);
        $pages = \max(1, (int) \ceil($total / $limit));
        $page = \min(\max(1, $request->query->getInt('page', 1)), $pages);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.id::text AS id, a.occurred_at, to_char(a.occurred_at, \'YYYY-MM-DD HH24:MI:SS\') AS occurred_text, a.actor, a.action, a.entity_class, a.entity_id, a.entity_label, a.changes, a.ip, a.signature FROM audit_log a WHERE '.$condition.' ORDER BY a.occurred_at DESC, a.id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit),
            $params,
        );
        $stillDeleted = $this->stillDeleted($rows);
        foreach ($rows as &$row) {
            $changes = \is_string($row['changes']) ? \json_decode($row['changes'], true) : null;
            $row['changes'] = \is_array($changes) ? $changes : [];
            $row['kind'] = $this->kind(self::text($row['entity_class']));
            $row['deleted'] = 'delete' === $row['action'] && isset($stillDeleted[self::text($row['entity_class'])][self::text($row['entity_id'])]);
            // the seal: true (fits), false (does not: the line was changed or made by hand), null (no seal: written before they were on, or they are off)
            $row['sealed'] = null === $this->signer || !$this->signer->enabled() || !\is_string($row['signature']) ? null : $this->signer->verify(
                $row['signature'],
                self::text($row['id']),
                self::text($row['occurred_text']),
                self::text($row['actor']),
                self::text($row['action']),
                self::text($row['entity_class']),
                self::text($row['entity_id']),
                self::text($row['entity_label']),
                \is_array($changes) ? $changes : null,
                \is_string($row['ip']) ? $row['ip'] : null,
            );
        }
        unset($row);

        return $this->render('@ChamberOrchestraCms/audit/index.html.twig', [
            'rows' => $rows,
            'integrity' => null !== $this->signer && $this->signer->enabled(),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'pager' => ['total' => $total, 'page' => $page, 'pages' => $pages, 'limit' => $limit],
            'filter' => ['actor' => $actor, 'action' => $action, 'class' => $class, 'q' => $text],
            'actors' => $this->connection->fetchFirstColumn('SELECT DISTINCT actor FROM audit_log ORDER BY actor'),
            'classes' => \array_map(fn (mixed $class): array => ['class' => self::text($class), 'label' => $this->kind(self::text($class))], $this->connection->fetchFirstColumn('SELECT DISTINCT entity_class FROM audit_log ORDER BY entity_class')),
        ]);
    }

    #[Route('/audit/{id}/restore', name: 'audit_restore', methods: ['POST'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function restore(string $id, Request $request): RedirectResponse
    {
        $this->assertEnabled();
        if (!$this->isCsrfTokenValid('audit_restore', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $line = $this->connection->fetchAssociative('SELECT entity_class, entity_id FROM audit_log WHERE id = ? AND action = ?', [$id, 'delete']);
        if (!\is_array($line)) {
            throw $this->createNotFoundException();
        }
        $entity = $this->find(self::text($line['entity_class']), self::text($line['entity_id']));
        if (!\interface_exists(SoftDeleteInterface::class) || !$entity instanceof SoftDeleteInterface || !$entity->isDeleted()) {
            $this->addFlash('danger', 'audit.flash.not_restorable');

            return $this->redirectToRoute('audit_index');
        }
        $entity->restore();
        try {
            $this->em->persist($entity);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('danger', 'audit.flash.taken'); // a new row took its address meanwhile

            return $this->redirectToRoute('audit_index');
        }
        $this->addFlash('success', 'audit.flash.restored');

        return $this->redirectToRoute('audit_index');
    }

    private function assertEnabled(): void
    {
        if (!$this->enabled) {
            throw $this->createNotFoundException(); // the journal is off: chamber_orchestra_cms.audit.enabled
        }
    }

    /**
     * How a kind of row is called: the application names its classes (`audit.kind.<ShortName>` in its `cms` translations), what it did not name is called by its class.
     */
    private function kind(string $class): string
    {
        $short = \substr((string) \strrchr('\\'.$class, '\\'), 1);
        $label = $this->translator->trans('audit.kind.'.$short, [], 'cms');

        return 'audit.kind.'.$short === $label ? $short : $label;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * Which ids of the rows of the page are still deleted, by class (`[class => [id => true]]`): one query per class and batch of ids, however many rows repeat them.
     * A class that is gone, is not mapped or has no soft delete has no ids in it, as the one that is not found.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, true>>
     */
    private function stillDeleted(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            if ('delete' === $row['action']) {
                $wanted[self::text($row['entity_class'])][self::text($row['entity_id'])] = true;
            }
        }
        $deleted = [];
        foreach ($wanted as $class => $ids) {
            $deleted[$class] = $this->deletedIds((string) $class, \array_map('strval', \array_keys($ids)));
        }

        return $deleted;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, true>
     */
    private function deletedIds(string $class, array $ids): array
    {
        if (!\interface_exists(SoftDeleteInterface::class) || !\class_exists($class) || !\is_a($class, SoftDeleteInterface::class, true) || $this->em->getMetadataFactory()->isTransient($class)) {
            return [];
        }
        $meta = $this->em->getClassMetadata($class);
        $deleted = [];
        if ($meta->isIdentifierComposite || $meta->containsForeignIdentifier) { // not one plain id to put into `IN`: one by one, as the restore does
            foreach ($ids as $id) {
                $entity = $this->find($class, $id);
                if ($entity instanceof SoftDeleteInterface && $entity->isDeleted()) {
                    $deleted[$id] = true;
                }
            }

            return $deleted;
        }
        $field = $meta->getSingleIdentifierFieldName();
        $type = (string) $meta->getTypeOfField($field);
        $whole = \in_array($type, ['integer', 'smallint', 'bigint'], true);
        $fold = \str_contains($type, 'uuid') || \str_contains($type, 'ulid'); // the same id in any case
        $key = static fn (string $id): string => $fold ? \strtolower($id) : $id;
        $byKey = [];
        foreach ($ids as $id) {
            if (!$whole || 1 === \preg_match('/^-?\d+$/D', $id)) { // a text in the place of a number is not any row
                $byKey[$key($id)][] = $id;
            }
        }
        $repository = $this->em->getRepository($class);
        $this->readingDeleted($class, static function () use ($repository, $meta, $field, $byKey, $key, &$deleted): void {
            $keep = static function (object $entity) use ($meta, $field, $byKey, $key, &$deleted): void {
                $id = $meta->getIdentifierValues($entity)[$field] ?? null;
                if ($entity instanceof SoftDeleteInterface && $entity->isDeleted() && (\is_scalar($id) || $id instanceof \Stringable)) {
                    foreach ($byKey[$key((string) $id)] ?? [] as $original) {
                        $deleted[$original] = true;
                    }
                }
            };
            foreach (\array_chunk(\array_keys($byKey), self::ID_BATCH) as $batch) {
                $batch = \array_map('strval', $batch);
                try {
                    foreach ($repository->findBy([$field => $batch]) as $entity) {
                        $keep($entity);
                    }
                } catch (ConversionException) { // one id that is not of the type of the column: the others still count
                    foreach ($batch as $id) {
                        try {
                            if (null !== $one = $repository->find($id)) {
                                $keep($one);
                            }
                        } catch (ConversionException) {
                        }
                    }
                }
            }
        });

        return $deleted;
    }

    /**
     * Reads with the soft delete filter off for the class and puts the filter back as it was (the classes it was off for, the parameters), whatever the reading does.
     *
     * @param callable(): void $read
     */
    private function readingDeleted(string $class, callable $read): void
    {
        $filters = $this->em->getFilters();
        $filter = $filters->isEnabled(SoftDeleteFilter::class) ? $filters->getFilter(SoftDeleteFilter::class) : null;
        if (!$filter instanceof SoftDeleteFilter) {
            $read();

            return;
        }
        /** @var array<string, \Doctrine\ORM\Query\Filter\Parameter> $before */
        $before = \Closure::bind(fn (): array => $this->parameters, $filter, SQLFilter::class)();
        $disabled = isset($before['disabled']) ? $before['disabled']->value : [];
        $off = \is_array($disabled) && \in_array($class, $disabled, true);
        /* @var class-string $class */
        $filter->disableForEntity($class);
        try {
            $read();
        } finally {
            if (!$off) {
                $filter->enableForEntity($class);
            }
            \Closure::bind(function () use ($before): void {
                $this->parameters = $before;
            }, $filter, SQLFilter::class)();
        }
    }

    /**
     * The row, deleted or not.
     */
    private function find(string $class, string $id): ?object
    {
        if (!\interface_exists(SoftDeleteInterface::class) || !\class_exists($class) || !\is_a($class, SoftDeleteInterface::class, true)) {
            return null;
        }
        $filters = $this->em->getFilters();
        $was = $filters->isEnabled(SoftDeleteFilter::class);
        if ($was) {
            $filters->disable(SoftDeleteFilter::class);
        }
        try {
            return $this->em->find($class, $id);
        } finally {
            if ($was) {
                $filters->enable(SoftDeleteFilter::class);
            }
        }
    }
}
