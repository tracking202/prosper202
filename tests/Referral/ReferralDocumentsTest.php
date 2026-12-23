<?php

declare(strict_types=1);

namespace Tests\Referral;

use PHPUnit\Framework\TestCase;
use Prosper202\Referral\ClickCommitment;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\InvalidDocument;
use Prosper202\Referral\KeyDocument;
use Prosper202\Referral\LedgerChain;
use Prosper202\Referral\MerchantDomain;
use Prosper202\Referral\MerchantStatement;
use Prosper202\Referral\ReferralHash;

final class ReferralDocumentsTest extends TestCase
{
    private const TOKEN = '3f9a0c51d2e7-940418-8b1f6a02c94de57';

    public function testAnUntouchedChainVerifiesToItsHead(): void
    {
        $entries = self::chain(5);
        $read = LedgerChain::verify($entries);
        self::assertTrue($read['intact']);
        self::assertSame([5, 5], [$read['checked'], $read['seq']]);
        self::assertSame($entries[4]['entry_hash'], $read['head']);
    }

    /** @dataProvider tampers */
    public function testEachWayToRewriteTheChainIsFoundAtTheEntry(\Closure $tamper, int $lastGood, string $says): void
    {
        $before = self::chain(5);
        $after = $tamper($before);
        self::assertNotEquals($before, $after, 'the tamper landed');
        $read = LedgerChain::verify($after);
        self::assertFalse($read['intact']);
        self::assertSame($lastGood, $read['seq']);
        self::assertStringContainsString($says, (string) $read['problem']);
    }

    /** @return iterable<string, array{\Closure, int, string}> */
    public static function tampers(): iterable
    {
        yield 'a commitment replaced' => [static function (array $e): array {
            $e[2]['commitment'] = ClickCommitment::of('{"doctored":1}')->commitment;
            return $e;
        }, 2, 'entry 3 was changed'];
        yield 'a time moved' => [static function (array $e): array {
            $e[1]['sealed_at']--;
            return $e;
        }, 1, 'entry 2 was changed'];
        yield 'a kind changed' => [static function (array $e): array {
            $e[1]['kind'] = LedgerChain::CONVERSION;
            return $e;
        }, 1, 'entry 2 was changed'];
        yield 'an entry removed' => [static function (array $e): array {
            array_splice($e, 2, 1);
            return $e;
        }, 2, 'entry 3 is missing'];
        yield 'an entry removed and the rest renumbered' => [static function (array $e): array {
            array_splice($e, 2, 1);
            $e[2]['seq'] = 3;
            $e[3]['seq'] = 4;
            return $e;
        }, 2, 'entry 3 was changed'];
        yield 'an entry rewritten with a hash that fits it' => [static function (array $e): array {
            $e[2]['commitment'] = ClickCommitment::of('{"doctored":1}')->commitment;
            $e[2]['entry_hash'] = LedgerChain::entryHash(3, $e[2]['kind'], $e[2]['sealed_at'], $e[2]['commitment'], $e[1]['entry_hash']);
            return $e;
        }, 3, 'entry 4 was changed'];
    }

    /**
     * What the chain alone cannot see: the end cut off, or everything after a
     * point rebuilt. The signed checkpoint's head is what tells.
     */
    public function testARebuiltOrShortenedChainEndsAtAnotherHead(): void
    {
        $entries = self::chain(5);
        $signedHead = LedgerChain::verify($entries)['head'];
        self::assertNotSame($signedHead, LedgerChain::verify(array_slice($entries, 0, 4))['head']);
        self::assertNotSame($signedHead, LedgerChain::verify(self::chain(5))['head']);
    }

    public function testARotatedKeyIsTrustedThroughItsHandover(): void
    {
        [$document, $pairs] = self::keyDocument();
        $keys = KeyDocument::parse($document);
        self::assertSame(ReferralHash::referrerId(sodium_crypto_sign_publickey($pairs[0])), $keys->referrerId);
        foreach ($pairs as $pair) {
            $signed = Envelope::sign(Envelope::CLAIM, '{}', sodium_crypto_sign_secretkey($pair));
            self::assertSame('{}', $keys->open($signed, Envelope::CLAIM));
        }
        $stranger = Envelope::sign(Envelope::CLAIM, '{}', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        self::assertNull($keys->open($stranger, Envelope::CLAIM));
    }

    public function testAKeyItsPredecessorDidNotSignIsRefused(): void
    {
        [$document] = self::keyDocument();
        $stranger = sodium_crypto_sign_keypair();
        $public = (string) base64_decode($document['keys'][1]['public'], true);
        $document['keys'][1]['handover'] = Envelope::sign(
            Envelope::HANDOVER,
            KeyDocument::handoverPayload($public, $document['keys'][1]['from']),
            sodium_crypto_sign_secretkey($stranger)
        );
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('keys[1].handover is not signed by the key before it');
        KeyDocument::parse($document);
    }

    public function testARevokedKeyVouchesForNothing(): void
    {
        [$document, $pairs] = self::keyDocument();
        $signed = Envelope::sign(Envelope::CLAIM, '{}', sodium_crypto_sign_secretkey($pairs[0]));
        self::assertNotNull(KeyDocument::parse($document)->open($signed, Envelope::CLAIM));
        $document['keys'][0]['revoked'] = true;
        self::assertNull(KeyDocument::parse($document)->open($signed, Envelope::CLAIM));

        $document['keys'][0]['revoked'] = 'yes';
        $this->expectExceptionMessage('keys[0].revoked must be true or false');
        KeyDocument::parse($document);
    }

    public function testADocumentCannotClaimAnotherPartysReferrerId(): void
    {
        [$document] = self::keyDocument();
        $document['referrer'] = '000000000000';
        $this->expectExceptionMessage('referrer is not the id of its first key');
        KeyDocument::parse($document);
    }

    public function testAReceiptReads(): void
    {
        $read = MerchantStatement::parse(Envelope::RECEIPT, self::json(self::receipt()));
        self::assertSame(['shop.example', 940418, '120.00', 'USD', 'last-link', 1792573320], [
            $read->merchant, $read->token->clickId, $read->amount, $read->currency, $read->rule, $read->at,
        ]);
    }

    public function testAnAcknowledgementReads(): void
    {
        $ack = ['v' => 1, 'merchant' => 'shop.example', 'token' => self::TOKEN, 'seen_at' => 1792570003];
        $read = MerchantStatement::parse(Envelope::ACK, self::json($ack));
        self::assertSame([940418, 1792570003, null], [$read->token->clickId, $read->at, $read->orderHash]);
    }

    /**
     * @dataProvider refusedReceipts
     * @param array<string, mixed> $change
     */
    public function testAReceiptThatIsNotOneIsRefusedByField(array $change, string $field): void
    {
        try {
            MerchantStatement::parse(Envelope::RECEIPT, self::json(array_replace(self::receipt(), $change)));
            self::fail('The receipt was read');
        } catch (InvalidDocument $e) {
            self::assertSame($field, $e->field);
        }
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedReceipts(): array
    {
        return [
            'buyer data' => [['email' => 'buyer@example.com'], 'email'],
            'buyer data further in' => [['touches' => [['token' => self::TOKEN, 'at' => 1, 'ip' => '192.0.2.1']]], 'touches[0].ip'],
            'a plain order number' => [['order' => '1001'], 'order'],
            'a number for an amount' => [['amount' => 120.0], 'amount'],
            'a negative amount' => [['amount' => '-5.00'], 'amount'],
            'a lower-case currency' => [['currency' => 'usd'], 'currency'],
            'a bare click id' => [['credited' => ['token' => '940418', 'rule' => 'last-link']], 'credited.token'],
            'no rule' => [['credited' => ['token' => self::TOKEN]], 'credited.rule'],
            'a time as text' => [['completed_at' => '1792573320'], 'completed_at'],
            'an address for a merchant' => [['merchant' => '127.0.0.1'], 'merchant'],
            'a URL for a merchant' => [['merchant' => 'https://shop.example'], 'merchant'],
            'a touch naming both' => [['touches' => [['token' => self::TOKEN, 'agent' => 'a', 'at' => 1]]], 'touches[0]'],
        ];
    }

    public function testKeysAreLookedForOnlyOnADomainName(): void
    {
        self::assertSame('https://shop.example/.well-known/referral-keys/', MerchantDomain::keysUrl('shop.example'));
        foreach (['localhost', '10.0.0.1', '[::1]', 'shop.example:8080', 'user@shop.example', 'shop.example/x', 'Shop.example', "shop.example\n"] as $no) {
            self::assertFalse(MerchantDomain::isOne($no), $no);
        }
    }

    /** @return list<array{seq: int, kind: string, sealed_at: int, commitment: string, entry_hash: string}> */
    private static function chain(int $length): array
    {
        $entries = [];
        $previous = LedgerChain::GENESIS;
        for ($seq = 1; $seq <= $length; $seq++) {
            $commitment = ClickCommitment::of('{"click":' . $seq . '}')->commitment;
            $previous = LedgerChain::entryHash($seq, LedgerChain::CLICK, 1792570000 + $seq, $commitment, $previous);
            $entries[] = [
                'seq' => $seq, 'kind' => LedgerChain::CLICK, 'sealed_at' => 1792570000 + $seq,
                'commitment' => $commitment, 'entry_hash' => $previous,
            ];
        }

        return $entries;
    }

    /** @return array{0: array<string, mixed>, 1: list<non-empty-string>} */
    private static function keyDocument(): array
    {
        $pairs = [sodium_crypto_sign_keypair(), sodium_crypto_sign_keypair()];
        $keys = [];
        foreach ($pairs as $i => $pair) {
            $public = sodium_crypto_sign_publickey($pair);
            $from = 1792000000 + $i;
            $keys[] = [
                'id' => ReferralHash::keyId($public),
                'alg' => 'Ed25519',
                'public' => base64_encode($public),
                'from' => $from,
                'until' => null,
                'handover' => $i === 0 ? null : Envelope::sign(
                    Envelope::HANDOVER,
                    KeyDocument::handoverPayload($public, $from),
                    sodium_crypto_sign_secretkey($pairs[$i - 1])
                ),
            ];
        }

        return [['v' => 1, 'keys' => $keys], $pairs];
    }

    /** @return array<string, mixed> */
    private static function receipt(): array
    {
        return [
            'v' => 1,
            'merchant' => 'shop.example',
            'order' => ReferralHash::orderHash('shop.example', '1001'),
            'amount' => '120.00',
            'currency' => 'USD',
            'completed_at' => 1792573320,
            'credited' => ['token' => self::TOKEN, 'rule' => 'last-link'],
            'touches' => [['token' => self::TOKEN, 'at' => 1792570003], ['agent' => 'example-agent', 'at' => 1792570100]],
            'agent' => ['declared' => 'example-agent', 'verdict' => 'human-directed-agent'],
            'network_click_id' => null,
        ];
    }

    /** @param array<string, mixed> $document */
    private static function json(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
