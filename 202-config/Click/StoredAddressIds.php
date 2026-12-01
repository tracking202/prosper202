<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Http\IpAddressText;
use Prosper202\Repository\PositiveId;

/**
 * Every 202_ips row stored for one address, found without writing one: an
 * IPv4 address by its text, an IPv6 one through 202_ips_v6 (its packed
 * bytes), as MysqlLocationRepository::findOrCreateIp() writes them. More
 * than one row can exist for one address (the writers did not always find
 * each other's rows), so a lookup takes all of them.
 *
 * A read, never a write: a lookup by an address the click path must not
 * store — the unmasked one, under privacy (FILTER::checkUserIP) — finds the
 * rows that are already there and creates none.
 */
final class StoredAddressIds
{
    private function __construct()
    {
    }

    /**
     * The rows of every form a row can hold the address in
     * (IpAddressText::forms()): an IPv4 address is also looked up in its
     * mapped form, which rows written before 1.9.81 hold for an IPv4
     * visitor of a dual-stack listener, and a mapped address as its IPv4.
     *
     * @return list<int>
     */
    public static function of(Connection $conn, string $address): array
    {
        $selects = [];
        $types = '';
        $values = [];
        foreach (IpAddressText::forms($address) as $form) {
            if (filter_var($form, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                // Joined as text: compared as numbers, the IPv4 row '1.0.0.5'
                // is 1 and was found for the IPv6 address whose v6 row is 1.
                $selects[] = 'SELECT 202_ips.ip_id FROM 202_ips_v6'
                    . ' INNER JOIN 202_ips ON (202_ips.ip_address'
                    . ' = CAST(202_ips_v6.ip_id AS CHAR CHARACTER SET utf8mb4)'
                    . ' COLLATE utf8mb4_general_ci)'
                    . ' WHERE 202_ips_v6.ip_address = ?';
                $values[] = (string) inet_pton($form);
            } else {
                $selects[] = 'SELECT ip_id FROM 202_ips WHERE ip_address = ?';
                $values[] = $form;
            }
            $types .= 's';
        }
        if ($selects === []) {
            return [];
        }
        // One statement: the click path asks it on every click.
        $stmt = $conn->prepareRead(implode(' UNION ', $selects));
        $conn->bind($stmt, $types, $values);

        return array_map(
            static fn (array $row): int => PositiveId::of($row['ip_id'] ?? null)
                ?? throw new QueryException('A 202_ips row without a row id'),
            $conn->fetchAll($stmt)
        );
    }
}
