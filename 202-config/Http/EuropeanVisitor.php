<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * Whether privacy 'eu' holds back for an address: unless GeoIP places it
 * outside Europe and outside the European Union, it does
 * (PrivacyMode::mayBeEuropean()).
 *
 * Holding back is also the answer whenever nobody can place the address: no
 * GeoIP library, a database that cannot be opened, an address the database
 * does not hold (a private or documentation range, a block allocated after
 * the database was built — the shipped one is GeoLite2 of 2018-07-03, until
 * Prosper202\GeoIp\GeoIpRefresh replaces it). Each of those masks more, never
 * less. That database also has the United Kingdom in the EU, which changes
 * nothing here: the UK is on continent EU, which holds back either way.
 *
 * One implementation for both places that ask: the click path
 * (connect2.php's p202VisitorMayBeInEu()) and the app intakes
 * (StoredVisitorIp::forAccount()), which do not load connect2.php.
 */
final class EuropeanVisitor
{
    /** The GeoIP database the click path's getGeoData() reads. */
    public const DATABASE = \Prosper202\GeoIp\CityDatabase::PATH;

    private function __construct()
    {
    }

    public static function mayBe(string $address, string $database = self::DATABASE): bool
    {
        return self::forMany($database)($address);
    }

    /**
     * mayBe() for a run of addresses (an export's lines): the database is
     * opened once, at the first address that needs it, and one that cannot
     * be opened is logged once.
     *
     * @return \Closure(string): bool
     */
    public static function forMany(string $database = self::DATABASE): \Closure
    {
        $reader = null;

        return static function (string $address) use ($database, &$reader): bool {
            if ($address === '' || $reader === false || !class_exists(\GeoIp2\Database\Reader::class)) {
                return true;
            }
            try {
                $reader ??= new \GeoIp2\Database\Reader($database);
            } catch (\Throwable $e) {
                $reader = false;
                error_log('p202 privacy: the GeoIP database ' . $database . ' could not be opened (' . $e->getMessage()
                    . '); every visitor is treated as possibly European');

                return true;
            }
            try {
                $record = $reader->city($address);
            } catch (\Throwable) {
                // Not in the database (AddressNotFoundException), or not an address.
                return true;
            }

            return PrivacyMode::mayBeEuropean($record->country->isInEuropeanUnion, $record->continent->code);
        };
    }
}
