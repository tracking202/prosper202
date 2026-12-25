<?php

declare(strict_types=1);

namespace Tests\User\TwoFactor;

use PHPUnit\Framework\TestCase;
use Prosper202\User\TwoFactor\Base32;
use Prosper202\User\TwoFactor\RecoveryCodes;
use Prosper202\User\TwoFactor\SecondStep;
use Prosper202\User\TwoFactor\SignInProof;
use Prosper202\User\TwoFactor\Totp;

final class TotpTest extends TestCase
{
    private const SECRET = '12345678901234567890';

    /** RFC 6238 appendix B's SHA-1 rows, whose last six digits are the six-digit code. */
    public static function rfcVectors(): iterable
    {
        foreach (
            [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
            2000000000 => '69279037', 20000000000 => '65353130'] as $time => $eight
        ) {
            yield (string) $time => [$time, substr($eight, 2)];
        }
    }

    /** @dataProvider rfcVectors */
    public function testCodesAreTheStandards(int $time, string $code): void
    {
        self::assertSame($code, Totp::codeAt(self::SECRET, intdiv($time, 30)));
        self::assertSame(intdiv($time, 30), Totp::matchingStep(self::SECRET, $code, $time));
    }

    public function testOneStepOfClockDriftIsTakenAndTwoAreNot(): void
    {
        $now = 1_800_000_015;
        $step = intdiv($now, 30);
        foreach ([-1, 0, 1] as $off) {
            self::assertSame($step + $off, Totp::matchingStep(self::SECRET, Totp::codeAt(self::SECRET, $step + $off), $now));
        }
        foreach ([-2, 2] as $off) {
            self::assertNull(Totp::matchingStep(self::SECRET, Totp::codeAt(self::SECRET, $step + $off), $now));
        }
    }

    public function testNothingButTheCodeMatches(): void
    {
        $code = Totp::codeAt(self::SECRET, 0);
        foreach (['', '0', substr($code, 1), $code . '0', ' ' . $code] as $typed) {
            self::assertNull(Totp::matchingStep(self::SECRET, $typed, 10), $typed);
        }
    }

    public function testBase32IsTheStandards(): void
    {
        foreach (
            ['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB',
            'foobar' => 'MZXW6YTBOI', self::SECRET => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'] as $bytes => $text
        ) {
            self::assertSame($text, Base32::encode((string) $bytes));
        }
        self::assertSame('77777777', Base32::encode("\xff\xff\xff\xff\xff"));
        self::assertSame('AAAAAAAA', Base32::encode("\0\0\0\0\0"));
    }

    public function testTheAddressAnAppReadsKeepsANameWithAnything(): void
    {
        $uri = Totp::uri(self::SECRET, 'Prosper202', 'a:b&c d (host:8080)');
        self::assertStringStartsWith('otpauth://totp/Prosper202:a%3Ab%26c%20d%20%28host%3A8080%29?', $uri);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        self::assertSame(['secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'issuer' => 'Prosper202', 'algorithm' => 'SHA1',
            'digits' => '6', 'period' => '30'], $query);
    }

    public function testRecoveryCodesReadBackHoweverTheyAreTyped(): void
    {
        $codes = RecoveryCodes::mint();
        self::assertCount(RecoveryCodes::COUNT, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^([A-Z2-7]{4}-){3}[A-Z2-7]{4}$/', $code);
            $read = RecoveryCodes::read($code);
            self::assertSame(str_replace('-', '', $code), $read);
            self::assertSame($read, RecoveryCodes::read(' ' . strtolower(str_replace('-', ' ', $code)) . "\n"));
        }
        foreach (['', '123456', 'ABCD-EFGH-IJKL-MNO', 'ABCD-EFGH-IJKL-MNOPQ', 'ABCD-EFGH-IJKL-MNO1', "ABCD\0FGHIJKLMNOP"] as $not) {
            self::assertNull(RecoveryCodes::read($not), $not);
        }
        self::assertNotSame(RecoveryCodes::hash(1, 'ABCDEFGHIJKLMNOP'), RecoveryCodes::hash(11, 'ABCDEFGHIJKLMNOP'));
    }

    /** What each proof signs in, for each step a user can need: nothing unlisted passes. */
    public function testAPasswordAloneCoversNoSecondStep(): void
    {
        $covers = [];
        foreach (SignInProof::cases() as $proof) {
            foreach (SecondStep::cases() as $step) {
                if ($proof->covers($step)) {
                    $covers[] = $proof->name . ' for ' . $step->name;
                }
            }
        }
        self::assertSame(['Password for None', 'PasswordAndCode for None', 'PasswordAndCode for Code',
            'RememberedBrowser for None', 'RememberedBrowser for Code'], $covers);
    }
}
