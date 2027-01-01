<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Digistore24;

use InvalidArgumentException;

/**
 * An account's Digistore24 IPN passphrase, which the seller makes up and
 * enters both here and in the IPN connection, sealed under NAME; and the
 * signature Digistore24 makes with it. Nothing serves it back.
 */
final class Digistore24Passphrase
{
    public const NAME = 'digistore24_passphrase';

    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 250;

    private function __construct()
    {
    }

    /**
     * The passphrase a caller sent, trimmed; "" is none. Refused, never by
     * its text, when it cannot be one.
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $raw): string
    {
        $passphrase = trim($raw);
        if ($passphrase !== '' && self::stored($passphrase) === []) {
            throw new InvalidArgumentException('The passphrase is ' . self::MIN_LENGTH . ' to ' . self::MAX_LENGTH
                . ' letters, digits and punctuation, without spaces or accented letters. Make one up and enter the same'
                . ' in Digistore24.');
        }

        return $passphrase;
    }

    /** @return list<string> the stored passphrase, none when it cannot be one */
    public static function stored(string $value): array
    {
        $length = strlen($value);

        return preg_match(
            '/^[\x21-\x7E]+$/D',
            $value
        ) === 1 && $length >= self::MIN_LENGTH && $length <= self::MAX_LENGTH
            ? [$value]
            : [];
    }

    /**
     * sha_sign of a notification's fields (Digistore24's IPN guide): each
     * field that is not empty as name=value and the passphrase, in the order
     * of the names.
     *
     * @param array<array-key, string> $fields
     */
    public static function sign(array $fields, #[\SensitiveParameter] string $passphrase): string
    {
        unset($fields['sha_sign'], $fields['SHASIGN']);
        ksort($fields, SORT_STRING);
        $signed = '';
        foreach ($fields as $name => $value) {
            if ($value !== '') {
                $signed .= $name . '=' . $value . $passphrase;
            }
        }

        return strtoupper(hash('sha512', $signed));
    }
}
