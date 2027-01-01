<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

final class Settings
{
    const OPTION = 'prosper202_oa_settings';
    const SECRET = 'prosper202_oa_secret';

    /** Consent: 'auto' follows a detected banner and records when there is none; 'always_ask' waits for a yes; 'not_needed' records. */
    const DEFAULTS = array(
        'window_days' => 90,
        'consent' => 'auto',
        'respect_gpc' => false,
        'keep_days' => 400,
        'delete_on_uninstall' => false,
    );

    public static function all(): array
    {
        $stored = get_option(self::OPTION, array());
        return array_merge(self::DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : array());
    }

    /** @return mixed */
    public static function get(string $name)
    {
        return self::all()[$name];
    }

    /**
     * Saves what is valid and names what is not; nothing is saved when anything is refused.
     *
     * @param array<string, mixed> $values
     * @return array<string, string> setting name to the reason it was refused
     */
    public static function save(array $values): array
    {
        $errors = array();
        Options::fresh(self::OPTION);
        $clean = self::all();
        foreach ($values as $name => $value) {
            switch ($name) {
                case 'window_days':
                case 'keep_days':
                    $min = $name === 'window_days' ? 1 : 30;
                    $max = $name === 'window_days' ? 365 : 3650;
                    if (!is_scalar($value) || !preg_match('/^\d{1,4}$/', trim((string) $value)) || (int) $value < $min || (int) $value > $max) {
                        /* translators: 1: smallest number of days, 2: largest number of days */
                        $errors[$name] = sprintf(__('Enter a whole number of days from %1$d to %2$d.', 'prosper202-order-attribution'), $min, $max);
                        break;
                    }
                    $clean[$name] = (int) $value;
                    break;
                case 'consent':
                    if (!in_array($value, array('auto', 'always_ask', 'not_needed'), true)) {
                        $errors[$name] = __('Choose one of the listed consent options.', 'prosper202-order-attribution');
                        break;
                    }
                    $clean[$name] = $value;
                    break;
                case 'respect_gpc':
                case 'delete_on_uninstall':
                    if (!in_array($value, array(true, false, '1', '0', 1, 0), true)) {
                        $errors[$name] = __('This must be on or off.', 'prosper202-order-attribution');
                        break;
                    }
                    $clean[$name] = (bool) (int) $value;
                    break;
                default:
                    $errors[$name] = __('There is no such setting.', 'prosper202-order-attribution');
            }
        }
        if (!$errors) {
            update_option(self::OPTION, $clean, true);
        }
        return $errors;
    }

    /** The key for hashing emails and accounts. Kept apart from WordPress's salts, which owners rotate. */
    public static function secret(): string
    {
        $secret = get_option(self::SECRET);
        return is_string($secret) && strlen($secret) === 64 ? $secret : self::ensureSecret();
    }

    public static function ensureSecret(): string
    {
        // Several first visitors make one each, and all must go on with the one that was stored.
        Options::add(self::SECRET, bin2hex(random_bytes(32)), true);
        $secret = get_option(self::SECRET);
        if (is_string($secret) && strlen($secret) !== 64) {
            Options::swap(self::SECRET, $secret, bin2hex(random_bytes(32)));
            $secret = get_option(self::SECRET);
        }
        if (!is_string($secret) || strlen($secret) !== 64) {
            throw new \RuntimeException('The key for hashing emails and accounts could not be made or read.');
        }
        return $secret;
    }
}
