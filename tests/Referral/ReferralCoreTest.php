<?php

declare(strict_types=1);

namespace Tests\Referral;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\PurLinkSubid;
use Prosper202\PaymentNotification\Shopify\ThemeSnippet;
use Prosper202\Referral\ClickCommitment;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\ReferralHash;
use Prosper202\Referral\ReferralToken;

final class ReferralCoreTest extends TestCase
{
    private const REFERRER = '3f9a0c51d2e7';

    public function testFieldsThatJoinToTheSameTextHashApart(): void
    {
        self::assertNotSame(ReferralHash::of('l', 'ab', 'c'), ReferralHash::of('l', 'a', 'bc'));
        self::assertNotSame(ReferralHash::of('l', 'a'), ReferralHash::of('l', 'a', ''));
        self::assertNotSame(ReferralHash::of('la', 'b'), ReferralHash::of('l', 'ab'));
    }

    public function testTheHashIsTheOneTheSpecDescribes(): void
    {
        $input = "\0\0\0\x0dp202.order.v1" . "\0\0\0\x0cshop.example" . "\0\0\0\x041001";
        self::assertSame(hash('sha256', $input), ReferralHash::orderHash('shop.example', '1001'));
    }

    public function testTheLongestTokenIsFortySafeCharacters(): void
    {
        $token = ReferralToken::issue(self::REFERRER, 99_999_999_999, str_repeat("\xab", 32));
        self::assertNotNull($token);
        self::assertSame(ReferralToken::MAX_CHARS, strlen($token));
        self::assertSame($token, rawurlencode($token));
    }

    public function testAClickIdTooLongForATokenGetsNone(): void
    {
        self::assertNull(ReferralToken::issue(self::REFERRER, 100_000_000_000, str_repeat("\0", 32)));
    }

    public function testATokenReadsBackAndSurvivesAFieldThatFoldsCase(): void
    {
        $commitment = str_repeat("\xab", 32);
        $token = (string) ReferralToken::issue(self::REFERRER, 940418, $commitment);
        foreach ([$token, strtoupper($token)] as $returned) {
            $read = ReferralToken::parse($returned);
            self::assertNotNull($read);
            self::assertSame([self::REFERRER, 940418], [$read->referrerId, $read->clickId]);
            self::assertTrue($read->matches($commitment));
            self::assertFalse($read->matches(str_repeat("\xac", 32)));
        }
    }

    /** @dataProvider notTokens */
    public function testAnyOtherShapeIsNotAToken(mixed $value): void
    {
        self::assertNull(ReferralToken::parse($value));
    }

    /** @return array<string, array{mixed}> */
    public static function notTokens(): array
    {
        return [
            'bare click id' => ['940418'],
            'int' => [940418],
            'cut short' => ['3f9a0c51d2e7-940418-8b1f6a02c94de5'],
            'one too long' => ['3f9a0c51d2e7-940418-8b1f6a02c94de570'],
            'zero click' => ['3f9a0c51d2e7-0-8b1f6a02c94de57'],
            'leading zero' => ['3f9a0c51d2e7-0940418-8b1f6a02c94de57'],
            'trailing newline' => ["3f9a0c51d2e7-940418-8b1f6a02c94de57\n"],
            'signed PurLink SubID' => ['940418-7-0123456789ab'],
            'list' => [['3f9a0c51d2e7-940418-8b1f6a02c94de57']],
        ];
    }

    public function testATokenIsNeitherABareIdNorAPurLinkSubid(): void
    {
        $token = (string) ReferralToken::issue('123456789012', 940418, str_repeat("\x12", 32));
        self::assertNull(ClickId::parse($token));
        self::assertNull(PurLinkSubid::parse($token));
        self::assertNull(PurLinkSubid::legacy($token));
    }

    public function testTheShopifySnippetAlreadyOnStoresKeepsAToken(): void
    {
        self::assertSame(1, preg_match('#!/(\^\[0-9a-f-\]\{1,64\}\$)/\.test#', ThemeSnippet::html(), $m));
        $token = (string) ReferralToken::issue(self::REFERRER, 99_999_999_999, str_repeat("\xff", 32));
        self::assertSame(1, preg_match('/' . $m[1] . '/D', $token));
    }

    public function testAChangedRecordNoLongerOpensItsCommitment(): void
    {
        $made = ClickCommitment::click(940418, 1, 1792570000, 7, 3, 0, '0.25', '40', false, false);
        self::assertTrue(ClickCommitment::opens($made->record, $made->nonce, $made->commitment));
        $doctored = str_replace('"cost":"0.25000"', '"cost":"0.05000"', $made->record);
        self::assertNotSame($made->record, $doctored);
        self::assertFalse(ClickCommitment::opens($doctored, $made->nonce, $made->commitment));
    }

    public function testTwoCommitmentsToOneRecordDiffer(): void
    {
        self::assertNotSame(ClickCommitment::of('{}')->commitment, ClickCommitment::of('{}')->commitment);
    }

    public function testAnAmountThatIsNotOneIsRefusedByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cost "1e3"');
        ClickCommitment::click(1, 1, 1, 1, 1, 0, '1e3', '0', false, false);
    }

    public function testAnEnvelopeOpensOnlyUnderItsKeyAndType(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $envelope = Envelope::sign(Envelope::ACK, '{"v":1}', sodium_crypto_sign_secretkey($pair));

        self::assertSame('{"v":1}', Envelope::open($envelope, Envelope::ACK, $public));
        self::assertNull(Envelope::open($envelope, Envelope::RECEIPT, $public), 'another type');
        $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        self::assertNull(Envelope::open($envelope, Envelope::ACK, $other), 'another key');

        $changed = $envelope;
        $changed['payload'] = base64_encode('{"v":2}');
        self::assertNull(Envelope::open($changed, Envelope::ACK, $public), 'a changed payload');

        $retyped = $envelope;
        $retyped['payloadType'] = Envelope::RECEIPT;
        self::assertNull(Envelope::open($retyped, Envelope::RECEIPT, $public), 'an acknowledgement replayed as a receipt');
    }

    public function testAnEnvelopeWithASecondSignatureIsMalformed(): void
    {
        $envelope = Envelope::sign(Envelope::ACK, '{}', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        self::assertNotNull(Envelope::claims($envelope));
        $envelope['signatures'][] = $envelope['signatures'][0];
        self::assertNull(Envelope::claims($envelope));
    }
}
