<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Psr\Log\AbstractLogger;

/**
 * The SQL statements the connection executed (the logging middleware of DBAL writes them as "Executing statement: ..." records).
 */
final class StatementLog extends AbstractLogger
{
    /** @var list<string> */
    public static array $statements = [];

    public static function reset(): void
    {
        self::$statements = [];
    }

    public static function count(string $pattern): int
    {
        return \count(\array_filter(self::$statements, static fn (string $sql): bool => 1 === \preg_match($pattern, $sql)));
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql']) && \is_string($context['sql'])) {
            self::$statements[] = $context['sql'];
        }
    }
}
