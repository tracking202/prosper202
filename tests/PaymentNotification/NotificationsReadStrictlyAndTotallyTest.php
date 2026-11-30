<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\ClickBank\ClickBankAdapter;
use Prosper202\PaymentNotification\ClickBank\ClickBankCipher;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartAdapter;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaAdapter;
use Tests\Support\Property;

/**
 * Two rules every provider's adapter holds, run on every member of a finite
 * domain (Property::exhaust), with the answer each member must get written
 * here and not read from the adapters:
 *
 *  - an amount is read exactly or refused: over every string of up to five
 *    characters from "019.,-+e", a space and a newline, a sale is read only
 *    when the text is a decimal of at most six whole digits and five
 *    decimals, and then as that text; nothing is coerced, cut or defaulted;
 *  - the reading of an event is total: every event word a provider documents
 *    reads as the kind stated here, any other word is refused or (where the
 *    provider's contract says so) acknowledged, and whatever is read gives
 *    the processor what its kind needs, so Processor's "needs its
 *    transaction id" answers are unreachable from an adapter.
 */
final class NotificationsReadStrictlyAndTotallyTest extends TestCase
{
    private const ALPHABET = ['0', '1', '9', '.', ',', '-', '+', 'e', ' ', "\n"];
    private const CB_SECRET = 'CLICKBANKSECRET1';
    private const SHOPIFY_SECRET = 'shpss_0123456789abcdef';

    /** @return \Generator<int, string> every string over ALPHABET of length 0 to $max */
    private static function strings(int $max): \Generator
    {
        $level = [''];
        yield '';
        for ($length = 1; $length <= $max; $length++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::ALPHABET as $char) {
                    $next[] = $prefix . $char;
                    yield $prefix . $char;
                }
            }
            $level = $next;
        }
    }

    /** @param array<array-key, mixed> $fields */
    private static function form(array $fields): InboundRequest
    {
        return new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9');
    }

    /** @param array<string, mixed> $order */
    private static function clickBank(array $order): Notification
    {
        $iv = str_repeat("\x07", 16);
        $ciphertext = openssl_encrypt(
            (string) json_encode($order),
            ClickBankCipher::CIPHER,
            ClickBankCipher::key(self::CB_SECRET),
            OPENSSL_RAW_DATA,
            $iv
        );
        self::assertIsString($ciphertext);
        $body = (string) json_encode(['notification' => base64_encode($ciphertext), 'iv' => base64_encode($iv)]);
        $request = new InboundRequest('POST', 'application/json', [], '203.0.113.9', '203.0.113.9', '', $body);
        $adapter = new ClickBankAdapter();
        self::assertNotNull($adapter->verify($request, [3 => [self::CB_SECRET]]), 'the order decrypts');

        return $adapter->parse($request);
    }

    /** @param array<string, mixed> $body */
    private static function shopify(string $topic, array $body): Notification
    {
        $json = (string) json_encode($body);
        $request = new InboundRequest('POST', 'application/json', [], '203.0.113.9', '203.0.113.9', '', $json, [
            'x-shopify-hmac-sha256' => ShopifyAdapter::sign($json, self::SHOPIFY_SECRET),
            'x-shopify-topic' => $topic,
        ]);
        $adapter = new ShopifyAdapter();
        self::assertNotNull($adapter->verify($request, [3 => [self::SHOPIFY_SECRET]]), 'the webhook verifies');

        return $adapter->parse($request);
    }

    /**
     * Each provider's sale and refund carrying $amount where it states one.
     *
     * @return array<string, array{sale: callable(string): Notification, refund: null|callable(string): Notification}>
     */
    private static function providers(): array
    {
        return [
            'jvzoo' => [
                'sale' => static fn (string $a): Notification => (new JVZooAdapter(JVZooRole::AFFILIATE))
                    ->parse(self::form(JVZooAdapterTest::sale(['ctransamount' => $a]))),
                'refund' => static fn (string $a): Notification => (new JVZooAdapter(JVZooRole::AFFILIATE))
                    ->parse(self::form(JVZooAdapterTest::sale(['ctransamount' => $a, 'ctransaction' => 'RFND']))),
            ],
            'paykickstart' => [
                'sale' => static fn (string $a): Notification => (new PayKickstartAdapter())->parse(self::form([
                    'event' => 'sales', 'mode' => 'live', 'transaction_id' => 'PK-1', 'amount' => $a, 'custom_subid' => '42',
                ])),
                'refund' => static fn (string $a): Notification => (new PayKickstartAdapter())->parse(self::form([
                    'event' => 'refund', 'mode' => 'live', 'transaction_id' => 'PK-1', 'amount' => $a, 'custom_subid' => '42',
                ])),
            ],
            'zaxaa' => [
                'sale' => static fn (string $a): Notification => (new ZaxaaAdapter())->parse(self::form([
                    'trans_type' => 'SALE', 'trans_receipt' => 'ZX-1', 'trans_amount' => $a,
                    'products' => [['custom' => '42']],
                ])),
                'refund' => static fn (string $a): Notification => (new ZaxaaAdapter())->parse(self::form([
                    'trans_type' => 'REFUND', 'trans_receipt' => 'ZX-1', 'trans_amount' => $a,
                    'products' => [['custom' => '42']],
                ])),
            ],
            'clickbank' => [
                'sale' => static fn (string $a): Notification => self::clickBank([
                    'transactionType' => 'SALE', 'receipt' => 'CB-1', 'totalAccountAmount' => $a, 'trackingCodes' => ['42'],
                ]),
                'refund' => static fn (string $a): Notification => self::clickBank([
                    'transactionType' => 'RFND', 'receipt' => 'CB-1', 'totalAccountAmount' => $a, 'trackingCodes' => ['42'],
                ]),
            ],
            'shopify' => [
                'sale' => static fn (string $a): Notification => self::shopify('orders/paid', [
                    'id' => 820982911946154508, 'total_price' => $a, 'currency' => 'USD', 'line_items' => [],
                ]),
                // A Shopify refund's amount is its transactions', read with the database (RefundsToSettle).
                'refund' => null,
            ],
        ];
    }

    /**
     * What a provider's sale must read $text as: the amount, or null for a refusal.
     * PayKickstart, Zaxaa and Shopify trim the value (PayKickstart's signature trims it too).
     */
    private static function saleMustRead(string $provider, string $text): ?string
    {
        if (in_array($provider, ['paykickstart', 'zaxaa', 'shopify'], true)) {
            $text = trim($text);
        }
        // JVZoo's documentation calls a whole number pennies and its notifications dollars: not read either way.
        $shape = $provider === 'jvzoo' ? '/^\d{1,6}\.\d{1,5}$/D' : '/^\d{1,6}(?:\.\d{1,5})?$/D';

        return preg_match($shape, $text) === 1 ? $text : null;
    }

    /**
     * What a provider's refund must read $text as: ['refused'], or [amount], where null takes back the whole
     * sale (no amount, or 0). PayKickstart's and ClickBank's may carry a minus sign, which is dropped.
     *
     * @return array{0: string|null}
     */
    private static function refundMustRead(string $provider, string $text): array
    {
        if ($provider === 'jvzoo') {
            return [null]; // JVZoo refunds a payment whole: the field is not read.
        }
        if (in_array($provider, ['paykickstart', 'zaxaa'], true)) {
            $text = trim($text);
            if ($text === '') {
                return [null];
            }
        }
        $sign = $provider === 'zaxaa' ? '' : '-?';
        if (preg_match('/^' . $sign . '(\d{1,6}(?:\.\d{1,5})?)$/D', $text, $m) !== 1) {
            return ['refused'];
        }

        return [preg_match('/^0+(?:\.0+)?$/D', $m[1]) === 1 ? null : $m[1]];
    }

    public function testAnAmountIsReadExactlyOrRefused(): void
    {
        $checked = 0;
        foreach (self::providers() as $provider => $reads) {
            $checked += Property::exhaust(
                $provider . ': a sale\'s amount is read exactly or refused',
                self::strings(5),
                static function (string $text) use ($provider, $reads): void {
                    $must = self::saleMustRead($provider, $text);
                    try {
                        $read = $reads['sale']($text);
                    } catch (Refusal $refusal) {
                        self::assertNull($must, 'refused: ' . $refusal->getMessage());
                        self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);

                        return;
                    }
                    self::assertSame(NotificationKind::SALE, $read->kind);
                    self::assertSame($must, $read->amount);
                }
            );
            if ($reads['refund'] === null) {
                continue;
            }
            $checked += Property::exhaust(
                $provider . ': a refund\'s amount is read exactly, as the whole sale, or refused',
                self::strings(5),
                static function (string $text) use ($provider, $reads): void {
                    $must = self::refundMustRead($provider, $text);
                    try {
                        $read = $reads['refund']($text);
                    } catch (Refusal $refusal) {
                        self::assertSame(['refused'], $must, 'refused: ' . $refusal->getMessage());
                        self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);

                        return;
                    }
                    self::assertSame(NotificationKind::REFUND, $read->kind);
                    self::assertSame($must, [$read->amount]);
                }
            );
        }
        // 1 + 10 + … + 10^5 strings, for five sales and four refunds.
        self::assertSame(111111 * 9, $checked);
    }

    /**
     * ClickBank 7.0 sends the amount as a JSON number: read only when the
     * five decimals the column keeps are all of it.
     */
    public function testAClickBankNumberIsReadOnlyWhenFiveDecimalsHoldIt(): void
    {
        $checked = Property::exhaust(
            'a JSON number amount is that number or refused',
            (static function (): \Generator {
                foreach ([0, 1, 47, 999999, 1000000, -1] as $int) {
                    yield $int;
                }
                foreach ([0.1, 47.5, 0.00001, 0.000001, 999999.99999, 1000000.5, 47.123456, 1e-7, 1e3, 0.1 + 0.2, -0.5] as $float) {
                    yield $float;
                }
                // Every multiple of 0.00001 up to 0.02, and every multiple of 0.000005 between them.
                for ($i = 0; $i <= 4000; $i++) {
                    yield $i / 200000;
                }
            })(),
            static function (int|float $number): void {
                $text = is_int($number) ? (string) $number : rtrim(rtrim(sprintf('%.5F', $number), '0'), '.');
                $exact = is_int($number) || (float) sprintf('%.5F', $number) === $number;
                $must = $exact && $number >= 0 && $number < 1000000 ? $text : null;
                try {
                    $read = self::clickBank([
                        'transactionType' => 'SALE', 'receipt' => 'CB-1', 'totalAccountAmount' => $number,
                        'trackingCodes' => ['42'],
                    ]);
                } catch (Refusal $refusal) {
                    self::assertNull($must, 'refused: ' . $refusal->getMessage());

                    return;
                }
                self::assertSame($must, $read->amount);
                self::assertSame((float) $number, (float) $read->amount);
            }
        );
        self::assertSame(6 + 11 + 4001, $checked);
    }

    /**
     * Every event word each provider documents, and what it asks of the
     * ledger. Written here from the providers' documentation as the adapters
     * cite it; an adapter that reads a word otherwise, or stops reading one,
     * disagrees with this table.
     */
    private const EVENTS = [
        'jvzoo' => [
            'SALE' => 'sale', 'BILL' => 'rebill', 'RFND' => 'refund', 'CGBK' => 'chargeback', 'INSF' => 'chargeback',
            'CANCEL-REBILL' => 'ignored', 'UNCANCEL-REBILL' => 'ignored', 'TEST' => 'test',
        ],
        'zaxaa' => [
            'SALE' => 'sale', 'FIRST_BILL' => 'sale', 'REBILL' => 'rebill', 'REFUND' => 'refund', 'CANCELED' => 'ignored',
        ],
        'clickbank' => [
            'SALE' => 'sale', 'BILL' => 'rebill', 'RFND' => 'refund', 'CGBK' => 'chargeback', 'INSF' => 'chargeback',
            'CANCEL-REBILL' => 'ignored', 'UNCANCEL-REBILL' => 'ignored', 'SUBSCRIPTION-CHG' => 'ignored',
            'ABANDONED_ORDER' => 'ignored', 'CUSTOMER_AUTH_FAILURE' => 'ignored', 'CUSTOMER_EMAIL_UPDATE' => 'ignored',
            'CUSTOMER_UPDATE_CC_NOTIFICATION' => 'ignored', 'PURCHASE_DETAILS_EMAIL_RESPONSE' => 'ignored',
            'TEST' => 'test', 'TEST_SALE' => 'test', 'TEST_BILL' => 'test', 'TEST_RFND' => 'test',
            'CANCEL-TEST-REBILL' => 'test', 'UNCANCEL-TEST-REBILL' => 'test',
        ],
        // PayKickstart and Shopify send many events the ledger has nothing to do with: any other word is acknowledged.
        'paykickstart' => ['sales' => 'sale', 'refund' => 'refund'],
        'shopify' => ['orders/paid' => 'sale', 'orders/create' => 'sale'],
    ];

    /** Words no provider documents: a case fold, a neighbour's word, padding, nothing. */
    private const NOT_EVENTS = ['sale', 'Sale', 'SALE ', ' SALE', 'SALES', 'REFUNDED', 'CHARGEBACK', 'refunds', '0', 'null', "SALE\n"];

    private static function readEvent(string $provider, string $word): Notification
    {
        return match ($provider) {
            'jvzoo' => (new JVZooAdapter(JVZooRole::AFFILIATE))
                ->parse(self::form(JVZooAdapterTest::sale(['ctransaction' => $word]))),
            'zaxaa' => (new ZaxaaAdapter())->parse(self::form([
                'trans_type' => $word, 'trans_receipt' => 'ZX-1', 'trans_amount' => '47.00', 'products' => [['custom' => '42']],
            ])),
            'clickbank' => self::clickBank([
                'transactionType' => $word, 'receipt' => 'CB-1', 'totalAccountAmount' => '47.00', 'trackingCodes' => ['42'],
            ]),
            'paykickstart' => (new PayKickstartAdapter())->parse(self::form([
                'event' => $word, 'mode' => 'live', 'transaction_id' => 'PK-1', 'amount' => '47', 'custom_subid' => '42',
            ])),
            'shopify' => self::shopify($word, [
                'id' => 820982911946154508, 'total_price' => '47.00', 'currency' => 'USD', 'financial_status' => 'paid',
                'line_items' => [],
            ]),
        };
    }

    public function testEveryDocumentedEventIsReadAndGivesTheProcessorWhatItsKindNeeds(): void
    {
        $domain = [];
        foreach (self::EVENTS as $provider => $events) {
            foreach ($events as $word => $kind) {
                $domain[] = [$provider, (string) $word, $kind];
            }
            foreach (self::NOT_EVENTS as $word) {
                if (!array_key_exists($word, $events)) {
                    $domain[] = [$provider, $word, in_array($provider, ['paykickstart', 'shopify'], true) ? 'ignored' : 'refused'];
                }
            }
        }
        $checked = Property::exhaust(
            'an event word reads as its kind, and the kind has its transaction',
            $domain,
            static function (array $case): void {
                [$provider, $word, $must] = $case;
                try {
                    $read = self::readEvent($provider, $word);
                } catch (Refusal $refusal) {
                    self::assertSame('refused', $must, 'refused: ' . $refusal->getMessage());
                    self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);

                    return;
                }
                // PayKickstart and Zaxaa trim every field they read, so a padded word is the word.
                $must = in_array($provider, ['paykickstart', 'zaxaa'], true) && isset(self::EVENTS[$provider][trim($word)])
                    ? self::EVENTS[$provider][trim($word)]
                    : $must;
                self::assertSame($must, $read->kind->value);
                if ($read->kind->records()) {
                    self::assertNotNull($read->transactionId, 'a sale has its transaction id');
                    self::assertNotNull($read->amount, 'a sale has its amount');
                    self::assertNull($read->originalTransactionId);
                } elseif ($read->kind->reverses()) {
                    self::assertNotNull($read->originalTransactionId, 'a reversal names the sale it takes back');
                } else {
                    self::assertNull($read->amount, 'an event that records nothing carries no amount');
                    self::assertNull($read->clickId, 'an event that records nothing names no click');
                }
            }
        );
        self::assertSame(count($domain), $checked);
        self::assertGreaterThan(80, $checked);
    }

    /** The table above lists every type ClickBankAdapter reads, so a type added there is added here. */
    public function testTheClickBankTableIsTheAdaptersOwn(): void
    {
        $types = (new \ReflectionClassConstant(ClickBankAdapter::class, 'TYPES'))->getValue();
        self::assertIsArray($types);
        $own = array_map(static fn (NotificationKind $kind): string => $kind->value, $types);
        ksort($own);
        $listed = self::EVENTS['clickbank'];
        ksort($listed);
        self::assertSame($listed, $own);
    }
}
