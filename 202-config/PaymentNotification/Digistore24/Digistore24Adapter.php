<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Digistore24;

use Prosper202\Click\ClickRef;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\AnswersWithItsOwnStatus;
use Prosper202\PaymentNotification\ClickField;
use Prosper202\PaymentNotification\FindsReversedSalesByTransactionId;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\KeepsPaymentReferences;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PaymentReference;
use Prosper202\PaymentNotification\PaymentReferences;
use Prosper202\PaymentNotification\ProviderAdapter;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Response;
use Prosper202\PaymentNotification\SealedSecrets;
use Prosper202\PaymentNotification\Verification;

/**
 * Digistore24's generic IPN: a form post whose sha_sign is made with the
 * passphrase the seller chose (Digistore24Passphrase).
 *
 * on_payment is recorded under its transaction_id at transaction_amount,
 * what the buyer paid; an order's later payments (pay_sequence_no above 1)
 * are rebills. on_refund and on_chargeback carry a transaction_id of their
 * own and name the payment by payment_id, or the order and the payment's
 * place in it, so which sale each stands for is kept when it is paid
 * (PaymentReferences). The click comes back in custom, from
 * ?custom=[[subid]] on the order form's link. transaction_processed_at
 * states no time zone, so a row is dated when its notification arrives.
 *
 * Digistore24 reads the answer's text: "OK" ends the delivery, anything else
 * is sent again for ten days (SAID).
 */
final class Digistore24Adapter implements
    ProviderAdapter,
    AnswersWithItsOwnStatus,
    FindsReversedSalesByTransactionId,
    KeepsPaymentReferences
{
    /** The answer that ends a delivery. */
    public const SAID = 'OK';

    /** decimal(11,5); a refund may be stated with a minus. */
    private const AMOUNT = '/^-?(\d{1,6}(?:\.\d{1,5})?)$/D';

    private const ID = '/^[\x21-\x7E]{1,64}$/D';

    private readonly SealedSecrets $sealed;

    /** @var list<int> the accounts whose passphrase verified it */
    private array $accounts = [];

    /** @var list<PaymentReference> */
    private array $references = [];

    /** @param \mysqli|null $db where the sale a refund takes back is looked up (null: not looked up) */
    public function __construct(private readonly ?\mysqli $db = null)
    {
        $this->sealed = new SealedSecrets(
            Digistore24Passphrase::NAME,
            'Digistore24',
            Digistore24Passphrase::stored(...)
        );
    }

    public function name(): string
    {
        return 'Digistore24';
    }

    public function source(): ConversionSource
    {
        return ConversionSource::DIGISTORE24;
    }

    public function signatureField(): string
    {
        return 'sha_sign';
    }

    public function clickField(): ClickField
    {
        return new ClickField('custom', 'the Digistore24 order form link', '?custom=[[subid]]');
    }

    public function storedSecrets(Connection $conn): array
    {
        return $this->sealed->all($conn, time());
    }

    public function verify(InboundRequest $request, array $secrets): ?Verification
    {
        $this->accounts = [];
        if ($request->fields === []) {
            throw self::malformed('The notification has no form fields: Digistore24\'s generic IPN is a form post.'
                . ' Choose the type Generic for the IPN connection.');
        }
        $fields = [];
        foreach ($request->fields as $name => $value) {
            if (!is_string($value)) {
                throw self::malformed('A field arrived as a list; Digistore24 sends each as one value.');
            }
            $fields[$name] = $value;
        }
        $signature = $fields['sha_sign'] ?? '';
        if ($signature === '') {
            throw Refusal::of(
                OutcomeKind::UNVERIFIED,
                'The notification carries no sha_sign, so it cannot be verified; nothing was recorded. Enter the SHA'
                . ' passphrase in the IPN connection in Digistore24, the same as in Prosper202.'
            );
        }
        $verification = $this->sealed->verifiedBy($secrets, static fn (string $passphrase): bool =>
            hash_equals(Digistore24Passphrase::sign($fields, $passphrase), strtoupper($signature)));
        $this->accounts = $verification?->accounts() ?? [];

        return $verification;
    }

    public function parse(InboundRequest $request): Notification
    {
        $this->references = [];
        $fields = $request->fields;
        $event = self::text($fields, 'event') ?? throw self::malformed('The notification carries no event.');
        $shown = self::shown($event);
        $mode = self::text($fields, 'api_mode');
        if ($mode !== null && $mode !== 'live' && $mode !== 'test') {
            throw self::malformed('api_mode is "' . self::shown($mode) . '"; Digistore24 sends live or test.');
        }
        if ($event === 'connection_test' || $mode === 'test') {
            return new Notification(NotificationKind::TEST, $shown);
        }

        return match ($event) {
            'on_payment' => $this->payment($fields, $shown),
            'on_refund' => $this->takenBack($fields, $shown, NotificationKind::REFUND),
            'on_chargeback' => $this->takenBack($fields, $shown, NotificationKind::CHARGEBACK),
            default => new Notification(NotificationKind::IGNORED, $shown),
        };
    }

    public function paymentReferences(): array
    {
        return $this->references;
    }

    /** 200 ("OK") for a refusal a retry cannot change, which the inbound log still lists as refused. */
    public function deliveryStatus(OutcomeKind $kind): int
    {
        $status = Response::status($kind);

        return in_array($status, [400, 404, 409, 415, 422], true) ? 200 : $status;
    }

    public function refusedReading(InboundRequest $request): array
    {
        $event = $request->fields['event'] ?? null;
        $id = $request->fields['transaction_id'] ?? null;

        return [
            'type' => is_string($event) && trim($event) !== '' ? self::shown(trim($event)) : null,
            'receipt' => is_string($id) && preg_match(self::ID, $id) === 1 ? $id : null,
        ];
    }

    public function sample(#[\SensitiveParameter] string $secret, int $clickId, int $now): InboundRequest
    {
        $fields = [
            'event' => 'on_payment',
            'api_mode' => 'live',
            'order_id' => 'P202TEST' . $now,
            'payment_id' => 'P202TEST' . $now,
            'product_id' => '1',
            'pay_sequence_no' => '0',
            'transaction_id' => 'P202TEST' . $now,
            'transaction_amount' => '1.00',
            'transaction_currency' => 'EUR',
            'custom' => (string) $clickId,
        ];
        $fields['sha_sign'] = Digistore24Passphrase::sign($fields, $secret);

        return new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields);
    }

    /** @param array<array-key, mixed> $fields */
    private function payment(array $fields, string $event): Notification
    {
        $id = self::id($fields, 'transaction_id', $event);
        $order = self::id($fields, 'order_id', $event);
        $sequence = self::sequence($fields);
        $click = self::click($fields);
        foreach (self::namesOf($fields, $event) as $reference) {
            $this->references[] = PaymentReference::ofSale($reference, $id);
        }
        if ($click !== null) {
            $this->references[] = PaymentReference::ofClick('order:' . $order, $click);
        } elseif ($sequence > 1) {
            $click = $this->kept()?->click($this->accounts, $this->source(), 'order:' . $order);
        }
        $amount = self::amount($fields, $event);
        if (preg_match('/^0+(?:\.0+)?$/D', $amount) === 1) {
            return new Notification(NotificationKind::IGNORED, $event . ' (nothing was paid)');
        }

        return new Notification(
            $sequence > 1 ? NotificationKind::REBILL : NotificationKind::SALE,
            $event,
            $id,
            null,
            $amount,
            self::currency($fields),
            $click
        );
    }

    /** @param array<array-key, mixed> $fields */
    private function takenBack(array $fields, string $event, NotificationKind $kind): Notification
    {
        $id = self::id($fields, 'transaction_id', $event);
        $names = self::namesOf($fields, $event);
        $amount = self::amount($fields, $event);
        if (preg_match('/^0+(?:\.0+)?$/D', $amount) === 1) {
            return new Notification(NotificationKind::IGNORED, $event . ' (no money returned)');
        }

        return new Notification(
            $kind,
            $event,
            $id,
            // Its payment is not on file under any other name: the answer then says there is no sale under it.
            $this->kept()?->sale($this->accounts, $this->source(), $names) ?? self::id($fields, 'payment_id', $event),
            $amount,
            self::currency($fields)
        );
    }

    /**
     * What a payment, and a refund of it, name it by: its payment id, and its
     * place among the order's payments. One order sends a notification for
     * each of its products, so both carry the product.
     *
     * @param array<array-key, mixed> $fields
     * @return non-empty-list<string>
     */
    private static function namesOf(array $fields, string $event): array
    {
        $product = self::text($fields, 'product_id');
        if ($product === null || preg_match('/^\d{1,20}$/D', $product) !== 1) {
            throw self::malformed('The ' . $event . ' notification carries no product_id that is a number.');
        }

        // Every part after the first is digits, so the last colons end the first part.
        return [
            'payment:' . self::id($fields, 'payment_id', $event) . ':' . $product,
            'payment-of:' . self::id($fields, 'order_id', $event) . ':' . $product . ':' . self::sequence($fields),
        ];
    }

    /** @param array<array-key, mixed> $fields */
    private static function sequence(array $fields): int
    {
        $sequence = self::text($fields, 'pay_sequence_no') ?? '0';
        if (preg_match('/^\d{1,9}$/D', $sequence) !== 1) {
            throw self::malformed('pay_sequence_no is "' . self::shown($sequence) . '", which is not a whole number.');
        }

        return (int) $sequence;
    }

    /** @param array<array-key, mixed> $fields */
    private static function click(array $fields): ?ClickRef
    {
        $custom = self::text($fields, 'custom');
        if ($custom === null) {
            return null;
        }

        return ClickRef::parse($custom) ?? throw self::malformed(
            'custom is "' . self::shown($custom) . '", which is not a click id. The order form link carries'
            . ' ?custom=[[subid]], which a Prosper202 tracker fills with the click id; send buyers through the tracker.'
        );
    }

    /** @param array<array-key, mixed> $fields */
    private static function amount(array $fields, string $event): string
    {
        $amount = self::text($fields, 'transaction_amount');
        if ($amount === null) {
            throw self::malformed('The ' . $event . ' notification carries no transaction_amount.');
        }
        if (
            preg_match(self::AMOUNT, $amount, $m) !== 1
            || ($event === 'on_payment' && $amount[0] === '-')
        ) {
            throw self::malformed('transaction_amount is "' . self::shown($amount) . '"; an amount is an exact decimal'
                . ' such as 97.00, at most 999999.99999.');
        }

        return $m[1];
    }

    /** @param array<array-key, mixed> $fields */
    private static function currency(array $fields): string
    {
        $currency = self::text($fields, 'transaction_currency');
        if ($currency === null || preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
            throw self::malformed('transaction_currency is "' . self::shown($currency ?? '')
                . '"; Digistore24 sends three letters (EUR).');
        }

        return strtoupper($currency);
    }

    /** @param array<array-key, mixed> $fields */
    private static function id(array $fields, string $name, string $event): string
    {
        $value = self::text($fields, $name);
        if ($value === null || preg_match(self::ID, $value) !== 1) {
            throw self::malformed('The ' . $event . ' notification carries no ' . $name . ' that is a Digistore24 id.');
        }

        return $value;
    }

    /**
     * A field's value, trimmed, or null when it is absent or empty.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function text(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? '';
        if (!is_string($value)) {
            throw self::malformed($name . ' arrived as a list; Digistore24 sends it as one value.');
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function kept(): ?PaymentReferences
    {
        return $this->db === null || $this->accounts === [] ? null : new PaymentReferences(new Connection($this->db));
    }

    /** A value of the request as an answer or the log may show it. */
    private static function shown(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 64);
    }

    private static function malformed(string $message): Refusal
    {
        return Refusal::of(OutcomeKind::MALFORMED, $message);
    }
}
