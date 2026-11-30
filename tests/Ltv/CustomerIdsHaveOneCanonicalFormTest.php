<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Identity\CustomerId;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlCustomerRepository;
use Tests\Support\Property;

/**
 * A customer id is read by two implementations that must be one rule: the
 * LTV ledger's alias (MysqlCustomerRepository: the type normalized, the value
 * trimmed and canonicalized, as every resolution path does before it hashes
 * the alias) and the identity graph's CustomerId::canonical(). An id one
 * takes and the other refuses, or that they spell differently, is a customer
 * the ledger records and the graph cannot link (and erase() cannot reach).
 *
 * Every (type, value) of a domain built from the edges: case, padding, a
 * trailing newline, a colon, a digest one character short or long.
 */
final class CustomerIdsHaveOneCanonicalFormTest extends TestCase
{
    /** The ledger's reading: "type:value", or null where it refuses or names no one. */
    private static function ledgerForm(?string $type, string $value): ?string
    {
        $repository = (new \ReflectionClass(MysqlCustomerRepository::class))->newInstanceWithoutConstructor();
        $normalize = new \ReflectionMethod(MysqlCustomerRepository::class, 'normalizeAliasType');
        // As resolveOrCreateByAlias(), addAlias() and findCustomerByAlias() read one.
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $type = $normalize->invoke($repository, $type, 'customer_ref_type');
            self::assertIsString($type);

            return $type . ':' . MysqlCustomerRepository::canonicalizeAliasValue($type, $value, 'customer_ref');
        } catch (LtvInputException) {
            return null;
        }
    }

    public function testTheLedgerAndTheIdentityGraphReadAnIdAlike(): void
    {
        $md5 = md5('a@example.com');
        $sha = hash('sha256', 'a@example.com');
        $types = [null, '', ' ', 'custom', 'CUSTOM', ' Custom ', 'email_md5', 'EMAIL_MD5', 'email_sha256', 'esp_id',
            'merchant_id', 'subid', 'bogus', 'custom:', 'email', "custom\n"];
        $values = ['', ' ', 'a', ' a ', 'A', 'a:b', "a\n", "a\0", 'é', $md5, strtoupper($md5), $md5 . "\n", ' ' . $md5,
            substr($md5, 1), $md5 . 'a', substr($md5, 1) . 'g', $sha, strtoupper($sha), $sha . "\n", substr($sha, 1),
            str_repeat('a', 255)];
        $domain = [];
        foreach ($types as $type) {
            foreach ($values as $value) {
                $domain[] = [$type, $value];
            }
        }
        $forms = [];
        $checked = Property::exhaust(
            'CustomerId::canonical() is the ledger\'s alias',
            $domain,
            static function (array $case) use (&$forms): void {
                [$type, $value] = $case;
                $ledger = self::ledgerForm($type, $value);
                self::assertSame($ledger, CustomerId::canonical($value, $type));
                if ($ledger !== null) {
                    $forms[$ledger] = true;
                }
            }
        );
        self::assertSame(count($types) * count($values), $checked);
        // Both readings were reached: ids taken, in more than one form, and ids refused.
        self::assertGreaterThan(20, count($forms));
        self::assertNull(CustomerId::canonical(substr($md5, 1), 'email_md5'));
        self::assertSame('email_md5:' . $md5, CustomerId::canonical(' ' . strtoupper($md5) . "\n", 'Email_MD5'));
    }
}
