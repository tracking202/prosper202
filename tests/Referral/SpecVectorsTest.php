<?php

declare(strict_types=1);

namespace Tests\Referral;

use PHPUnit\Framework\TestCase;
use Prosper202\Referral\ClickCommitment;
use Prosper202\Referral\Envelope;
use Prosper202\Referral\InvalidDocument;
use Prosper202\Referral\KeyDocument;
use Prosper202\Referral\LedgerChain;
use Prosper202\Referral\MerchantStatement;
use Prosper202\Referral\ReferralHash;
use Prosper202\Referral\ReferralToken;
use Prosper202\Referral\Registration;
use Prosper202\Referral\Witness;

/** The vectors were computed by another implementation, in Python, from the spec's text. */
final class SpecVectorsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $v;

    protected function setUp(): void
    {
        $this->v = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/referral/spec-v1-vectors.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testIdsAreMadeFromTheKeys(): void
    {
        foreach ($this->v['key_ids'] as $name => $id) {
            self::assertSame($id, ReferralHash::keyId($this->public($name)), $name);
        }
        self::assertSame($this->v['referrer_id'], ReferralHash::referrerId($this->public('referrer_1')));
        $order = $this->v['order'];
        self::assertSame($order['hash'], ReferralHash::orderHash($order['merchant'], $order['number']));
    }

    public function testRecordsCommitmentsAndTheTokenAreTheSameBytes(): void
    {
        [$c, $s] = [$this->v['click'], $this->v['conversion']];
        $click = ClickCommitment::click(940418, 1, 1792570000, 7, 3, 0, '0.25', '40', false, false, (string) hex2bin($c['nonce']));
        self::assertSame([$c['record'], $c['commitment']], [$click->record, bin2hex($click->commitment)]);
        $sale = ClickCommitment::conversion(5012, 940418, 1, 1792573320, 7, '40', 'USD', true, 'postback', null, (string) hex2bin($s['nonce']));
        self::assertSame([$s['record'], $s['commitment']], [$sale->record, bin2hex($sale->commitment)]);
        self::assertSame($c['token'], ReferralToken::issue($this->v['referrer_id'], 940418, $click->commitment));
        self::assertLessThanOrEqual(ReferralToken::MAX_CHARS, strlen($c['token']));
        foreach ($this->v['refused']['tokens'] as $token) {
            self::assertNull(ReferralToken::parse($token), $token);
        }
    }

    public function testTheLedgerChains(): void
    {
        $entries = array_map(static fn (array $e): array => [
            'commitment' => (string) hex2bin($e['commitment']), 'entry_hash' => (string) hex2bin($e['entry_hash']),
        ] + $e, $this->v['ledger']);
        self::assertSame(['intact' => true, 'checked' => 2], array_intersect_key(LedgerChain::verify($entries), ['intact' => 1, 'checked' => 1]));
        $entries[0]['commitment'] ^= "\1" . str_repeat("\0", 31);
        self::assertFalse(LedgerChain::verify($entries)['intact']);
    }

    public function testATokenIsCheckedWithThePublishedKeysAlone(): void
    {
        $keys = KeyDocument::parse($this->v['referrer_keys']);
        $claim = json_decode((string) $keys->open($this->v['claim'], Envelope::CLAIM), true);
        $token = ReferralToken::parse($this->v['click']['token']);
        self::assertNotNull($token);
        self::assertSame([$keys->referrerId, 940418], [$token->referrerId, $claim['clicks'][0]['click']]);
        self::assertTrue($token->matches((string) hex2bin($claim['clicks'][0]['commitment'])));

        // The first key signed one before it was rotated out: good until it is revoked.
        self::assertNotNull($keys->open($this->v['claim_by_first_key'], Envelope::CLAIM));
        $revoked = KeyDocument::parse($this->v['referrer_keys_first_revoked']);
        self::assertNull($revoked->open($this->v['claim_by_first_key'], Envelope::CLAIM));
        self::assertNotNull($revoked->open($this->v['claim'], Envelope::CLAIM), 'its hand-over still holds');
    }

    public function testMerchantDocumentsVerifyAndTheChangedOnesDoNot(): void
    {
        $merchant = KeyDocument::parse($this->v['merchant_keys']);
        foreach (['ack' => Envelope::ACK, 'receipt' => Envelope::RECEIPT] as $name => $type) {
            $said = MerchantStatement::parse($type, (string) $merchant->open($this->v[$name], $type));
            self::assertSame($this->v['click']['token'], $said->token->text());
        }
        foreach (['receipt_with_a_changed_amount', 'ack_relabelled_as_a_receipt', 'receipt_signed_by_a_stranger'] as $name) {
            self::assertNull($merchant->open($this->v['refused'][$name], Envelope::RECEIPT), $name);
        }
        $payload = $merchant->open($this->v['refused']['receipt_naming_the_buyer'], Envelope::RECEIPT);
        self::assertNotNull($payload, 'signed properly, and refused for what it says');
        $this->expectException(InvalidDocument::class);
        $this->expectExceptionMessage('email is not a field');
        MerchantStatement::parse(Envelope::RECEIPT, $payload);
    }

    public function testTheWitnessDatesTheCheckpointAsItWasSent(): void
    {
        $text = $this->v['checkpoint_text'];
        $signed = json_decode((string) KeyDocument::parse($this->v['referrer_keys'])->open(json_decode($text, true), Envelope::CHECKPOINT), true);
        self::assertSame([2, $this->v['ledger'][1]['entry_hash']], [$signed['seq'], $signed['head']]);
        $key = base64_encode($this->public('witness'));
        self::assertSame(1792573401, Witness::dated($this->v['witness_statement'], $key, $text));
        self::assertNull(Witness::dated($this->v['witness_statement'], $key, $text . ' '));
    }

    public function testARegistrationHoldsForTheDomainTheNewestKeySigned(): void
    {
        $keys = KeyDocument::parse($this->v['referrer_keys']);
        $at = 1792630000;
        self::assertSame(base64_decode($this->v['registration']['payload'], true), Registration::payload($keys->referrerId, 'track.example', $at));
        $said = Registration::parse($this->v['registration'], $at + Registration::MAX_AGE);
        self::assertSame([$keys->referrerId, 'track.example', $at], [$said->referrerId, $said->domain, $said->at]);
        self::assertTrue($said->isSignedBy($keys));
        self::assertTrue($said->isSignedBy(KeyDocument::parse($this->v['referrer_keys_first_revoked'])));
        self::assertFalse($said->isSignedBy(KeyDocument::parse($this->v['merchant_keys'])));
        foreach (['registration_for_another_domain', 'registration_by_a_replaced_key'] as $name) {
            self::assertFalse(Registration::parse($this->v['refused'][$name], $at)->isSignedBy($keys), $name);
        }
        $defaced = $this->v['referrer_keys'];
        $defaced['keys'][1]['revoked'] = true;
        self::assertFalse($said->isSignedBy(KeyDocument::parse($defaced)));
    }

    public function testWhatIsNotARegistrationIsRefusedNamingTheField(): void
    {
        $at = 1792630000;
        $good = ['v' => 1, 'referrer' => $this->v['referrer_id'], 'domain' => 'track.example', 'at' => $at];
        $cases = [
            ['v', ['v' => '1']], ['referrer', ['referrer' => 'ABCDEF012345']], ['referrer', ['referrer' => null]],
            ['domain', ['domain' => 'Track.example']], ['domain', ['domain' => '127.0.0.1']], ['domain', ['domain' => ['track.example']]],
            ['at', ['at' => (string) $at]], ['at', ['at' => $at - Registration::MAX_AGE - 1]], ['at', ['at' => $at + Registration::MAX_AGE + 1]],
            ['note', ['note' => 1]],
        ];
        foreach ($cases as [$field, $change]) {
            $payload = base64_encode((string) json_encode($change + $good));
            self::assertSame($field, self::refusedField(['payload' => $payload] + $this->v['registration'], $at), (string) json_encode($change));
        }
        self::assertSame('v', self::refusedField(['payload' => base64_encode('"text"')] + $this->v['registration'], $at));
        foreach ([null, ['domain' => 'track.example'], $this->v['claim'], ['more' => 1] + $this->v['registration']] as $envelope) {
            self::assertSame('payloadType', self::refusedField($envelope, $at));
        }
    }

    private static function refusedField(mixed $envelope, int $now): ?string
    {
        try {
            Registration::parse($envelope, $now);
        } catch (InvalidDocument $e) {
            return $e->field;
        }

        return null;
    }

    private function public(string $name): string
    {
        return sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair((string) hex2bin($this->v['seeds'][$name])));
    }
}
