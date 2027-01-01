<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\ContactHashes;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;

final class ContactHashesTest extends TestCase
{
    public function testTheyAreKeptAsLongAsTheLongestAnyDestinationTakesASaleFor(): void
    {
        $days = array_map(
            static fn ($type): int => $type->backfillDays(),
            (new DestinationStore(new Connection($this->createStub(\mysqli::class))))->types()
        );
        self::assertGreaterThan(3, count($days), 'every destination type is asked');
        self::assertSame(ContactHashes::KEEP_DAYS, max($days));
    }

    public function testOneOrTwoOfEachKindAreReadInTheOrderSent(): void
    {
        [$b, $a, $p] = [str_repeat('b', 64), str_repeat('a', 64), hash('sha256', '15551234567')];

        self::assertSame(
            [['email' => [$b, $a], 'phone' => [$p]], []],
            ContactHashes::read(['hashed_email' => [strtoupper($b), $a], 'hashed_phone' => $p, 'payout' => 3])
        );
        self::assertSame(
            [['email' => [$a]], []],
            ContactHashes::read(['hashed_email' => [$a, strtoupper($a)], 'hashed_phone' => null])
        );
        self::assertSame([[], []], ContactHashes::read(['payout' => 3]));
    }

    /** @dataProvider refused */
    public function testAnythingElseIsAnErrorNamingItsField(string $field, mixed $sent, string $says): void
    {
        [$hashes, $errors] = ContactHashes::read([$field => $sent]);

        self::assertSame([$field], array_keys($errors));
        self::assertStringContainsString($says, $errors[$field]);
        self::assertSame([], $hashes);
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function refused(): array
    {
        $a = str_repeat('a', 64);

        return [
            'an address in the clear' => ['hashed_email', 'jane@example.com', 'hash the address before you send it'],
            'a number in the clear' => ['hashed_phone', '+1 555 123 4567', 'hash the number before you send it'],
            'an MD5' => ['hashed_email', md5('x'), '64 hex characters'],
            'a trailing newline' => ['hashed_email', $a . "\n", '64 hex characters'],
            'a number' => ['hashed_phone', 15551234567, '64 hex characters'],
            'nothing' => ['hashed_email', '', '64 hex characters'],
            'an empty list' => ['hashed_email', [], 'a list of 1 to 2'],
            'three' => ['hashed_email', [$a, str_repeat('b', 64), str_repeat('c', 64)], 'a list of 1 to 2'],
            'an object' => ['hashed_email', ['google' => $a], '64 hex characters'],
        ];
    }

    public function testNothingIsKeptOfAFieldThatIsPartlyWrong(): void
    {
        [$hashes, $errors] = ContactHashes::read(['hashed_email' => [str_repeat('a', 64), 'jane@example.com']]);

        self::assertArrayHasKey('hashed_email', $errors);
        self::assertSame([], $hashes);
    }
}
