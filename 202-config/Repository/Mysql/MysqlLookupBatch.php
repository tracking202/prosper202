<?php

declare(strict_types=1);

namespace Prosper202\Repository\Mysql;

use Prosper202\Database\Connection;
use Prosper202\Repository\DeviceType;

/**
 * The dictionary ids of a chunk of clicks (keywords, c1-c4, addresses, URLs,
 * places, devices): the ids the lookup repositories would answer one value at
 * a time, for one read and one insert a table.
 *
 * Each value is found by the repository's own predicate, one arm of a UNION
 * ALL a value or many in one list (findPlain()), so what a column's collation
 * calls equal is decided by the server here as there. The values no row has
 * are inserted in one statement, sorted. A value the server could fold into another in ways
 * PHP cannot tell (anything but printable ASCII) goes through the repository
 * alone, as does any value a batch could not be read or written for: the
 * error is then that click's own.
 */
final class MysqlLookupBatch
{
    /** Values in one statement, and the bytes of them. */
    private const VALUES = 200;
    private const BYTES = 1_000_000;

    /** Values alike in their other columns before one list is cheaper than an arm each. */
    private const LEAST_LISTED = 5;

    /** The insert of each table, whole, so a scan for what writes a table finds it. */
    private const INSERTS = [
        '202_keywords' => 'INSERT INTO 202_keywords (keyword) VALUES ',
        '202_tracking_c1' => 'INSERT INTO 202_tracking_c1 (c1) VALUES ',
        '202_tracking_c2' => 'INSERT INTO 202_tracking_c2 (c2) VALUES ',
        '202_tracking_c3' => 'INSERT INTO 202_tracking_c3 (c3) VALUES ',
        '202_tracking_c4' => 'INSERT INTO 202_tracking_c4 (c4) VALUES ',
        '202_utm_source' => 'INSERT INTO 202_utm_source (utm_source) VALUES ',
        '202_utm_medium' => 'INSERT INTO 202_utm_medium (utm_medium) VALUES ',
        '202_utm_campaign' => 'INSERT INTO 202_utm_campaign (utm_campaign) VALUES ',
        '202_utm_term' => 'INSERT INTO 202_utm_term (utm_term) VALUES ',
        '202_utm_content' => 'INSERT INTO 202_utm_content (utm_content) VALUES ',
        '202_custom_variables' => 'INSERT INTO 202_custom_variables (ppc_variable_id, variable) VALUES ',
        '202_variable_sets' => 'INSERT INTO 202_variable_sets (variables) VALUES ',
        '202_variable_sets2' => 'INSERT INTO 202_variable_sets2 (variable_set_id, variables) VALUES ',
        '202_ips' => 'INSERT INTO 202_ips (ip_address, location_id) VALUES ',
        '202_ips_v6' => 'INSERT INTO 202_ips_v6 (ip_address, location_id) VALUES ',
        '202_locations_country' => 'INSERT INTO 202_locations_country (country_code, country_name) VALUES ',
        '202_locations_region' => 'INSERT INTO 202_locations_region (region_name, main_country_id) VALUES ',
        '202_locations_city' => 'INSERT INTO 202_locations_city (city_name, main_country_id) VALUES ',
        '202_locations_isp' => 'INSERT INTO 202_locations_isp (isp_name) VALUES ',
        '202_site_domains' => 'INSERT INTO 202_site_domains (site_domain_host) VALUES ',
        '202_site_urls' => 'INSERT INTO 202_site_urls (site_domain_id, site_url_address) VALUES ',
    ];

    private int $idStep = 0;

    /** @var array<string, int> */
    private array $ids = [];

    private MysqlTrackingRepository $tracking;
    private MysqlLocationRepository $location;
    private MysqlDeviceRepository $device;

    public function __construct(private readonly Connection $conn)
    {
        $this->tracking = new MysqlTrackingRepository($conn);
        $this->location = new MysqlLocationRepository($conn);
        $this->device = new MysqlDeviceRepository($conn);
    }

    /** @param list<string> $values */
    public function keywords(array $values): void
    {
        $rows = [];
        foreach ($values as $value) {
            $rows[] = $value === '' ? null : [MysqlTrackingRepository::storedKeyword($value)];
        }
        $this->fill('keyword', '202_keywords', 'keyword_id', ['keyword' => 's'], $rows);
    }

    public function keyword(string $value): int
    {
        return $value === '' ? 0 : $this->id(
            'keyword',
            [MysqlTrackingRepository::storedKeyword($value)],
            fn (): int => $this->tracking->findOrCreateKeyword($value)
        );
    }

    /** @param list<string> $values */
    public function customs(string $name, array $values): void
    {
        $name = MysqlTrackingRepository::customVarName($name);
        $rows = array_map(static fn (string $v): array => [MysqlTrackingRepository::storedValue($v)], $values);
        $this->fill($name, '202_tracking_' . $name, $name . '_id', [$name => 's'], $rows);
    }

    public function custom(string $name, string $value): int
    {
        return $this->id(
            $name,
            [MysqlTrackingRepository::storedValue($value)],
            fn (): int => $this->tracking->findOrCreateCustomVar($name, $value)
        );
    }

    /** @param list<string> $values */
    public function utms(string $type, array $values): void
    {
        $type = MysqlTrackingRepository::utmType($type);
        $rows = array_map(static fn (string $v): array => [MysqlTrackingRepository::storedValue($v)], $values);
        $this->fill($type, '202_' . $type, $type . '_id', [$type => 's'], $rows);
    }

    public function utm(string $type, string $value): int
    {
        return $this->id(
            $type,
            [MysqlTrackingRepository::storedValue($value)],
            fn (): int => $this->tracking->findOrCreateUtm($value, $type)
        );
    }

    /** @param list<array{string, int}> $pairs a value and its ppc_variable_id */
    public function variables(array $pairs): void
    {
        $rows = array_map(
            static fn (array $pair): array => [$pair[1], MysqlTrackingRepository::storedValue($pair[0])],
            $pairs
        );
        $this->fill('variable', '202_custom_variables', 'custom_variable_id', [
            'ppc_variable_id' => 'i', 'variable' => 's',
        ], $rows);
    }

    public function variable(string $value, int $ppcVariableId): int
    {
        return $this->id(
            'variable',
            [$ppcVariableId, MysqlTrackingRepository::storedValue($value)],
            fn (): int => $this->tracking->findOrCreateVariable($value, $ppcVariableId)
        );
    }

    /** @param list<string> $sets comma-joined custom variable ids */
    public function variableSets(array $sets): void
    {
        $this->fill('set', '202_variable_sets', 'variable_set_id', ['variables' => 's'], array_map(
            static fn (string $set): array => [$set],
            $sets
        ), function (array $missing): void {
            // A set and its members are one write, as findOrCreateVariableSet() makes them.
            $this->conn->transaction(function () use ($missing): void {
                $this->insert('202_variable_sets', 's', $missing);
                $members = [];
                foreach ($this->find('202_variable_sets', 'variable_set_id', ['variables' => 's'], $missing) as $n => $id) {
                    foreach (MysqlTrackingRepository::variableIds((string) $missing[$n][0]) as $variableId) {
                        $members[] = [$id, (string) $variableId];
                    }
                }
                foreach (array_chunk($members, 1000) as $rows) {
                    $this->insert('202_variable_sets2', 'is', $rows);
                }
            });
        });
    }

    public function variableSet(string $set): int
    {
        return $this->id('set', [$set], fn (): int => $this->tracking->findOrCreateVariableSet($set));
    }

    /** @param list<string> $addresses as they are stored: masked, or '' */
    public function addresses(array $addresses): void
    {
        $v4 = [];
        $v6 = [];
        foreach ($addresses as $address) {
            if ($address !== '' && MysqlLocationRepository::isIpv6($address)) {
                $v6[$address] = $address;
            } elseif ($address !== '') {
                $v4[] = [$address];
            }
        }
        $this->fill('ip', '202_ips', 'ip_id', ['ip_address' => 's'], $v4, function (array $missing): void {
            $this->insert('202_ips', 'si', array_map(static fn (array $row): array => [$row[0], 0], $missing));
        });
        $this->ipv6(array_values($v6));
    }

    public function address(string $address): int
    {
        return $address === '' ? 0 : $this->id(
            'ip',
            [$address],
            fn (): int => $this->location->findOrCreateIp($address)
        );
    }

    /** @param list<array{string, string}> $countries name and code */
    public function countries(array $countries): void
    {
        $names = [];
        $rows = [];
        foreach ($countries as [$name, $code]) {
            $code = MysqlLocationRepository::storedCountryCode($code);
            $names[$code] ??= MysqlLocationRepository::storedName($name);
            $rows[] = [$code];
        }
        $this->fill('country', '202_locations_country', 'country_id', ['country_code' => 's'], $rows, function (array $missing) use ($names): void {
            $this->insert('202_locations_country', 'ss', array_map(
                static fn (array $row): array => [$row[0], $names[(string) $row[0]]],
                $missing
            ));
        });
    }

    public function country(string $name, string $code): int
    {
        return $this->id(
            'country',
            [MysqlLocationRepository::storedCountryCode($code)],
            fn (): int => $this->location->findOrCreateCountry($name, $code)
        );
    }

    /** @param list<array{string, int}> $regions name and country id */
    public function regions(array $regions): void
    {
        $this->fill('region', '202_locations_region', 'region_id', ['region_name' => 's', 'main_country_id' => 'i'], array_map(
            static fn (array $r): array => [MysqlLocationRepository::storedName($r[0]), $r[1]],
            $regions
        ));
    }

    public function region(string $name, int $countryId): int
    {
        return $this->id(
            'region',
            [MysqlLocationRepository::storedName($name), $countryId],
            fn (): int => $this->location->findOrCreateRegion($name, $countryId)
        );
    }

    /** @param list<array{string, int}> $cities name and country id */
    public function cities(array $cities): void
    {
        $this->fill('city', '202_locations_city', 'city_id', ['city_name' => 's', 'main_country_id' => 'i'], array_map(
            static fn (array $c): array => [MysqlLocationRepository::storedName($c[0]), $c[1]],
            $cities
        ));
    }

    public function city(string $name, int $countryId): int
    {
        return $this->id(
            'city',
            [MysqlLocationRepository::storedName($name), $countryId],
            fn (): int => $this->location->findOrCreateCity($name, $countryId)
        );
    }

    /** @param list<string> $names */
    public function isps(array $names): void
    {
        $this->fill('isp', '202_locations_isp', 'isp_id', ['isp_name' => 's'], array_map(
            static fn (string $name): array => [MysqlLocationRepository::storedName($name)],
            $names
        ));
    }

    public function isp(string $name): int
    {
        return $this->id(
            'isp',
            [MysqlLocationRepository::storedName($name)],
            fn (): int => $this->location->findOrCreateIsp($name)
        );
    }

    /** @param list<string> $urls */
    public function siteUrls(array $urls): void
    {
        $stored = [];
        foreach ($urls as $url) {
            if ($url !== '') {
                $stored[] = MysqlLocationRepository::storedSiteUrl($url);
            }
        }
        $hosts = [];
        foreach ($stored as $url) {
            $host = MysqlLocationRepository::storedDomainHost($url);
            $hosts[] = $host === '' ? null : [$host];
        }
        $this->fill('domain', '202_site_domains', 'site_domain_id', ['site_domain_host' => 's'], $hosts);
        $rows = [];
        foreach ($stored as $url) {
            try {
                $rows[] = [$this->domain($url), $url];
            } catch (\RuntimeException) {
                // The click that carries this URL meets the same error, alone.
                continue;
            }
        }
        $this->fill('url', '202_site_urls', 'site_url_id', ['site_domain_id' => 'i', 'site_url_address' => 's'], $rows);
    }

    public function siteUrl(string $url): int
    {
        if ($url === '') {
            return 0;
        }
        $url = MysqlLocationRepository::storedSiteUrl($url);
        $domainId = $this->domain($url);

        return $this->id(
            'url',
            [$domainId, $url],
            fn (): int => $this->location->findOrCreateSiteUrlInDomain($domainId, $url)
        );
    }

    public function browser(string $name): int
    {
        return $this->id('browser', [$name], fn (): int => $this->device->findOrCreateBrowser($name));
    }

    public function platform(string $name): int
    {
        return $this->id('platform', [$name], fn (): int => $this->device->findOrCreatePlatform($name));
    }

    public function device(string $name, DeviceType $type): int
    {
        return $this->id('device', [$name, $type->value], fn (): int => $this->device->findOrCreateDevice($name, $type));
    }

    private function domain(string $url): int
    {
        $host = MysqlLocationRepository::storedDomainHost($url);

        return $host === '' ? 0 : $this->id(
            'domain',
            [$host],
            fn (): int => $this->location->findOrCreateSiteDomain($url)
        );
    }

    /**
     * @param list<int|string> $values
     * @param \Closure(): int $alone the repository's own answer for one value
     */
    private function id(string $kind, array $values, \Closure $alone): int
    {
        return $this->ids[self::key($kind, $values)] ??= $alone();
    }

    /** @param list<int|string> $values */
    private static function key(string $kind, array $values): string
    {
        $key = $kind;
        foreach ($values as $value) {
            $key .= '|' . strlen((string) $value) . ':' . $value;
        }

        return $key;
    }

    /**
     * @param array<string, string> $columns column => bind type, in the order of a row's values
     * @param list<list<int|string>|null> $rows null for a value that has no row
     * @param (\Closure(list<list<int|string>>): void)|null $insert how missing rows are made, when not one a value
     */
    private function fill(string $kind, string $table, string $id, array $columns, array $rows, ?\Closure $insert = null): void
    {
        $wanted = [];
        foreach ($rows as $row) {
            if ($row !== null && !isset($this->ids[$key = self::key($kind, $row)])) {
                $wanted[$key] = $row;
            }
        }
        uasort($wanted, self::byValue(...));
        foreach (self::batches($wanted) as $batch) {
            try {
                $missing = $this->take($kind, $table, $id, $columns, array_values($batch));
                $new = self::oneOfEach($missing);
                if ($new === []) {
                    continue;
                }
                if ($insert !== null) {
                    $insert($new);
                    $this->take($kind, $table, $id, $columns, $missing);
                    continue;
                }
                // One INSERT of listed rows takes consecutive ids, whatever innodb_autoinc_lock_mode says.
                $first = $this->insert($table, implode('', $columns), $new);
                foreach ($new as $n => $row) {
                    $this->ids[self::key($kind, $row)] = $first + $n * $this->idStep();
                }
                if (count($new) < count($missing)) {
                    $this->take($kind, $table, $id, $columns, $missing);
                }
            } catch (\RuntimeException $e) {
                error_log("Prosper202 edge clicks: $table could not be read or written for " . count($batch)
                    . ' values together, so each is looked up alone: ' . $e->getMessage());
            }
        }
    }

    /**
     * Keeps the ids of the rows found, and answers the others.
     *
     * @param array<string, string> $columns
     * @param list<list<int|string>> $rows
     * @return list<list<int|string>>
     */
    private function take(string $kind, string $table, string $id, array $columns, array $rows): array
    {
        $found = $this->find($table, $id, $columns, $rows);
        foreach ($found as $n => $rowId) {
            $this->ids[self::key($kind, $rows[$n])] = $rowId;
        }

        return array_values(array_diff_key($rows, $found));
    }

    /**
     * @param array<string, string> $columns
     * @param list<list<int|string>> $rows
     * @return array<int, int> the position of a row => its id, for those the table has
     */
    private function find(string $table, string $id, array $columns, array $rows): array
    {
        $found = [];
        foreach ($this->findPlain($table, $id, $columns, $rows) as $n => $rowId) {
            if ($rowId !== null) {
                $found[$n] = $rowId;
            }
            unset($rows[$n]);
        }
        if ($rows === []) {
            return $found;
        }
        $where = implode(' AND ', array_map(static fn (string $c): string => "$c = ?", array_keys($columns)));
        $arms = [];
        foreach (array_keys($rows) as $n) {
            $arms[] = "(SELECT $n AS n, $id AS id FROM $table WHERE $where LIMIT 1)";
        }

        return $found + $this->answers(implode(' UNION ALL ', $arms), implode('', $columns), $rows);
    }

    /**
     * find() for the rows a list answers for certain, in one range read
     * where an arm a value costs four times as much on partitioned tables:
     * rows alike in every column but one of plain text (self::plain()), one
     * for each fold of it. The lowest id of a value stored twice is taken, as
     * LIMIT 1 takes it off the index. A list that meets a stored value PHP
     * cannot fold is left to the arms.
     *
     * @param array<string, string> $columns
     * @param array<int, list<int|string>> $rows
     * @return array<int, ?int> position => id, or null for one the table does not have
     */
    private function findPlain(string $table, string $id, array $columns, array $rows): array
    {
        $names = array_keys($columns);
        $text = array_keys($columns, 's', true);
        if (count($text) !== 1) {
            return [];
        }
        $at = (int) array_search($text[0], $names, true);
        $lists = [];
        foreach ($rows as $n => $row) {
            $value = (string) $row[$at];
            if (!self::plain($value)) {
                continue;
            }
            $others = $row;
            unset($others[$at]);
            $lists[implode(',', $others)][strtolower($value)] ??= $n;
        }
        $answers = [];
        foreach ($lists as $wanted) {
            if (count($wanted) < self::LEAST_LISTED) {
                continue;
            }
            $others = $rows[reset($wanted)];
            unset($others[$at]);
            $where = array_map(static fn (int $c): string => $names[$c] . ' = ?', array_keys($others));
            $where[] = $text[0] . ' IN (' . implode(', ', array_fill(0, count($wanted), '?')) . ')';
            $stmt = $this->conn->prepareWrite("SELECT $id AS id, {$text[0]} AS value FROM $table WHERE " . implode(' AND ', $where));
            $this->conn->bind($stmt, str_repeat('i', count($others)) . str_repeat('s', count($wanted)), [
                ...array_values($others),
                ...array_map(static fn (int $n): string => (string) $rows[$n][$at], array_values($wanted)),
            ]);
            $ids = [];
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $value = $row['value'];
                if (!is_string($value)) {
                    throw new \RuntimeException("$table answered a value that is no text");
                }
                $fold = strtolower(rtrim($value, ' '));
                if (!isset($wanted[$fold])) {
                    continue 2;
                }
                $ids[$wanted[$fold]] = min($ids[$wanted[$fold]] ?? PHP_INT_MAX, self::number($row['id']));
            }
            foreach ($wanted as $n) {
                $answers[$n] = $ids[$n] ?? null;
            }
        }

        return $answers;
    }

    /** Text two of which a collation calls equal only when they differ in case: printable ASCII with no space at its end. */
    private static function plain(string $value): bool
    {
        return preg_match('/\A[\x20-\x7e]*[\x21-\x7e]\z/', $value) === 1;
    }

    /** What an AUTO_INCREMENT id goes up by: 1, or more on a server that writes beside others. */
    private function idStep(): int
    {
        if ($this->idStep === 0) {
            $row = $this->conn->fetchOne($this->conn->prepareWrite('SELECT @@SESSION.auto_increment_increment AS step'));
            $this->idStep = self::number($row['step'] ?? null);
            if ($this->idStep < 1) {
                throw new \RuntimeException('The server does not say what its AUTO_INCREMENT ids go up by');
            }
        }

        return $this->idStep;
    }

    /**
     * @param array<int, list<int|string>> $rows
     * @return array<int, int>
     */
    private function answers(string $sql, string $types, array $rows): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, str_repeat($types, count($rows)), array_merge(...$rows));
        $found = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $found[self::number($row['n'])] = self::number($row['id']);
        }

        return $found;
    }

    /** A number the server answered, which mysqli hands over as an int or as its digits. */
    private static function number(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/\A-?[0-9]{1,18}\z/', $value) === 1)) {
            throw new \RuntimeException('The server answered ' . get_debug_type($value) . ' where a number was asked for');
        }

        return (int) $value;
    }

    /**
     * @param list<list<int|string>> $rows
     * @return int the first row's id, 0 for no rows
     */
    private function insert(string $table, string $types, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $row = '(' . implode(', ', array_fill(0, strlen($types), '?')) . ')';
        $stmt = $this->conn->prepareWrite(self::INSERTS[$table] . implode(', ', array_fill(0, count($rows), $row)));
        $this->conn->bind($stmt, str_repeat($types, count($rows)), array_merge(...$rows));

        return $this->conn->executeInsert($stmt);
    }

    /**
     * An IPv6 address is a row of 202_ips_v6 and one of 202_ips naming it (findOrCreateIp()).
     *
     * @param list<string> $addresses
     */
    private function ipv6(array $addresses): void
    {
        $wanted = [];
        foreach ($addresses as $address) {
            $packed = inet_pton($address);
            if ($packed !== false && !isset($this->ids[self::key('ip', [$address])])) {
                $wanted[$packed] = $address;
            }
        }
        ksort($wanted, SORT_STRING);
        foreach (array_chunk($wanted, self::VALUES, true) as $batch) {
            try {
                $missing = $this->takeIpv6($batch);
                if ($missing === []) {
                    continue;
                }
                $this->conn->transaction(function () use ($missing): void {
                    $rows = array_map(static fn (string|int $p): array => [(string) $p, 0], array_keys($missing));
                    $this->insert('202_ips_v6', 'si', $rows);
                    $made = $this->answers(implode(' UNION ALL ', array_map(
                        static fn (int $n): string => "(SELECT $n AS n, ip_id AS id FROM 202_ips_v6"
                            . ' WHERE ip_address = ? ORDER BY ip_id DESC LIMIT 1)',
                        array_keys($rows)
                    )), 's', array_map(static fn (array $r): array => [$r[0]], $rows));
                    $this->insert('202_ips', 'si', array_map(
                        static fn (int $id): array => [(string) $id, 0],
                        array_values($made)
                    ));
                });
                $this->takeIpv6($missing);
            } catch (\RuntimeException $e) {
                error_log('Prosper202 edge clicks: 202_ips_v6 could not be read or written for ' . count($batch)
                    . ' addresses together, so each is looked up alone: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, string> $batch packed => address
     * @return array<string, string> the ones with no row
     */
    private function takeIpv6(array $batch): array
    {
        $packed = array_map(strval(...), array_keys($batch));
        $found = $this->answers(implode(' UNION ALL ', array_map(
            static fn (int $n): string => "(SELECT $n AS n, 202_ips.ip_id AS id FROM 202_ips_v6"
                . ' INNER JOIN 202_ips ON (202_ips.ip_address'
                . ' = CAST(202_ips_v6.ip_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_general_ci)'
                . ' WHERE 202_ips_v6.ip_address = ? ORDER BY 202_ips.ip_id DESC LIMIT 1)',
            array_keys($packed)
        )), 's', array_map(static fn (string $p): array => [$p], $packed));
        foreach ($found as $n => $id) {
            $this->ids[self::key('ip', [$batch[$packed[$n]]])] = $id;
            unset($batch[$packed[$n]]);
        }

        return $batch;
    }

    /**
     * The rows to insert: one of those the collation calls equal, and none it
     * might (id() finds or makes those one at a time).
     *
     * @param list<list<int|string>> $rows
     * @return list<list<int|string>>
     */
    private static function oneOfEach(array $rows): array
    {
        $each = [];
        foreach ($rows as $row) {
            $folded = [];
            foreach ($row as $value) {
                if (is_string($value) && preg_match('/\A[\x20-\x7e]*\z/', $value) !== 1) {
                    continue 2;
                }
                $folded[] = is_string($value) ? strtolower(rtrim($value, ' ')) : $value;
            }
            $each[self::key('', $folded)] ??= $row;
        }

        return array_values($each);
    }

    /**
     * @param list<int|string> $a
     * @param list<int|string> $b
     */
    private static function byValue(array $a, array $b): int
    {
        foreach ($a as $n => $value) {
            $order = is_int($value) ? $value <=> $b[$n] : strcmp($value, (string) $b[$n]);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    /**
     * @param array<string, list<int|string>> $rows
     * @return iterable<array<string, list<int|string>>>
     */
    private static function batches(array $rows): iterable
    {
        $batch = [];
        $bytes = 0;
        foreach ($rows as $key => $row) {
            $size = strlen($key);
            if ($batch !== [] && (count($batch) === self::VALUES || $bytes + $size > self::BYTES)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }
            $batch[$key] = $row;
            $bytes += $size;
        }
        if ($batch !== []) {
            yield $batch;
        }
    }
}
