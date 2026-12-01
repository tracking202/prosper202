<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\MysqlCustomerRepository;

/**
 * The reconcile's order count is a literal (so the structural scans read
 * the statements embedding it); the write path counts ORDER_EVENT_TYPES.
 * The two lists are one.
 */
final class OrderCountSqlTest extends TestCase
{
    public function testTheCountedTypesAreTheOrderEventTypes(): void
    {
        self::assertSame(1, preg_match('/^SUM\(CASE WHEN event_type IN \(([^)]*)\) THEN 1\s/', MysqlCustomerRepository::ORDER_COUNT_SQL, $m));
        self::assertSame(
            array_map(static fn (string $type): string => "'" . $type . "'", MysqlCustomerRepository::ORDER_EVENT_TYPES),
            explode(',', $m[1])
        );
        self::assertSame(1, substr_count(MysqlCustomerRepository::ORDER_COUNT_SQL, 'event_type IN ('));
    }
}
