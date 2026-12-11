<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\CmsBundle\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

/**
 * Writes one line of the journal (plain SQL, so it never takes part in the unit of work it describes), with its seal when `integrity` is on.
 */
final readonly class AuditWriter
{
    public function __construct(private Connection $connection, private AuditSigner $signer)
    {
    }

    /** The rows of one statement: 10 parameters a row, far below the 65535 parameters of PostgreSQL. */
    private const int BATCH = 200;

    /**
     * @param array<string, array{0: mixed, 1: mixed}>|null $changes
     */
    public function write(string $actor, string $action, string $entityClass, string $entityId, string $entityLabel, ?array $changes, ?string $ip = null): void
    {
        $this->writeMany([['actor' => $actor, 'action' => $action, 'entityClass' => $entityClass, 'entityId' => $entityId, 'label' => $entityLabel, 'changes' => $changes, 'ip' => $ip]]);
    }

    /**
     * The lines of one flush with one INSERT for every {@see self::BATCH} of them (a flush of a hundred rows is one statement, not a hundred).
     *
     * @param list<array{actor: string, action: string, entityClass: string, entityId: string, label: string, changes: array<string, array{0: mixed, 1: mixed}>|null, ip: ?string}> $lines
     */
    public function writeMany(array $lines): void
    {
        $at = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        foreach (\array_chunk($lines, self::BATCH) as $chunk) {
            $rows = [];
            $params = [];
            foreach ($chunk as $line) {
                $id = Uuid::v7()->toRfc4122();
                $label = \mb_substr($line['label'], 0, 255);
                $changes = $line['changes'];
                \array_push(
                    $params,
                    $id,
                    $at,
                    $line['actor'],
                    $line['action'],
                    $line['entityClass'],
                    $line['entityId'],
                    $label,
                    null === $changes ? null : \json_encode($changes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE),
                    $line['ip'],
                    $this->signer->sign($id, $at, $line['actor'], $line['action'], $line['entityClass'], $line['entityId'], $label, $changes, $line['ip']),
                );
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)';
            }

            $this->connection->executeStatement(
                'INSERT INTO audit_log (id, occurred_at, actor, action, entity_class, entity_id, entity_label, changes, ip, signature) VALUES '.\implode(', ', $rows),
                $params,
                \array_fill(0, \count($params), ParameterType::STRING),
            );
        }
    }
}
