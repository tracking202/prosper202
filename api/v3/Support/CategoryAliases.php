<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ValidationException;

/**
 * The category names of the v3 API: `/categories` for `/aff-networks`,
 * `category_id` for `aff_network_id` and `category_name` for
 * `aff_network_name`. Each is rewritten to the stored name before anything
 * reads the request, so auth scopes, permissions, staging, dry runs and
 * idempotency see one resource whichever name the client used. Answers keep
 * the stored names.
 *
 * Both spellings with different values is refused naming both, never
 * resolved by picking one (CLAUDE.md #4).
 */
final class CategoryAliases
{
    private const PATH_ALIAS = '/categories';
    private const PATH_STORED = '/aff-networks';

    /** @var array<string, string> alias => stored key, on any query string */
    private const QUERY_KEYS = ['category_id' => 'aff_network_id'];

    /**
     * The path with a leading `/categories` segment read as `/aff-networks`.
     */
    public static function path(string $path): string
    {
        if ($path === self::PATH_ALIAS || str_starts_with($path, self::PATH_ALIAS . '/')) {
            return self::PATH_STORED . substr($path, strlen(self::PATH_ALIAS));
        }

        return $path;
    }

    /**
     * `category_id` and `filter[category_id]` read as `aff_network_id`.
     *
     * @param array<array-key, mixed> $query
     * @return array<array-key, mixed>
     * @throws ValidationException
     */
    public static function query(array $query): array
    {
        $query = self::renamed($query, self::QUERY_KEYS, '');
        if (isset($query['filter']) && is_array($query['filter'])) {
            $query['filter'] = self::renamed($query['filter'], self::QUERY_KEYS, 'filter');
        }

        return $query;
    }

    /**
     * The body's category keys renamed: `category_id` on any route, and
     * `category_name` on `/aff-networks`. A bulk-upsert body (a list of rows,
     * or `{"rows": [...]}`) has each row renamed.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     * @throws ValidationException
     */
    public static function body(string $path, array $payload): array
    {
        $keys = self::bodyKeys($path);
        if (str_ends_with($path, '/bulk-upsert')) {
            if (array_is_list($payload)) {
                return self::rows($payload, $keys, 'rows');
            }
            if (isset($payload['rows']) && is_array($payload['rows']) && array_is_list($payload['rows'])) {
                $payload['rows'] = self::rows($payload['rows'], $keys, 'rows');
            }

            return $payload;
        }

        return self::renamed($payload, $keys, '');
    }

    /** @return array<string, string> */
    private static function bodyKeys(string $path): array
    {
        if ($path === self::PATH_STORED || str_starts_with($path, self::PATH_STORED . '/')) {
            return ['category_id' => 'aff_network_id', 'category_name' => 'aff_network_name'];
        }

        return ['category_id' => 'aff_network_id'];
    }

    /**
     * @param list<mixed> $rows
     * @param array<string, string> $keys
     * @return list<mixed>
     * @throws ValidationException
     */
    private static function rows(array $rows, array $keys, string $prefix): array
    {
        foreach ($rows as $i => $row) {
            if (is_array($row)) {
                $rows[$i] = self::renamed($row, $keys, $prefix . '[' . $i . ']');
            }
        }

        return $rows;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<string, string> $keys alias => stored key
     * @return array<array-key, mixed>
     * @throws ValidationException
     */
    private static function renamed(array $values, array $keys, string $prefix): array
    {
        foreach ($keys as $alias => $stored) {
            if (!array_key_exists($alias, $values)) {
                continue;
            }
            if (array_key_exists($stored, $values) && !self::same($values[$alias], $values[$stored])) {
                $aliasName = self::name($prefix, $alias);
                $storedName = self::name($prefix, $stored);
                throw new ValidationException(
                    "$aliasName and $storedName name the same field with different values",
                    [$aliasName => "Send $aliasName or $storedName, not both with different values."]
                );
            }
            if (!array_key_exists($stored, $values)) {
                $values[$stored] = $values[$alias];
            }
            unset($values[$alias]);
        }

        return $values;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_scalar($a) && is_scalar($b) && !is_bool($a) && !is_bool($b)) {
            return (string) $a === (string) $b;
        }

        return $a === $b;
    }

    private static function name(string $prefix, string $key): string
    {
        return $prefix === '' ? $key : $prefix . '[' . $key . ']';
    }
}
