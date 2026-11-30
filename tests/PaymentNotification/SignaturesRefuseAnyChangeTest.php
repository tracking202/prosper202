<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\Identity\CustomerId;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\JVZoo\JVZooSignature;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartAdapter;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartSignature;
use Prosper202\PaymentNotification\ProviderAdapter;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaAdapter;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaSignature;
use Prosper202\Webhooks\StandardWebhook;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Every signature this install checks, and the one it sends: what the
 * holder of the secret signed verifies, and the same request with any one
 * character of a signed value or of the signature replaced does not. A
 * signature that is absent or empty is refused by name, never compared.
 *
 * A search over generated requests, not a proof: JVZoo's cverify is 32
 * bits and Zaxaa's an MD5, so a change that keeps the signature exists and
 * is only improbable. What a signature does NOT cover (a value moved to
 * another field's name, PayKickstart's dropped "0", ClickBank's ciphertext)
 * is in documentation/invariants/ltv.md, with the scripts in tests/proofs/ltv.
 */
final class SignaturesRefuseAnyChangeTest extends TestCase
{
    private const WORD = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz123456789';
    private const ACCOUNT = 3;

    private static function word(Randomizer $r, int $min = 1, int $max = 12): string
    {
        $length = $r->getInt($min, $max);

        return $length === 0 ? '' : $r->getBytesFromString(self::WORD, $length);
    }

    /** $text with one character replaced by another of WORD (one appended to an empty text). */
    private static function changed(Randomizer $r, string $text): string
    {
        if ($text === '') {
            return self::word($r, 1, 1);
        }
        $at = $r->getInt(0, strlen($text) - 1);
        do {
            $with = self::word($r, 1, 1);
        } while ($with === $text[$at] || strtoupper($with) === strtoupper($text[$at]));
        $text[$at] = $with;

        return $text;
    }

    /** @param array<array-key, mixed> $fields */
    private static function form(array $fields): InboundRequest
    {
        return new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9');
    }

    private static function verifies(ProviderAdapter $adapter, InboundRequest $request, string $secret): bool
    {
        try {
            return $adapter->verify($request, [self::ACCOUNT => [$secret]])?->verifies(self::ACCOUNT) === true;
        } catch (Refusal) {
            return false;
        }
    }

    /**
     * A provider's signed form, by name.
     *
     * @return array<string, array{0: callable(Randomizer): array{array<string, mixed>, string},
     *                             1: callable(): ProviderAdapter, 2: string, 3: list<string>}>
     *         fields and secret; the adapter; the signature's field; the fields the signature covers
     */
    private static function forms(): array
    {
        return [
            'JVZoo' => [
                static function (Randomizer $r): array {
                    $fields = [];
                    foreach (JVZooAdapter::FIELDS as $name) {
                        if ($name !== 'cverify') {
                            $fields[$name] = $r->getInt(0, 5) === 0 ? '' : self::word($r);
                        }
                    }
                    $secret = self::word($r, 8, 24);
                    $fields['cverify'] = JVZooSignature::sign((string) JVZooSignature::message($fields), $secret);

                    return [$fields, $secret];
                },
                static fn (): ProviderAdapter => new JVZooAdapter(JVZooRole::AFFILIATE),
                'cverify',
                array_values(array_diff(JVZooAdapter::FIELDS, ['cverify'])),
            ],
            'PayKickstart' => [
                static function (Randomizer $r): array {
                    $fields = [];
                    foreach (['amount', 'buyer_email', 'custom_subid', 'event', 'mode', 'transaction_id', 'transaction_time'] as $name) {
                        $fields[$name] = self::word($r);
                    }
                    $secret = self::word($r, 8, 24);
                    $fields['hash'] = PayKickstartSignature::sign(PayKickstartSignature::message($fields), $secret);

                    return [$fields, $secret];
                },
                static fn (): ProviderAdapter => new PayKickstartAdapter(),
                'hash',
                ['amount', 'buyer_email', 'custom_subid', 'event', 'mode', 'transaction_id', 'transaction_time'],
            ],
            'Zaxaa' => [
                static function (Randomizer $r): array {
                    $fields = ['seller_id' => self::word($r), 'trans_receipt' => self::word($r), 'trans_amount' => self::word($r)];
                    $secret = self::word($r, 8, 24);
                    $fields['hash_key'] = ZaxaaSignature::sign($fields['seller_id'], $fields['trans_receipt'], $fields['trans_amount'], $secret);

                    return [$fields, $secret];
                },
                static fn (): ProviderAdapter => new ZaxaaAdapter(),
                'hash_key',
                ['seller_id', 'trans_receipt', 'trans_amount'],
            ],
        ];
    }

    public function testASignedFormVerifiesAndAnyChangedCharacterDoesNot(): void
    {
        foreach (self::forms() as $provider => [$signed, $adapter, $signatureField, $covered]) {
            Property::forAll(
                $provider . ': what the secret signed verifies; one changed character does not',
                static function (Randomizer $r) use ($signed, $signatureField, $covered): array {
                    [$fields, $secret] = $signed($r);
                    $field = $r->getInt(0, 3) === 0 ? $signatureField : $covered[$r->getInt(0, count($covered) - 1)];
                    $forged = $fields;
                    $forged[$field] = self::changed($r, (string) $fields[$field]);

                    return [$fields, $secret, $forged, self::changed($r, $secret)];
                },
                static function (array $case) use ($adapter, $provider): void {
                    [$fields, $secret, $forged, $otherSecret] = $case;
                    self::assertTrue(self::verifies($adapter(), self::form($fields), $secret), $provider . ' verifies its own');
                    self::assertFalse(self::verifies($adapter(), self::form($forged), $secret), 'one changed character');
                    self::assertFalse(self::verifies($adapter(), self::form($fields), $otherSecret), 'another secret');
                },
                300
            );
        }
    }

    public function testAShopifyBodyVerifiesAndAnyChangedByteDoesNot(): void
    {
        Property::forAll(
            'Shopify: the signed body verifies; a changed byte of the body or character of the signature does not',
            static function (Randomizer $r): array {
                $body = $r->getBytes($r->getInt(1, 200));
                $secret = self::word($r, 16, 40);
                $signature = ShopifyAdapter::sign($body, $secret);
                $at = $r->getInt(0, strlen($body) - 1);
                $other = $body;
                $other[$at] = chr((ord($body[$at]) + $r->getInt(1, 255)) % 256);

                return [$body, $secret, $signature, $other, self::changed($r, $signature)];
            },
            static function (array $case): void {
                [$body, $secret, $signature, $otherBody, $otherSignature] = $case;
                $request = static fn (string $b, string $s): InboundRequest => new InboundRequest(
                    'POST', 'application/json', [], '', '', '', $b, ['x-shopify-hmac-sha256' => $s]
                );
                self::assertTrue(self::verifies(new ShopifyAdapter(), $request($body, $signature), $secret));
                self::assertFalse(self::verifies(new ShopifyAdapter(), $request($otherBody, $signature), $secret));
                self::assertFalse(self::verifies(new ShopifyAdapter(), $request($body, $otherSignature), $secret));
                self::assertFalse(self::verifies(new ShopifyAdapter(), $request($body, $signature), self::changed(new Randomizer(), $secret)));
            },
            300
        );
    }

    /** No signature, or an empty one, is refused as unverified for every secret, the empty one included. */
    public function testAnAbsentOrEmptySignatureIsRefusedByName(): void
    {
        $cases = [];
        foreach (self::forms() as $provider => [$signed, $adapter, $signatureField]) {
            [$fields] = $signed(new Randomizer());
            foreach ([['' ], [null]] as [$signature]) {
                foreach (['', 'a-stored-secret'] as $secret) {
                    $sent = $fields;
                    unset($sent[$signatureField]);
                    if ($signature !== null) {
                        $sent[$signatureField] = $signature;
                    }
                    $cases[] = [$provider, $adapter(), self::form($sent), $secret];
                }
            }
        }
        foreach ([[], ['x-shopify-hmac-sha256' => ''], ['x-shopify-hmac-sha256' => "  \n"]] as $headers) {
            foreach (['', 'a-stored-secret-0123'] as $secret) {
                $cases[] = ['Shopify', new ShopifyAdapter(), new InboundRequest('POST', 'application/json', [], '', '', '', '{}', $headers), $secret];
            }
        }
        $checked = Property::exhaust(
            'an absent or empty signature is refused as unverified',
            $cases,
            static function (array $case): void {
                [$provider, $adapter, $request, $secret] = $case;
                try {
                    $verification = $adapter->verify($request, [self::ACCOUNT => [$secret]]);
                } catch (Refusal $refusal) {
                    self::assertSame(OutcomeKind::UNVERIFIED, $refusal->outcome->kind, $provider);
                    self::assertStringContainsString('cannot be verified', $refusal->getMessage());

                    return;
                }
                self::fail($provider . ' compared an empty signature and answered ' . var_export($verification?->accounts(), true));
            }
        );
        self::assertSame(3 * 4 + 6, $checked);
    }

    /** In the receivers, a signature this server computes is only ever the first argument of hash_equals(). */
    public function testAComputedSignatureIsComparedOnlyInConstantTime(): void
    {
        $root = dirname(__DIR__, 2) . '/202-config/PaymentNotification';
        $compared = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                \PhpToken::tokenize((string) file_get_contents($file->getPathname())),
                static fn (\PhpToken $t): bool => !$t->isIgnorable()
            ));
            foreach ($tokens as $i => $token) {
                $isCall = $token->is(T_STRING) && in_array($token->text, ['sign', 'removalToken'], true)
                    && ($tokens[$i + 1]->text ?? '') === '(' && ($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON);
                if (!$isCall) {
                    continue;
                }
                // Back over "Name::" to what the call is an argument of.
                self::assertTrue(
                    ($tokens[$i - 3] ?? null)?->text === '(' && ($tokens[$i - 4] ?? null)?->text === 'hash_equals',
                    $file->getFilename() . ':' . $token->line . ' computes a signature that is not hash_equals()\'s first argument'
                );
                $compared++;
            }
        }
        // JVZoo, PayKickstart, Zaxaa and Shopify notifications, and PayKickstart's key-removal token.
        self::assertSame(5, $compared);
    }

    /** What this install sends: the Standard Webhooks signature a receiver's library checks. */
    public function testAnOutboundWebhookVerifiesAndAnyChangeDoesNot(): void
    {
        Property::forAll(
            'webhook-signature verifies for its id, time and body under its secret, and for nothing else',
            static function (Randomizer $r): array {
                $secret = $r->getInt(0, 1) === 0 ? StandardWebhook::newSecret() : self::word($r, 8, 40);
                $id = 'msg_' . bin2hex($r->getBytes(16));
                $time = $r->getInt(1, 2000000000);
                $body = (string) json_encode(['id' => $id, 'data' => self::word($r, 0, 60)]);
                $at = $r->getInt(0, strlen($body) - 1);
                $otherBody = $body;
                $otherBody[$at] = chr((ord($body[$at]) + $r->getInt(1, 255)) % 256);

                return [$secret, $id, $time, $body, $otherBody, self::changed($r, $id), $r->getInt(1, 300)];
            },
            static function (array $case): void {
                [$secret, $id, $time, $body, $otherBody, $otherId, $skew] = $case;
                $headers = StandardWebhook::headers([$secret], $id, $time, $body);
                self::assertSame('webhook-id: ' . $id, $headers[0]);
                self::assertSame('webhook-timestamp: ' . $time, $headers[1]);
                $signature = substr($headers[2], strlen('webhook-signature: '));
                $verify = static fn (string $i, int $t, string $s, string $b, ?string $k = null): bool
                    => StandardWebhook::verify($k ?? $secret, $i, (string) $t, $s, $b, $time);
                self::assertTrue($verify($id, $time, $signature, $body));
                self::assertFalse($verify($id, $time, $signature, $otherBody), 'another body');
                self::assertFalse($verify($otherId, $time, $signature, $body), 'another id');
                self::assertFalse($verify($id, $time + $skew, $signature, $body), 'another time');
                self::assertFalse($verify($id, $time, 'v1,' . self::changed(new Randomizer(), substr($signature, 3)), $body));
                self::assertFalse($verify($id, $time, '', $body), 'no signature');
                // The receiver's library derives the same key from the secret's library form.
                self::assertSame(StandardWebhook::keyFor($secret), StandardWebhook::keyFor(StandardWebhook::libraryForm($secret)));
            },
            300
        );
    }

    /**
     * What is signed is "id.timestamp.body": the id holds no "." and the time
     * is digits, so the first two dots end them and two different messages
     * never share it. Every triple from a small domain, the adversarial ones
     * included (a body that starts like a time, an id like a body).
     */
    public function testWhatAnOutboundWebhookSignsNamesOneMessage(): void
    {
        $ids = ['msg_1', 'msg_12', 'msg_1_2'];
        $times = [1, 12, 2];
        $bodies = ['', '2', '.2', '2.', '1.2.', 'msg_1.1.', '{}'];
        $seen = [];
        foreach ($ids as $id) {
            foreach ($times as $time) {
                foreach ($bodies as $body) {
                    $seen[StandardWebhook::sign('k', $id, $time, $body)][] = [$id, $time, $body];
                }
            }
        }
        self::assertCount(count($ids) * count($times) * count($bodies), $seen, 'two messages shared a signature');
        foreach (['msg.1', 'msg 1', '', "msg\n"] as $id) {
            try {
                StandardWebhook::headers(['k'], $id, 1, '{}');
                self::fail('an id that could move the first dot was sent: ' . var_export($id, true));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('message id', $e->getMessage());
            }
        }
    }

    /** A customer id's signature (cust_sig) covers the type with the value: one signed as one type is not another's. */
    public function testACustomerIdSignatureIsOfItsTypeAndValue(): void
    {
        $key = str_repeat('ab', 32);
        $types = ['custom', 'merchant_id', 'esp_id', 'subid'];
        $values = ['a', 'a:b', 'custom:a', 'merchant_id:a', 'A', ':'];
        $canonicals = [];
        foreach ($types as $type) {
            foreach ($values as $value) {
                $canonical = CustomerId::canonical($value, $type);
                self::assertNotNull($canonical);
                $canonicals[$canonical][] = [$type, $value];
            }
        }
        self::assertCount(count($types) * count($values), $canonicals, 'two ids share a canonical form');
        foreach (array_keys($canonicals) as $signedFor) {
            $signature = CustomerId::sign($key, $signedFor);
            foreach (array_keys($canonicals) as $presented) {
                self::assertSame($signedFor === $presented, CustomerId::verify($key, $presented, $signature));
            }
            self::assertFalse(CustomerId::verify($key, $signedFor, ''));
            self::assertFalse(CustomerId::verify($key, '', $signature));
        }
    }
}
