<?php

declare(strict_types=1);

namespace Tests\User;

use Api\V3\Auth;
use Api\V3\AuthException;
use PHPUnit\Framework\TestCase;
use Prosper202\User\ApiKeyStore;
use Tests\Support\Property;

/**
 * An API key authenticates as its own user and no other spelling of it
 * authenticates at all (documentation/invariants/auth.md, AUTH-20).
 *
 * 202_api_keys.api_key is compared case- and accent-blind by its collation,
 * so two users' keys that differ only by case were one key to the old
 * lookup. On a real server, for a key stored hashed and for one the upgrade
 * has not hashed yet: every spelling of the key by case (64), by an accent
 * and by a character more or less is refused by Auth::fromRequest(), and
 * two users holding keys that differ only by case each authenticate as
 * themselves.
 *
 * @group integration
 */
final class ApiKeyMatchIsExactIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const FIRST = 995051;
    private const SECOND = 995052;
    private const KEY = 'aBcD12eF';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::user(self::FIRST);
        self::user(self::SECOND);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_api_keys', '202_user_role', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::FIRST . ', ' . self::SECOND . ')');
        }
    }

    /** @return list<string> every spelling of KEY that is not KEY */
    private static function otherSpellings(): array
    {
        $spellings = [''];
        foreach (str_split(self::KEY) as $char) {
            $next = [];
            foreach ($spellings as $prefix) {
                foreach (array_unique([strtolower($char), strtoupper($char)]) as $form) {
                    $next[] = $prefix . $form;
                }
            }
            $spellings = $next;
        }
        self::assertCount(64, $spellings);
        $spellings = [...$spellings, 'áBcD12eF', self::KEY . 'x', substr(self::KEY, 0, -1), self::KEY . "\u{00A0}", '%', self::KEY . '%'];

        return array_values(array_filter($spellings, static fn (string $s): bool => $s !== self::KEY));
    }

    private static function userOf(string $key): ?int
    {
        try {
            return Auth::fromRequest(['Authorization' => 'Bearer ' . $key], self::$db)->userId();
        } catch (AuthException $e) {
            self::assertSame(401, $e->getCode(), $e->getMessage());
            self::assertSame('Invalid API key.', $e->getMessage());

            return null;
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function storedForms(): iterable
    {
        yield 'hashed (1.9.80)' => [true];
        yield 'not hashed yet' => [false];
    }

    private static function store(int $userId, string $key, bool $hashed): void
    {
        if ($hashed) {
            ApiKeyStore::insert(self::$db, $userId, $key, null, null, time());

            return;
        }
        self::q("INSERT INTO 202_api_keys (user_id, api_key, created_at) VALUES ($userId, " . self::str($key) . ', ' . time() . ')');
    }

    /** @dataProvider storedForms */
    public function testOnlyTheKeyItselfAuthenticates(bool $hashed): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_api_keys WHERE user_id IN (' . self::FIRST . ', ' . self::SECOND . ')');
        self::store(self::FIRST, self::KEY, $hashed);

        self::assertSame(self::FIRST, self::userOf(self::KEY));
        $count = Property::exhaust(
            'a spelling of the key that is not the key authenticates nobody',
            self::otherSpellings(),
            static function (string $spelling): void {
                self::assertNull(self::userOf($spelling), var_export($spelling, true));
            }
        );
        self::assertSame(63 + 6, $count);
    }

    /** @dataProvider storedForms */
    public function testTwoKeysThatDifferByCaseAreTwoUsers(bool $hashed): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_api_keys WHERE user_id IN (' . self::FIRST . ', ' . self::SECOND . ')');
        self::store(self::FIRST, self::KEY, $hashed);
        self::store(self::SECOND, strtolower(self::KEY), $hashed);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(self::FIRST, self::userOf(self::KEY));
            self::assertSame(self::SECOND, self::userOf(strtolower(self::KEY)));
        }
        self::assertNull(self::userOf(strtoupper(self::KEY)));
    }
}
