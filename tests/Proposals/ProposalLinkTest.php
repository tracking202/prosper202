<?php

declare(strict_types=1);

namespace Tests\Proposals;

use PHPUnit\Framework\TestCase;
use Prosper202\Proposals\ProposalLink;

final class ProposalLinkTest extends TestCase
{
    private const CHANGE = 'chg_0123456789abcdef01234567';

    private static function key(string $byte = 'k'): string
    {
        return str_repeat($byte, 32);
    }

    public function testALinkOpensItsChangeForItsUserUntilItEnds(): void
    {
        $link = ProposalLink::issue(self::CHANGE, 7, 1000, self::key());
        self::assertSame(self::CHANGE, ProposalLink::read($link, 7, 1000, self::key()));
        self::assertNull(ProposalLink::read($link, 7, 1001, self::key()), 'ended');
        self::assertNull(ProposalLink::read($link, 8, 1000, self::key()), 'another user');
        self::assertNull(ProposalLink::read($link, 7, 1000, self::key('x')), 'another install');
    }

    public function testEveryPartOfALinkIsSigned(): void
    {
        [$change, $user, $end, $signature] = explode('.', ProposalLink::issue(self::CHANGE, 7, 1000, self::key()));
        $altered = [
            'the change' => [strrev($change), $user, $end, $signature],
            'the user' => [$change, '8', $end, $signature],
            'the end' => [$change, $user, '9999999999', $signature],
            'the signature' => [$change, $user, $end, strrev($signature)],
            'no signature' => [$change, $user, $end, ''],
            'digits moved between the user and the end' => [$change, '71', '000', $signature],
        ];
        foreach ($altered as $what => $parts) {
            self::assertNull(ProposalLink::read(implode('.', $parts), (int) $parts[1], 1, self::key()), $what);
        }
        foreach ([null, '', [], ['x'], 'chg_' . $change, "$change.$user.$end.$signature\n"] as $malformed) {
            self::assertNull(ProposalLink::read($malformed, 7, 1, self::key()));
        }
    }

    public function testOnlyAChangeOfAUserIsLinked(): void
    {
        foreach ([['chg_short', 7, 1000], [self::CHANGE, 0, 1000], [self::CHANGE, 7, 0]] as [$change, $user, $end]) {
            try {
                ProposalLink::issue($change, $user, $end, self::key());
                self::fail("$change of $user until $end was linked");
            } catch (\InvalidArgumentException $refused) {
                self::assertSame('A proposal link names a change, a user and an end', $refused->getMessage());
            }
        }
    }
}
