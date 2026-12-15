<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;

/** A guard on personal evidence reads whose size is independent of the live catalog. */
final class OfferCohortHistory
{
    public const MAX_ROWS = 12000;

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
        return $sql . ' LIMIT ' . (self::MAX_ROWS + 1);
    }

    /** @param list<array<string, mixed>> $rows */
    public function check(array $rows): void
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new LtvInputException(
                'after',
                "Offer pool comparison could not evaluate customer {$this->customerId}.",
                'One history read exceeds ' . number_format(self::MAX_ROWS)
                    . " evidence rows. Use a smaller page to retrieve earlier customers, then set after={$this->customerId} "
                    . 'if you want to continue without evaluating this customer.'
            );
        }
    }
}
