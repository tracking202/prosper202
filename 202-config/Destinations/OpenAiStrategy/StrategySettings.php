<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Destinations\DestinationInputException;

/**
 * The ChatGPT Ads optimization strategy's settings (a ChatGPT Ads
 * destination's `optimize` object): off unless switched on, and when on, the
 * rules a sale meets to go to OpenAI as the campaign's goal event. A sale
 * that does not meet them goes as the custom event OTHER_EVENT, which OpenAI
 * counts but cannot bid on, or is not sent (`others` withhold).
 *
 * `since` is when the strategy was last switched on: written by the store
 * (DestinationStore), read-only to clients. Conversions made before it go as
 * they did without the strategy, so a sale whose browser event already went
 * under the goal's name is never sent again under another.
 *
 * @phpstan-type Strategy array{enabled: bool, hold_days: int, max_refund_pct: int, new_customers_only: bool,
 *     min_value: ?string, min_profit: ?string, others: string, value: string, margin_pct: ?float, since?: int}
 */
final class StrategySettings
{
    public const KEYS = ['enabled', 'hold_days', 'max_refund_pct', 'new_customers_only', 'min_value', 'min_profit', 'others', 'value', 'margin_pct', 'since'];
    public const DEFAULT_HOLD_DAYS = 3;
    /** OpenAI refuses an event more than 7 days old; a day is left for the queue. */
    public const MAX_HOLD_DAYS = 6;
    public const DEFAULT_MAX_REFUND_PCT = 50;
    public const OTHERS = ['custom', 'withhold'];
    public const VALUES = ['revenue', 'profit'];
    /** The custom event a sale that does not qualify goes as, from the server and the browser alike. */
    public const OTHER_EVENT = 'p202_sale';

    private function __construct()
    {
    }

    /**
     * The strategy as a new destination's form starts it: off, with the
     * beginner defaults ready for when it is switched on.
     *
     * @return Strategy
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'hold_days' => self::DEFAULT_HOLD_DAYS,
            'max_refund_pct' => self::DEFAULT_MAX_REFUND_PCT,
            'new_customers_only' => true,
            'min_value' => null,
            'min_profit' => null,
            'others' => 'custom',
            'value' => 'revenue',
            'margin_pct' => null,
        ];
    }

    /**
     * The settings checked and filled with defaults, or null when none were
     * given. $goalTypes are the event types the destination sends (its own
     * and every campaign's): a strategy on needs each to be a standard type,
     * since only a standard event can be a campaign's goal.
     *
     * @param list<string> $goalTypes
     * @return Strategy|null
     * @throws DestinationInputException naming the field
     */
    public static function validate(mixed $given, array $goalTypes): ?array
    {
        if ($given === null) {
            return null;
        }
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new DestinationInputException('settings.optimize', 'optimize must be an object.');
        }
        foreach (array_keys($given) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new DestinationInputException('settings.optimize.' . $key, 'optimize.' . $key . ' is not a strategy setting; the settings are ' . implode(', ', self::KEYS) . '.');
            }
        }
        $out = self::defaults();
        if (!array_key_exists('enabled', $given) || !is_bool($given['enabled'])) {
            throw new DestinationInputException('settings.optimize.enabled', 'optimize.enabled must be true or false.');
        }
        $out['enabled'] = $given['enabled'];
        foreach (['new_customers_only'] as $flag) {
            if (array_key_exists($flag, $given)) {
                if (!is_bool($given[$flag])) {
                    throw new DestinationInputException('settings.optimize.' . $flag, 'optimize.' . $flag . ' must be true or false.');
                }
                $out[$flag] = $given[$flag];
            }
        }
        if (array_key_exists('hold_days', $given)) {
            $out['hold_days'] = self::int($given['hold_days'], 'hold_days', 0, self::MAX_HOLD_DAYS, 'the days to wait before deciding about a sale (0 to ' . self::MAX_HOLD_DAYS . ': OpenAI refuses events more than 7 days old)');
        }
        if (array_key_exists('max_refund_pct', $given)) {
            $out['max_refund_pct'] = self::int($given['max_refund_pct'], 'max_refund_pct', 1, 100, 'the share of a sale refunded or charged back during the wait, in percent, at which it no longer qualifies (1 to 100)');
        }
        foreach (['min_value', 'min_profit'] as $money) {
            if (array_key_exists($money, $given) && $given[$money] !== null) {
                $out[$money] = self::money($given[$money], $money);
            }
        }
        foreach (['others' => self::OTHERS, 'value' => self::VALUES] as $key => $allowed) {
            if (array_key_exists($key, $given)) {
                if (!is_string($given[$key]) || !in_array($given[$key], $allowed, true)) {
                    throw new DestinationInputException('settings.optimize.' . $key, 'optimize.' . $key . ' must be one of: ' . implode(', ', $allowed) . '.');
                }
                $out[$key] = $given[$key];
            }
        }
        if (array_key_exists('margin_pct', $given) && $given['margin_pct'] !== null) {
            $margin = $given['margin_pct'];
            if (!is_int($margin) && !is_float($margin) || !is_finite((float) $margin) || (float) $margin <= 0 || (float) $margin > 100) {
                throw new DestinationInputException('settings.optimize.margin_pct', 'optimize.margin_pct must be a number above 0 and at most 100: the gross margin used to work out profit, in percent (leave it out to use the campaign\'s, then the account\'s).');
            }
            $out['margin_pct'] = round((float) $margin, 2);
        }
        if (array_key_exists('since', $given)) {
            if (!is_int($given['since']) || $given['since'] <= 0) {
                throw new DestinationInputException('settings.optimize.since', 'optimize.since is when the strategy was switched on, kept by Prosper202; leave it out.');
            }
            $out['since'] = $given['since'];
        }
        if ($out['enabled']) {
            foreach ($goalTypes as $type) {
                if ($type === 'custom') {
                    throw new DestinationInputException('settings.optimize.enabled', 'The optimization strategy needs a standard event type as the goal (OpenAI cannot bid on a custom event); set event_type to one of OpenAI\'s standard types first.');
                }
            }
        }

        return $out;
    }

    /**
     * The strategy as saved: `since` carried from what was stored while it
     * stays on, set to $now when it is switched on, dropped when it is off.
     * A `since` the client sent that differs from the stored one is refused,
     * not overwritten (CLAUDE.md #4).
     *
     * @param array<string, mixed>|null $stored the stored optimize object, or null
     * @param array<string, mixed>|null $next the validated one, or null
     * @return array<string, mixed>|null
     */
    public static function withSince(?array $stored, ?array $next, int $now): ?array
    {
        if ($next === null) {
            return null;
        }
        $was = is_array($stored) && ($stored['enabled'] ?? false) === true && is_int($stored['since'] ?? null) ? $stored['since'] : null;
        if (array_key_exists('since', $next) && $next['since'] !== $was) {
            throw new DestinationInputException('settings.optimize.since', 'optimize.since is when the strategy was switched on, kept by Prosper202; leave it out or send the stored value.');
        }
        unset($next['since']);
        if ($next['enabled'] === true) {
            $next['since'] = $was ?? $now;
        }

        return $next;
    }

    /**
     * The strategy a send goes by, or null when it is off or the conversion
     * was made before it was switched on.
     *
     * @param array<string, mixed> $settings the destination's settings
     * @return Strategy|null
     */
    public static function inForce(array $settings, int $convTime): ?array
    {
        $s = $settings['optimize'] ?? null;
        if (!is_array($s) || ($s['enabled'] ?? false) !== true) {
            return null;
        }
        if (!is_int($s['since'] ?? null) || $convTime < $s['since']) {
            return null;
        }

        return $s + self::defaults();
    }

    /** Whether the strategy is on (whatever the conversion's time). */
    public static function isOn(array $settings): bool
    {
        $s = $settings['optimize'] ?? null;

        return is_array($s) && ($s['enabled'] ?? false) === true;
    }

    private static function int(mixed $value, string $key, int $min, int $max, string $what): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new DestinationInputException('settings.optimize.' . $key, 'optimize.' . $key . ' must be a whole number: ' . $what . '.');
        }

        return $value;
    }

    private static function money(mixed $value, string $key): string
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);
        if (is_float($value) && is_finite($value)) {
            $text = rtrim(rtrim(sprintf('%.5F', $value), '0'), '.');
        }
        if ($text === null || preg_match('/\A[0-9]{1,9}(\.[0-9]{1,5})?\z/D', $text) !== 1) {
            throw new DestinationInputException('settings.optimize.' . $key, 'optimize.' . $key . ' must be an amount of at least 0 in the account\'s currency, such as 25 or 25.50, or null for no minimum.');
        }

        return Amount::fromUnits(Amount::toUnits($text));
    }
}
