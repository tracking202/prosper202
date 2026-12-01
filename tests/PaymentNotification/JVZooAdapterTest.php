<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\JVZoo\JVZooSignature;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\Refusal;

/**
 * How JVZooAdapter verifies a JVZIPN and reads it, for each role. The
 * database half (the stored keys, what a notification records) is
 * JVZooIpnIntegrationTest's.
 */
final class JVZooAdapterTest extends TestCase
{
    private const KEY_A = 'account-three-JVZIPN-1';
    private const KEY_OTHER = 'account-seven-JVZIPN-1';

    private const AMOUNT_RULE = '; an amount is an exact decimal such as 47.00, not negative, at most 999999.99999.';

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function signed(array $fields, string $key): array
    {
        return $fields + ['cverify' => JVZooSignature::sign((string) JVZooSignature::message($fields), $key)];
    }

    /**
     * Every field JVZIPN v1 posts, as an affiliate's sale on click 42.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function sale(array $overrides = []): array
    {
        return $overrides + [
            'caffitid' => '42', 'ccustcc' => 'US', 'ccustemail' => 'buyer@example.com', 'ccustname' => 'Joe Buyer',
            'ccuststate' => 'CA', 'cproditem' => '414851', 'cprodtitle' => 'Test Product', 'cprodtype' => 'STANDARD',
            'ctransaction' => 'SALE', 'ctransaffiliate' => '17', 'ctransamount' => '47.00',
            'ctranspaymentmethod' => 'PYPL', 'ctransreceipt' => '5CA16795AA047184W', 'ctranstime' => '1700000000',
            'ctransvendor' => '873381', 'cupsellreceipt' => '', 'cvendthru' => '',
        ];
    }

    /** @param array<array-key, mixed> $fields */
    private static function request(array $fields, string $type = 'application/x-www-form-urlencoded'): InboundRequest
    {
        return new InboundRequest('POST', $type, $fields, '203.0.113.9', '203.0.113.9', 'JVZoo');
    }

    /** @param array<string, mixed> $overrides */
    private static function parsed(array $overrides, ?JVZooRole $role = JVZooRole::AFFILIATE): Notification
    {
        return (new JVZooAdapter($role))->parse(self::request(self::sale($overrides)));
    }

    private static function refusal(callable $call): Refusal
    {
        try {
            $call();
        } catch (Refusal $refusal) {
            return $refusal;
        }
        self::fail('no refusal');
    }

    /**
     * @param array<int, list<string>> $secrets
     * @return array<int, int>|null
     */
    private static function verified(array $fields, array $secrets): ?array
    {
        return (new JVZooAdapter(JVZooRole::AFFILIATE))->verify(self::request($fields), $secrets)?->secretByAccount;
    }

    public function testTheAccountIsTheOneWhoseKeyVerifies(): void
    {
        $secrets = [3 => [self::KEY_A], 7 => [self::KEY_OTHER]];

        self::assertSame([3 => 0], self::verified(self::signed(self::sale(), self::KEY_A), $secrets));
        self::assertSame([7 => 0], self::verified(self::signed(self::sale(), self::KEY_OTHER), $secrets));
        // Two accounts holding one JVZoo account's key: both, and the click decides.
        $shared = [3 => [self::KEY_A], 7 => [self::KEY_A]];
        self::assertSame([3 => 0, 7 => 0], self::verified(self::signed(self::sale(), self::KEY_A), $shared));
    }

    public function testNothingVerifiesAChangedValueAnotherKeyOrALooseCverify(): void
    {
        $secrets = [3 => [self::KEY_A]];
        $signed = self::signed(self::sale(), self::KEY_A);

        $changes = ['ctransamount' => '470.00', 'caffitid' => '43', 'ctransreceipt' => 'X1', 'ccustname' => ''];
        foreach ($changes as $name => $value) {
            self::assertNull(self::verified([$name => $value] + $signed, $secrets), $name);
        }
        self::assertNull(self::verified(self::signed(self::sale(), 'not-a-stored-key'), $secrets));
        self::assertNull(self::verified($signed, []));
        // An empty value is still a "|": adding a field changes the cverify.
        self::assertNull(self::verified($signed + ['cextra' => ''], $secrets));
        self::assertNull(self::verified(['cverify' => strtolower($signed['cverify'])] + $signed, $secrets));
        // JVZoo's sample compares with ==, which reads numeric strings as numbers.
        foreach (['0E123456', ' ' . $signed['cverify'], $signed['cverify'] . ' '] as $loose) {
            self::assertNull(self::verified(['cverify' => $loose] + $signed, $secrets), $loose);
        }
    }

    /**
     * JVZoo's sample compares with ==, under which two numeric strings are
     * equal as numbers: for a cverify that is all digits, "+12345678" and
     * "12345678.0" would verify. hash_equals() takes only the value itself.
     */
    public function testACverifyOfDigitsIsComparedAsTextNotAsANumber(): void
    {
        $message = (string) JVZooSignature::message(self::sale());
        for ($i = 0, $key = ''; $i < 5000; $i++) {
            $key = 'digits-key-' . $i;
            if (preg_match('/^\d{8}$/D', JVZooSignature::sign($message, $key)) === 1) {
                break;
            }
        }
        $cverify = JVZooSignature::sign($message, $key);
        self::assertMatchesRegularExpression('/^\d{8}$/D', $cverify, 'a key whose cverify is all digits');
        $secrets = [3 => [$key]];

        self::assertSame([3 => 0], self::verified(self::sale() + ['cverify' => $cverify], $secrets));
        foreach (['+' . $cverify, $cverify . '.0', $cverify . 'e0', ' ' . $cverify] as $loose) {
            self::assertTrue($loose == $cverify, 'the sample\'s == would take ' . $loose);
            self::assertNull(self::verified(self::sale() + ['cverify' => $loose], $secrets), $loose);
        }
    }

    public function testARequestThatIsNotAJvzipnIsRefusedBeforeAnyKey(): void
    {
        $adapter = new JVZooAdapter(JVZooRole::AFFILIATE);
        $secrets = [3 => [self::KEY_A]];
        $refused = static fn (array $fields, string $type = 'application/x-www-form-urlencoded'): Refusal
            => self::refusal(static fn () => $adapter->verify(self::request($fields, $type), $secrets));

        self::assertSame(OutcomeKind::UNSUPPORTED_BODY, $refused([], 'application/json')->outcome->kind);
        self::assertSame(OutcomeKind::MALFORMED, $refused([])->outcome->kind);
        $v2 = $refused(['transaction_type' => 'SALE', 'paykey' => 'AP-1', 'total' => '47.00', 'cverify' => 'A1B2C3D4']);
        self::assertSame(OutcomeKind::UNSUPPORTED_BODY, $v2->outcome->kind);
        self::assertStringContainsString('JVZIPN v2', $v2->outcome->message);
        self::assertSame(OutcomeKind::UNVERIFIED, $refused(self::sale())->outcome->kind);
        self::assertSame(OutcomeKind::UNVERIFIED, $refused(['cverify' => ['A']] + self::sale())->outcome->kind);
        $list = $refused(['ccustcc' => ['US']] + self::signed(self::sale(), self::KEY_A));
        self::assertSame(OutcomeKind::MALFORMED, $list->outcome->kind);
        $latin1 = $refused(['ccustname' => "Jos\xE9"] + self::signed(self::sale(), self::KEY_A));
        self::assertSame(OutcomeKind::MALFORMED, $latin1->outcome->kind);
    }

    public function testEachTransactionTypeForAnAffiliate(): void
    {
        self::assertEquals(
            new Notification(NotificationKind::SALE, 'SALE', '5CA16795AA047184W', null, '47.00', null, 42, 1700000000),
            self::parsed([])
        );
        $rebill = '4W609755AY3796749-B002';
        $bill = self::parsed(['ctransaction' => 'BILL', 'ctransreceipt' => $rebill, 'ctransamount' => '10.00']);
        self::assertEquals(
            new Notification(NotificationKind::REBILL, 'BILL', $rebill, null, '10.00', null, 42, 1700000000),
            $bill
        );
        $reversals = [
            'RFND' => NotificationKind::REFUND, 'CGBK' => NotificationKind::CHARGEBACK,
            'INSF' => NotificationKind::CHARGEBACK,
        ];
        foreach ($reversals as $type => $kind) {
            // The whole payment, whatever amount the reversal states.
            self::assertEquals(
                new Notification($kind, $type, '5CA16795AA047184W', '5CA16795AA047184W', null, null, 42, 1700000000),
                self::parsed(['ctransaction' => $type, 'ctransamount' => '-47.00']),
                $type
            );
        }
        foreach (['CANCEL-REBILL', 'UNCANCEL-REBILL'] as $type) {
            self::assertEquals(
                new Notification(NotificationKind::IGNORED, $type),
                self::parsed(['ctransaction' => $type])
            );
        }
        self::assertEquals(new Notification(NotificationKind::TEST, 'TEST'), self::parsed(['ctransaction' => 'TEST']));
        self::assertSame('0.00', self::parsed(['ctransamount' => '0.00'])->amount, 'a free sale is a sale at 0');
        self::assertSame(1613419768, self::parsed(['ctranstime' => '1613419768'])->occurredAt, 'when it happened');
        self::assertNull(self::parsed(['ctranstime' => ''])->occurredAt, 'none stated: dated when it arrives');
    }

    public function testASignedPurLinkSubidNamesItsClickForTheProcessorToVerify(): void
    {
        $affiliate = self::parsed(['caffitid' => '41-987-0123456789ab']);
        self::assertSame([41, '41-987-0123456789ab'], [$affiliate->clickId, $affiliate->purLinkSubid]);
        $vendor = self::parsed(['cvendthru' => 'subid=' . '41-987-0123456789ab'], JVZooRole::VENDOR);
        self::assertSame([41, '41-987-0123456789ab'], [$vendor->clickId, $vendor->purLinkSubid]);
    }

    public function testTheVendorsClickIsTheBuyLinksSubidAndTheTidIsNotRead(): void
    {
        $vendor = static fn (array $overrides): Notification => self::parsed($overrides, JVZooRole::VENDOR);

        self::assertSame(77, $vendor(['caffitid' => '42', 'cvendthru' => 'subid=77'])->clickId);
        self::assertSame(77, $vendor(['cvendthru' => '?utm=fb&subid=77&x=1'])->clickId);
        self::assertSame(77, $vendor(['cvendthru' => 'subid=77&subid=77'])->clickId, 'the same value twice is one');
        self::assertSame(77, $vendor(['cvendthru' => 'sub%69d=7%37'])->clickId, 'decoded as a query string');
        // The affiliate reads only the tid, whatever the vendor's variables say.
        self::assertSame(42, self::parsed(['cvendthru' => 'subid=77'])->clickId);
    }

    /** @return array<string, array{array<string, mixed>, JVZooRole, string}> */
    public static function noClick(): array
    {
        return [
            'an affiliate sale with no tid' => [['caffitid' => ''], JVZooRole::AFFILIATE, 'carries no caffitid'],
            'a vendor sale with no variables' => [
                ['cvendthru' => ''],
                JVZooRole::VENDOR,
                'carries no subid in cvendthru',
            ],
            'variables without subid' => [
                ['cvendthru' => 'utm=fb&subid2=5'],
                JVZooRole::VENDOR,
                'carries no subid in cvendthru',
            ],
            'a refund with no tid' => [['ctransaction' => 'RFND', 'caffitid' => ''], JVZooRole::AFFILIATE, 'RFND'],
            'a vendor chargeback with no subid' => [['ctransaction' => 'CGBK'], JVZooRole::VENDOR, 'CGBK'],
        ];
    }

    /**
     * A field that carries nothing is no click, which the Processor answers
     * in the role's names (ClickAnswersAreWordedByTheProviderTest).
     *
     * @dataProvider noClick
     * @param array<string, mixed> $overrides
     */
    public function testANotificationNamingNoClickIsAnsweredAsSuch(
        array $overrides,
        JVZooRole $role,
        string $says
    ): void {
        $fields = array_filter(self::sale($overrides), static fn (mixed $v): bool => $v !== null);
        $adapter = new JVZooAdapter($role);
        $notification = $adapter->parse(self::request($fields));
        self::assertNull($notification->clickId);
        $outcome = ClickAnswersAreWordedByTheProviderTest::answer($adapter, $notification);

        self::assertSame(OutcomeKind::NO_CLICK, $outcome->kind);
        self::assertStringStartsWith('Verified. The ', $outcome->message);
        self::assertStringContainsString($says, $outcome->message);
        self::assertStringContainsString('5CA16795AA047184W', $outcome->message);
        ClickAnswersAreWordedByTheProviderTest::assertNamesOnlyItsOwnField($adapter, $outcome->message);
    }

    /** @return array<string, array{string}> */
    public static function tidThatIsNoClick(): array
    {
        return ['a word' => ['fbweek1'], 'zero' => ['0'], 'a decimal' => ['42.9']];
    }

    /**
     * An affiliate's tid is theirs to use for any tracker: one that is there
     * and is not a click id names no click, and the answer shows it.
     *
     * @dataProvider tidThatIsNoClick
     */
    public function testAnAffiliatesTidThatIsNoClickIdIsNoClickNamingIt(string $tid): void
    {
        $request = self::request(self::sale(['caffitid' => $tid]));
        $refusal = self::refusal(static fn () => (new JVZooAdapter(JVZooRole::AFFILIATE))->parse($request));

        self::assertSame(OutcomeKind::NO_CLICK, $refusal->outcome->kind);
        self::assertSame(
            'Verified. The SALE of receipt 5CA16795AA047184W carries tid "' . $tid . '", which is not a Prosper202'
            . ' click id, so nothing was recorded. A tracker fills ?tid=[[subid]] on the affiliate link with the'
            . ' click id.',
            $refusal->outcome->message
        );
    }

    /** @return array<string, array{array<string, mixed>, ?JVZooRole, string}> */
    public static function malformed(): array
    {
        $vendor = JVZooRole::VENDOR;
        $affiliate = JVZooRole::AFFILIATE;

        return [
            'a URL whose role is another' => [[], null, 'role is neither affiliate nor vendor'],
            'a field JVZIPN does not post' => [['ctid' => '9'], $affiliate, 'a field JVZIPN v1 does not post (ctid)'],
            'no ctransaction' => [['ctransaction' => ''], $affiliate, 'The notification carries no ctransaction.'],
            'an unknown type' => [['ctransaction' => 'sale'], $affiliate, 'ctransaction is "sale", which JVZIPN'],
            'a ClickBank type' => [['ctransaction' => 'TEST_SALE'], $affiliate, 'ctransaction is "TEST_SALE"'],
            'no receipt' => [['ctransreceipt' => ''], $affiliate, 'The SALE notification carries no ctransreceipt.'],
            'a receipt with a "|"' => [['ctransreceipt' => 'PYPL|5CA1'], $affiliate, 'ctransreceipt is "PYPL|5CA1"'],
            'a receipt with a space' => [['ctransreceipt' => '5CA1 6795'], $affiliate, 'ctransreceipt is "5CA1 6795"'],
            'no amount' => [['ctransamount' => ''], $affiliate, 'The sale carries no ctransamount.'],
            'pennies or dollars' => [['ctransamount' => '1000'], $affiliate, 'ctransamount is "1000", a whole number.'],
            'a comma' => [['ctransamount' => '1,000.00'], $affiliate, 'ctransamount is "1,000.00"' . self::AMOUNT_RULE],
            'a negative sale' => [
                ['ctransamount' => '-5.00'],
                $affiliate,
                'ctransamount is "-5.00"' . self::AMOUNT_RULE,
            ],
            'an exponent' => [['ctransamount' => '1e3'], $affiliate, 'ctransamount is "1e3"' . self::AMOUNT_RULE],
            'more than the column' => [
                ['ctransamount' => '1000000.00'],
                $affiliate,
                'ctransamount is "1000000.00"' . self::AMOUNT_RULE,
            ],
            'six decimals' => [
                ['ctransamount' => '1.000001'],
                $affiliate,
                'ctransamount is "1.000001"' . self::AMOUNT_RULE,
            ],
            'an amount moved into it' => [['ctransamount' => '17|47.00'], $affiliate, 'ctransamount is "17|47.00"'],
            'a time that is not a Unix time' => [
                ['ctranstime' => 'yesterday'],
                $affiliate,
                'ctranstime is "yesterday"',
            ],
            'a time of 0' => [['ctranstime' => '0'], $affiliate, 'ctranstime is "0"'],
            'a time past 2038' => [['ctranstime' => '2147483648'], $affiliate, 'ctranstime is "2147483648"'],
            'a time in milliseconds' => [
                ['ctranstime' => '1613419768000'],
                $affiliate,
                'ctranstime is "1613419768000"',
            ],
            'a list where a value belongs' => [
                ['ctransaction' => ['SALE']],
                $affiliate,
                'ctransaction arrived as a list',
            ],
            'a subid that is not a click id' => [
                ['cvendthru' => 'subid=[[subid]]'],
                $vendor,
                'cvendthru carries subid "[[subid]]", which is not a click id.',
            ],
            'two subids' => [
                ['cvendthru' => 'subid=5&subid=6'],
                $vendor,
                'cvendthru carries subid more than once, with different values.',
            ],
        ];
    }

    /**
     * @dataProvider malformed
     * @param array<string, mixed> $overrides
     */
    public function testAFieldTheNotificationNeedsIsReadExactlyOrRefusedByName(
        array $overrides,
        ?JVZooRole $role,
        string $says
    ): void {
        $refusal = self::refusal(static fn () => self::parsed($overrides, $role));

        self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);
        self::assertStringContainsString($says, $refusal->outcome->message);
    }

    /**
     * The cverify joins values without names, so the same signature holds
     * for the values moved between names. Every such move verifies, and is
     * then refused or names no click.
     */
    public function testValuesMovedBetweenFieldsUnderOneCverifyAreNotRead(): void
    {
        $adapter = new JVZooAdapter(JVZooRole::AFFILIATE);
        $secrets = [3 => [self::KEY_A]];
        $signed = self::signed(self::sale(['caffitid' => '', 'ctransaffiliate' => '42']), self::KEY_A);
        $moved = static function (array $remove, array $set) use ($signed): array {
            return $set + array_diff_key($signed, array_flip($remove));
        };
        // A field sorting first, and cupsellreceipt dropped: every field
        // between takes the value of the one after it.
        $names = array_keys(array_diff_key($signed, ['cverify' => 1]));
        sort($names, SORT_STRING);
        $values = array_map(static fn (string $n): string => $signed[$n], $names);
        $shifted = ['caaa' => array_shift($values)];
        foreach (array_values(array_diff($names, ['cupsellreceipt'])) as $i => $name) {
            $shifted[$name] = $values[$i];
        }
        // Added after the amount: the receipt becomes the time, a second sale on
        // the same click from one notification, but for the unknown field.
        $sale = self::signed(self::sale(), self::KEY_A);
        $second = [
            'ctransamountx' => 'PYPL', 'ctranspaymentmethod' => $sale['ctransreceipt'],
            'ctransreceipt' => $sale['ctranstime'], 'ctranstime' => $sale['ctransvendor'], 'ctransvendor' => '',
        ] + array_diff_key($sale, ['cupsellreceipt' => 1]);
        self::assertSame(JVZooSignature::message($sale), JVZooSignature::message($second));
        self::assertNotNull($adapter->verify(self::request($second), $secrets));
        $refused = self::refusal(static fn () => $adapter->parse(self::request($second)));
        self::assertSame(OutcomeKind::MALFORMED, $refused->outcome->kind);
        self::assertStringContainsString('(ctransamountx)', $refused->outcome->message);

        $variants = [
            'a field added before the tid' => [$shifted + ['cverify' => $signed['cverify']], OutcomeKind::MALFORMED],
            // The affiliate id (digits) moved into the amount, joined by a "|".
            'a field removed into the amount' => [
                $moved(['ctransaffiliate'], ['ctransamount' => '42|47.00']),
                OutcomeKind::MALFORMED,
            ],
            'a field removed into the receipt' => [
                $moved(['ctranspaymentmethod'], ['ctransreceipt' => 'PYPL|5CA16795AA047184W']),
                OutcomeKind::MALFORMED,
            ],
            'a field removed into the type' => [
                $moved(['cprodtype'], ['ctransaction' => 'STANDARD|SALE']),
                OutcomeKind::MALFORMED,
            ],
            'the next value moved into the tid' => [$moved(['ccustcc'], ['caffitid' => '|US']), OutcomeKind::MALFORMED],
            // LTV-03: fields missing under the same cverify.
            'two fields dropped, the receipt another value' => [
                $moved(['ctranspaymentmethod', 'ctranstime'], [
                    'ctransreceipt' => 'PYPL', 'ctransvendor' => '5CA16795AA047184W', 'cupsellreceipt' => '1700000000',
                    'cvendthru' => '873381||',
                ]),
                OutcomeKind::MALFORMED,
            ],
            // LTV-03: one field missing, another holding a "|".
            'one unread field dropped, the receipt the time' => [
                $moved(['cupsellreceipt'], [
                    'ctranspaymentmethod' => 'PYPL|5CA16795AA047184W', 'ctransreceipt' => '1700000000',
                    'ctranstime' => '873381', 'ctransvendor' => '',
                ]),
                OutcomeKind::MALFORMED,
            ],
        ];
        foreach ($variants as $name => [$fields, $kind]) {
            self::assertSame(
                JVZooSignature::message($signed),
                JVZooSignature::message($fields),
                $name . ': the move keeps the signed string'
            );
            self::assertNotNull($adapter->verify(self::request($fields), $secrets), $name);
            $refusal = self::refusal(static fn () => $adapter->parse(self::request($fields)));
            self::assertSame($kind, $refusal->outcome->kind, $name);
        }
    }

    /**
     * LTV-03: the cverify names one notification only when every field it
     * covers is there and no value holds its separator. Each field missing,
     * and each holding a "|", is refused by name, whatever the type and role.
     */
    public function testEveryFieldTheCverifyCoversIsPresentAndHoldsNoSeparator(): void
    {
        $signed = array_values(array_diff(JVZooAdapter::FIELDS, ['cverify']));
        self::assertCount(17, $signed);
        foreach ([JVZooRole::AFFILIATE, JVZooRole::VENDOR] as $role) {
            foreach (['SALE', 'RFND', 'TEST', 'CANCEL-REBILL'] as $type) {
                $sale = self::sale(['ctransaction' => $type, 'cvendthru' => 'subid=42']);
                self::assertNotNull((new JVZooAdapter($role))->parse(self::request($sale)), $type);
                foreach ($signed as $name) {
                    $without = array_diff_key($sale, [$name => 1]);
                    $refusal = self::refusal(static fn () => (new JVZooAdapter($role))->parse(self::request($without)));
                    self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind, $name . ' missing');
                    self::assertStringStartsWith(
                        'The notification carries no ' . $name . '. JVZIPN v1 posts every one of its fields',
                        $refusal->outcome->message
                    );

                    foreach (['|', 'a|', '|a', 'a||b'] as $value) {
                        $piped = [$name => $value] + $sale;
                        $refusal = self::refusal(static fn () => (new JVZooAdapter($role))->parse(self::request($piped)));
                        self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind, $name . ' ' . $value);
                        self::assertStringStartsWith(
                            $name . ' is "' . $value . '", which holds a "|".',
                            $refusal->outcome->message
                        );
                    }
                }
            }
        }
        // Empty is a value, not an absence: the sale with empty unread fields is read.
        $empty = self::sale(['cupsellreceipt' => '', 'ctranspaymentmethod' => '', 'ctransvendor' => '', 'ccustname' => '']);
        self::assertSame('5CA16795AA047184W', (new JVZooAdapter(JVZooRole::AFFILIATE))->parse(self::request($empty))->transactionId);
    }

    /**
     * The URL 1.9.56 showed names no role. 1.9.56 always read it as the
     * affiliate's (caffitid), so it is the affiliate's URL: the click is
     * caffitid, never the vendor's subid, and cverify is still checked.
     */
    public function testAUrlWithNoRoleIsTheAffiliatesAs1956ReadIt(): void
    {
        $sale = self::sale(['cvendthru' => 'subid=77']);
        $secrets = [3 => [self::KEY_A]];
        foreach ([null, ''] as $none) {
            $adapter = JVZooAdapter::forQuery($none);
            self::assertSame('caffitid', $adapter->clickField()->field);
            self::assertSame(42, $adapter->parse(self::request($sale))->clickId);
            self::assertSame(
                [3 => 0],
                $adapter->verify(self::request(self::signed($sale, self::KEY_A)), $secrets)?->secretByAccount
            );
            self::assertNull($adapter->verify(self::request(self::signed($sale, self::KEY_OTHER)), $secrets));
        }
        // A role that is neither is refused as one.
        foreach (['seller', 'Vendor', ['vendor']] as $other) {
            $refusal = self::refusal(static fn () => JVZooAdapter::forQuery($other)->parse(self::request(self::sale())));
            self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);
            self::assertStringContainsString('role is neither affiliate nor vendor', $refusal->outcome->message);
        }
        self::assertSame(77, JVZooAdapter::forQuery('vendor')->parse(self::request($sale))->clickId);
    }

    /**
     * A vendor's notification at the role-less URL carries no caffitid: read
     * as the affiliate's (no setting, or affiliate), it is refused (JVZoo
     * retries and shows why), not answered as "no click".
     */
    public function testAVendorsNotificationAtTheUrlWithNoRoleIsRefusedNamingTheVendorSetting(): void
    {
        foreach (['SALE', 'BILL', 'RFND', 'CGBK', 'INSF'] as $type) {
            $vendors = self::sale(['caffitid' => '', 'cvendthru' => 'subid=77', 'ctransaction' => $type]);
            foreach ([[], [3 => JVZooRole::AFFILIATE]] as $choices) {
                $adapter = new JVZooAdapter(JVZooRole::AFFILIATE, true, $choices);
                self::assertNotNull($adapter->verify(self::request(self::signed($vendors, self::KEY_A)), [3 => [self::KEY_A]]));
                $refusal = self::refusal(static fn () => $adapter->parse(self::request($vendors)));
                self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind, $type);
                self::assertSame(JVZooAdapter::ROLELESS_NO_AFFILIATE, $refusal->outcome->message);
            }
            foreach ([null, ''] as $none) {
                $refusal = self::refusal(static fn () => JVZooAdapter::forQuery($none)->parse(self::request($vendors)));
                self::assertSame(JVZooAdapter::ROLELESS_NO_AFFILIATE, $refusal->outcome->message, $type);
            }
            // The vendor URL reads it; the affiliate URL answers it as no click, as before.
            self::assertSame(77, JVZooAdapter::forQuery('vendor')->parse(self::request($vendors))->clickId, $type);
            self::assertNull(JVZooAdapter::forQuery('affiliate')->parse(self::request($vendors))->clickId, $type);
        }
        self::assertStringContainsString('choose "vendor" for the 1.9.56 URL on Account > API integrations > JVZoo',
            JVZooAdapter::ROLELESS_NO_AFFILIATE);
        self::assertStringContainsString('?role=vendor', JVZooAdapter::ROLELESS_NO_AFFILIATE);
        // A test notification at that URL is still answered.
        self::assertSame('TEST', JVZooAdapter::forQuery(null)->parse(self::request(self::sale(['caffitid' => '', 'ctransaction' => 'TEST'])))->kind->name);
    }

    /**
     * At the role-less URL a notification that names no affiliate (no
     * caffitid, no ctransaffiliate) is the vendor's whatever the account
     * chose: read from the buy link's subid, with the answer and the inbound
     * log saying so. One that names an affiliate is read as chosen.
     */
    public function testANotificationAtTheUrlWithNoRoleThatNamesNoAffiliateIsReadAsTheVendors(): void
    {
        $secrets = [3 => [self::KEY_A], 7 => [self::KEY_A]];
        foreach (['', '0'] as $none) {
            foreach (['SALE', 'BILL', 'RFND'] as $type) {
                $vendors = self::sale(['caffitid' => '', 'ctransaffiliate' => $none, 'cvendthru' => 'subid=77',
                    'ctransaction' => $type]);
                // Accounts that chose differently are no conflict here: neither choice is asked.
                $differ = [3 => JVZooRole::AFFILIATE, 7 => JVZooRole::VENDOR];
                foreach ([[], [3 => JVZooRole::AFFILIATE], $differ] as $choices) {
                    $adapter = new JVZooAdapter(JVZooRole::AFFILIATE, true, $choices);
                    self::assertSame([], $adapter->logFields(), 'nothing is said before it verifies');
                    self::assertNotNull($adapter->verify(self::request(self::signed($vendors, self::KEY_A)), $secrets));
                    self::assertSame(77, $adapter->parse(self::request($vendors))->clickId, "$type '$none'");
                    self::assertSame('subid in cvendthru', $adapter->clickField()->field);
                    self::assertSame(JVZooAdapter::ROLELESS_READ_AS_VENDOR, $adapter->readingNote());
                    self::assertSame(
                        [JVZooAdapter::ROLELESS_LOG_FIELD => JVZooAdapter::READ_VENDOR_NO_AFFILIATE],
                        $adapter->logFields()
                    );
                }
            }
        }
        self::assertStringContainsString('?role=vendor', JVZooAdapter::ROLELESS_READ_AS_VENDOR);

        // Naming an affiliate, by tid or on the sale, it is read as chosen, and the log says which.
        $cases = [
            [['caffitid' => '42', 'ctransaffiliate' => ''], [], 42, JVZooAdapter::READ_AFFILIATE],
            [
                ['caffitid' => '42', 'ctransaffiliate' => '17'],
                [3 => JVZooRole::VENDOR, 7 => JVZooRole::VENDOR],
                77,
                JVZooAdapter::READ_VENDOR,
            ],
        ];
        foreach ($cases as [$fields, $choices, $click, $read]) {
            $sale = self::sale($fields + ['cvendthru' => 'subid=77']);
            $adapter = new JVZooAdapter(JVZooRole::AFFILIATE, true, $choices);
            $adapter->verify(self::request(self::signed($sale, self::KEY_A)), $secrets);
            self::assertSame($click, $adapter->parse(self::request($sale))->clickId);
            self::assertSame('', $adapter->readingNote());
            self::assertSame([JVZooAdapter::ROLELESS_LOG_FIELD => $read], $adapter->logFields());
        }
        $named = self::sale(['caffitid' => '', 'ctransaffiliate' => '17', 'cvendthru' => 'subid=77']);
        $adapter = new JVZooAdapter(JVZooRole::AFFILIATE, true, [3 => JVZooRole::AFFILIATE, 7 => JVZooRole::VENDOR]);
        $adapter->verify(self::request(self::signed($named, self::KEY_A)), $secrets);
        self::assertSame([JVZooAdapter::ROLELESS_LOG_FIELD => JVZooAdapter::READ_CONFLICT], $adapter->logFields());
        $refusal = self::refusal(static fn () => $adapter->parse(self::request($named)));
        self::assertSame(JVZooAdapter::ROLELESS_CONFLICT, $refusal->outcome->message);

        // The URLs that name a role say nothing: ?role=affiliate still reads no caffitid as no click.
        $bare = self::sale(['caffitid' => '', 'ctransaffiliate' => '', 'cvendthru' => 'subid=77']);
        $affiliate = JVZooAdapter::forQuery('affiliate');
        $affiliate->verify(self::request(self::signed($bare, self::KEY_A)), $secrets);
        self::assertNull($affiliate->parse(self::request($bare))->clickId);
        self::assertSame([], $affiliate->logFields());
        self::assertSame('', $affiliate->readingNote());
    }

    /** At the role-less URL, the verifying account's setting picks the role. */
    public function testTheUrlWithNoRoleReadsTheVerifyingAccountsSetting(): void
    {
        $sale = self::sale(['caffitid' => '42', 'cvendthru' => 'subid=77']);
        $signed = self::request(self::signed($sale, self::KEY_A));
        $secrets = [3 => [self::KEY_A], 7 => [self::KEY_OTHER]];

        $vendor = new JVZooAdapter(JVZooRole::AFFILIATE, true, [3 => JVZooRole::VENDOR, 7 => JVZooRole::AFFILIATE]);
        self::assertSame([3 => 0], $vendor->verify($signed, $secrets)?->secretByAccount);
        self::assertSame(77, $vendor->parse(self::request($sale))->clickId, 'subid in cvendthru');
        self::assertSame('subid in cvendthru', $vendor->clickField()->field);

        foreach ([[], [3 => JVZooRole::AFFILIATE, 7 => JVZooRole::VENDOR]] as $choices) {
            $affiliate = new JVZooAdapter(JVZooRole::AFFILIATE, true, $choices);
            self::assertNotNull($affiliate->verify($signed, $secrets));
            self::assertSame(42, $affiliate->parse(self::request($sale))->clickId, 'caffitid');
            self::assertSame('caffitid', $affiliate->clickField()->field);
        }

        // A vendor with no subid on the buy link: no click, in the vendor's names, never refused as not an affiliate's.
        $bare = self::sale(['caffitid' => '', 'cvendthru' => '']);
        $vendor = new JVZooAdapter(JVZooRole::AFFILIATE, true, [3 => JVZooRole::VENDOR]);
        $vendor->verify(self::request(self::signed($bare, self::KEY_A)), $secrets);
        self::assertNull($vendor->parse(self::request($bare))->clickId);
    }

    /** The explicit ?role= URLs ignore the setting. */
    public function testTheExplicitRoleUrlsIgnoreTheSetting(): void
    {
        $sale = self::sale(['caffitid' => '42', 'cvendthru' => 'subid=77']);
        $signed = self::request(self::signed($sale, self::KEY_A));
        $secrets = [3 => [self::KEY_A]];
        $cases = [
            [JVZooRole::AFFILIATE, JVZooRole::VENDOR, 42],
            [JVZooRole::VENDOR, JVZooRole::AFFILIATE, 77],
        ];
        foreach ($cases as [$role, $setting, $click]) {
            $adapter = new JVZooAdapter($role, false, [3 => $setting]);
            self::assertNotNull($adapter->verify($signed, $secrets));
            self::assertSame($click, $adapter->parse(self::request($sale))->clickId, $role->value);
        }
        $affiliate = new JVZooAdapter(JVZooRole::AFFILIATE, false, [3 => JVZooRole::VENDOR]);
        $noTid = self::sale(['caffitid' => '', 'cvendthru' => 'subid=77']);
        $affiliate->verify(self::request(self::signed($noTid, self::KEY_A)), $secrets);
        self::assertNull($affiliate->parse(self::request($noTid))->clickId, 'no click, not refused');
    }

    /** Accounts sharing the key whose settings differ: refused, not guessed. */
    public function testConflictingSettingsAcrossVerifyingAccountsAreRefused(): void
    {
        $sale = self::sale(['caffitid' => '42', 'cvendthru' => 'subid=77']);
        $signed = self::request(self::signed($sale, self::KEY_A));
        $shared = [3 => [self::KEY_A], 7 => [self::KEY_A]];

        $adapter = new JVZooAdapter(JVZooRole::AFFILIATE, true, [3 => JVZooRole::VENDOR]);
        self::assertSame([3 => 0, 7 => 0], $adapter->verify($signed, $shared)?->secretByAccount);
        $refusal = self::refusal(static fn () => $adapter->parse(self::request($sale)));
        self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);
        self::assertSame(JVZooAdapter::ROLELESS_CONFLICT, $refusal->outcome->message);

        // The same setting in both reads it.
        $agreed = new JVZooAdapter(JVZooRole::AFFILIATE, true, [3 => JVZooRole::VENDOR, 7 => JVZooRole::VENDOR]);
        $agreed->verify($signed, $shared);
        self::assertSame(77, $agreed->parse(self::request($sale))->clickId);
    }

    public function testTheRoleIsReadFromTheQueryExactly(): void
    {
        self::assertSame(JVZooRole::AFFILIATE, JVZooRole::fromQuery('affiliate'));
        self::assertSame(JVZooRole::VENDOR, JVZooRole::fromQuery('vendor'));
        foreach ([null, '', 'Vendor', 'vendor ', ['vendor'], 'seller'] as $other) {
            self::assertNull(JVZooRole::fromQuery($other));
        }
        self::assertSame(
            'https://t.example/tracking202/static/jvzoo.php?role=vendor',
            JVZooRole::VENDOR->url('https://t.example/')
        );
    }

    public function testEveryFieldTheArticleListsIsKnownAndNoOther(): void
    {
        // JVZoo's table of post parameters, in its order.
        $documented = ['ccustname', 'ccuststate', 'ccustcc', 'ccustemail', 'cproditem', 'cprodtitle', 'cprodtype',
            'ctransaction', 'ctransaffiliate', 'ctransamount', 'ctranspaymentmethod', 'ctransvendor', 'ctransreceipt',
            'cupsellreceipt', 'caffitid', 'cvendthru', 'cverify', 'ctranstime'];
        $known = JVZooAdapter::FIELDS;
        sort($documented);
        sort($known);
        self::assertSame($documented, $known);
        // The answers name the field the signature arrives in.
        self::assertSame('cverify', (new JVZooAdapter(null))->signatureField());
        // caffitid, the field shaped like a click id, is first in name order.
        $order = JVZooAdapter::FIELDS;
        sort($order, SORT_STRING);
        self::assertSame('caffitid', $order[0]);
    }
}
