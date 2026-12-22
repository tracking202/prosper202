<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;

/** A guard on personal evidence reads whose size is independent of the live catalog. */
final class OfferCohortHistory
{
    /** Every evidence read of one customer shares these totals, so the sum stays bounded. */
    public const MAX_ROWS = 12000;
    public const MAX_BYTES = 2 * 1024 * 1024;

    private int $rows = 0;
    private int $bytes = 0;

    public function __construct(private readonly int $customerId)
    {
    }

    /** @return list<array<string, mixed>> */
    public function rows(Connection $conn, string $sql, string $types, array $params): array
    {
        $stmt = $conn->prepareWrite($this->limit($sql));
        $conn->bind($stmt, $types, $params);
        $rows = $conn->fetchAll($stmt);
        $this->check($rows);

        return $rows;
    }

    public function limit(string $sql): string
    {
        return $sql . ' LIMIT ' . (self::MAX_ROWS - $this->rows + 1);
    }

    /** @param list<array<string, mixed>> $rows */
    public function check(array $rows): void
    {
        $this->rows += count($rows);
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $this->bytes += is_string($value) ? strlen($value) : 0;
            }
        }
        if ($this->rows <= self::MAX_ROWS && $this->bytes <= self::MAX_BYTES) {
            return;
        }
        throw new LtvInputException(
            'after',
            "Offer pool comparison could not evaluate customer {$this->customerId}.",
            'This customer\'s history exceeds ' . number_format(self::MAX_ROWS) . ' evidence rows or '
                . intdiv(self::MAX_BYTES, 1024 * 1024) . ' MiB of evidence text.'
                . " Use a smaller page to retrieve earlier customers, then set after={$this->customerId} "
                . 'if you want to continue without evaluating this customer.'
        );
    }
}
