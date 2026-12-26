<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use InvalidArgumentException;

/** The same compiler validates drafts and publishes the account's entire pool graph. */
final class OfferPoolPolicy
{
    public const EMPTY = ['pools' => [], 'offers' => []];
    public const KEY = '/^[a-z][a-z0-9_-]{0,39}$/D';
    public const MAX_BYTES = 524288;

    /**
     * The pools and offer rules of one policy that another leaves out, as "pool x" and "offer rule for campaign 3".
     *
     * @return list<string>
     */
    public static function leftOut(array $from, array $to): array
    {
        $named = static fn (array $policy): array => [
            ...array_map(static fn ($pool): string => 'pool ' . $pool['id'], array_values($policy['pools'])),
            ...array_map(static fn ($offer): string => 'offer rule for campaign ' . $offer['campaign'], array_values($policy['offers'])),
        ];

        return array_values(array_diff($named($from), $named($to)));
    }

    /** Validate account references before preview or save. Missing live rows never become candidates. */
    public static function validate(array $input, array $catalog): array
    {
        self::keys($input, ['pools', 'offers']);
        $pools = [];
        $offers = [];
        foreach (self::items($input['pools'] ?? null, 100) as $row) {
            self::keys($row, [
                'id', 'name', 'mode', 'allow', 'campaigns', 'products', 'categories',
                'domains', 'skus', 'plans', 'exclude', 'limit', 'days', 'paused',
            ]);
            $id = self::text($row['id'] ?? '', 40);
            if (!preg_match(self::KEY, $id) || isset($pools[$id])) {
                throw new InvalidArgumentException('Use a unique pool key starting with a lowercase letter.');
            }
            $pool = [
                'id' => $id,
                'name' => self::text($row['name'] ?? ''),
                'mode' => self::option($row['mode'] ?? 'hybrid', ['manual', 'automatic', 'hybrid']),
                'paused' => self::flag($row['paused'] ?? false),
                'limit' => self::number($row['limit'] ?? 3, 0, 100),
                'days' => self::number($row['days'] ?? 21, 1, 365),
            ];
            foreach (['campaigns', 'products', 'categories', 'exclude'] as $field) {
                $kind = $field === 'exclude' ? 'campaigns' : $field;
                $pool[$field] = self::values($row[$field] ?? [], static fn ($v) => self::ref($v, $catalog[$kind]));
            }
            foreach (['allow', 'domains', 'skus', 'plans'] as $field) {
                $pool[$field] = self::values($row[$field] ?? [], static fn ($v) => self::text($v));
            }
            foreach ($pool['domains'] as &$domain) {
                $domain = strtolower($domain);
                if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || str_ends_with($domain, '.')) {
                    throw new InvalidArgumentException('Enter each exact hostname without a scheme, path, wildcard or port.');
                }
            }
            unset($domain);
            $pools[$id] = $pool;
        }
        foreach ($pools as $pool) {
            foreach ($pool['allow'] as $to) {
                if ($to === $pool['id'] || !isset($pools[$to])) {
                    throw new InvalidArgumentException('A cross-sell must point to another existing pool.');
                }
            }
        }
        foreach (self::items($input['offers'] ?? null, 2000) as $row) {
            self::keys($row, [
                'campaign', 'product', 'sku', 'plan', 'kind', 'requires', 'excludes', 'priority', 'margin',
            ]);
            $id = self::ref($row['campaign'] ?? 0, $catalog['campaigns']);
            if (isset($offers[$id])) {
                throw new InvalidArgumentException('Use only one offer rule per campaign.');
            }
            $offer = [
                'campaign' => $id,
                'kind' => self::option($row['kind'] ?? 'standard', ['standard', 'upgrade', 'downgrade', 'context']),
                'priority' => self::number($row['priority'] ?? 0, 0, 100),
                'margin' => self::number($row['margin'] ?? 100, 0, 100),
                'product' => ($row['product'] ?? 0) === 0 ? 0 : self::ref($row['product'], $catalog['products']),
            ];
            foreach (['plan', 'sku'] as $field) {
                $offer[$field] = ($row[$field] ?? '') === '' ? '' : self::text($row[$field]);
            }
            foreach (['requires', 'excludes'] as $field) {
                $offer[$field] = self::values($row[$field] ?? [], static function ($value) use ($catalog, $id) {
                    [$kind, $key] = array_pad(explode(':', self::text($value, 265), 2), 2, '');
                    if (in_array($kind, ['plan', 'sku'], true)) {
                        return $kind . ':' . self::text($key);
                    }
                    if (
                        !in_array($kind, ['campaign', 'product'], true) || !ctype_digit($key)
                        || ($kind === 'campaign' && (int) $key === $id)
                    ) {
                        throw new InvalidArgumentException('Choose a valid prerequisite or exclusion.');
                    }

                    return $kind . ':' . self::ref((int) $key, $catalog[$kind . 's']);
                });
            }
            if (in_array($offer['kind'], ['upgrade', 'downgrade'], true) && !$offer['requires']) {
                throw new InvalidArgumentException('Select what the customer must own before an upgrade or downgrade.');
            }
            if (array_intersect($offer['requires'], $offer['excludes'])) {
                throw new InvalidArgumentException('An offer cannot both require and exclude the same item.');
            }
            $offers[$id] = $offer;
        }
        $policy = ['pools' => array_values($pools), 'offers' => array_values($offers)];
        if (strlen(json_encode($policy, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
            throw new InvalidArgumentException('These settings exceed the policy size limit.');
        }

        return $policy;
    }

    /** Only normal HTTP(S) campaign destinations are eligible for publishing. */
    public static function host(string $url): string
    {
        $parts = parse_url(trim($url));
        if (
            !is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            return '';
        }
        $host = strtolower($parts['host'] ?? '');

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $host : '';
    }

    private static function keys(mixed $row, array $keys): void
    {
        if (is_array($row) && in_array(null, $row, true)) {
            throw new InvalidArgumentException('A pool setting cannot be null. Omit optional fields to use the defaults.');
        }
        if (!is_array($row) || array_diff(array_keys($row), $keys)) {
            throw new InvalidArgumentException('Unrecognized offer pool setting.');
        }
    }

    private static function items(mixed $values, int $max = 2000): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > $max) {
            throw new InvalidArgumentException("Expected a list of up to $max entries.");
        }

        return $values;
    }

    private static function values(mixed $values, callable $check): array
    {
        return array_values(array_unique(array_map($check, self::items($values))));
    }

    private static function ref(mixed $id, array $rows): int
    {
        if (!is_int($id) || !isset($rows[$id]) || $id < 1) {
            throw new InvalidArgumentException('A referenced campaign, category or product is unavailable in this account.');
        }

        return $id;
    }

    private static function number(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Enter a whole number between $min and $max.");
        }

        return $value;
    }

    private static function option(mixed $value, array $options): string
    {
        if (!in_array($value, $options, true)) {
            throw new InvalidArgumentException('Unknown recommendation mode or offer type.');
        }

        return $value;
    }

    private static function flag(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException('Invalid pool status.');
        }

        return $value;
    }

    private static function text(mixed $value, int $length = 255): string
    {
        if (
            !is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f]/', $value)
            || mb_strlen($value) > $length
        ) {
            throw new InvalidArgumentException("Enter a non-empty value of up to $length characters.");
        }

        return trim($value);
    }
}
