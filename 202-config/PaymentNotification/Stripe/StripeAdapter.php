<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Stripe;

use Prosper202\Click\ClickRef;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\AnswersWithItsOwnStatus;
use Prosper202\PaymentNotification\ClickField;
use Prosper202\PaymentNotification\DescribesIgnoredNotifications;
use Prosper202\PaymentNotification\FindsReversedSalesByTransactionId;
use Prosper202\PaymentNotification\HeldNotifications;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\KeepsPaymentReferences;
use Prosper202\PaymentNotification\NotesHowItReadTheRequest;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PaymentReference;
use Prosper202\PaymentNotification\PaymentReferences;
use Prosper202\PaymentNotification\ProviderAdapter;
use Prosper202\PaymentNotification\ProviderSaleLookup;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Response;
use Prosper202\PaymentNotification\SealedSecrets;
use Prosper202\PaymentNotification\Verification;

/**
 * Stripe's webhooks (docs.stripe.com/webhooks): a JSON event signed in
 * Stripe-Signature with the endpoint's signing secret (StripeWebhookSecrets).
 *
 * A one-time Checkout payment is recorded under its PaymentIntent, and each
 * payment of a subscription under its invoice, at what the buyer paid, tax
 * included. The click is the Payment Link's client_reference_id, which
 * carries it after CLICK_PREFIX (sellers put ids of their own there, and a
 * number of theirs is not a click), or metadata.t202subid on an object the
 * seller's own code makes. A renewal names its subscription and a refund its
 * payment, so what each stands for is kept (PaymentReferences). Stripe does
 * not promise an order: whichever of the checkout and its first invoice
 * comes first records the sale, and the other is its duplicate.
 *
 * A refund takes back what it returned once it has succeeded, and a dispute
 * once Stripe has withdrawn the money; a refund that fails and a dispute
 * that is won put the sale back. A test-mode event records nothing.
 */
final class StripeAdapter implements
    ProviderAdapter,
    AnswersWithItsOwnStatus,
    DescribesIgnoredNotifications,
    FindsReversedSalesByTransactionId,
    KeepsPaymentReferences,
    NotesHowItReadTheRequest
{
    public const SIGNATURE_HEADER = 'Stripe-Signature';

    /** What marks a client_reference_id as a click of Prosper202's. */
    public const CLICK_PREFIX = 'p202_';

    /** The metadata key the seller's own code names the click in. */
    private const METADATA = 't202subid';

    /** How old a signature may be: what Stripe's own libraries allow. Each retry is signed again. */
    private const TOLERANCE = 300;

    /** How long after a refund whose sale is not on file it is answered 404, inside Stripe's retries. */
    public const RETRY_WINDOW = 3600;

    /** Before the id of a refund or dispute that was undone. */
    private const UNDONE = 'undone:';

    private const ID = '/^[A-Za-z0-9_]{1,255}$/D';

    /** decimal(11,5) */
    private const MOST = '/^\d{1,6}(?:\.\d+)?$/D';

    private const CHECKOUT = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];
    private const REFUND = ['refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated'];

    private readonly SealedSecrets $sealed;

    private ?InboundRequest $verified = null;

    /** @var list<int> the accounts whose secret verified it */
    private array $accounts = [];

    /** @var list<PaymentReference> */
    private array $references = [];

    /** @var array<string, string> */
    private array $logged = [];

    /** When the refund or dispute parse() read happened, or null when it read none. */
    private ?int $takenBackAt = null;

    /**
     * @param \mysqli|null $db where what an id stands for is looked up (null: not looked up)
     * @param int|null $now null: the clock's
     */
    public function __construct(private readonly ?\mysqli $db = null, private readonly ?int $now = null)
    {
        $this->sealed = new SealedSecrets(StripeWebhookSecrets::NAME, 'Stripe', StripeWebhookSecrets::stored(...));
    }

    public function name(): string
    {
        return 'Stripe';
    }

    public function source(): ConversionSource
    {
        return ConversionSource::STRIPE;
    }

    public function signatureField(): string
    {
        return self::SIGNATURE_HEADER . ' header';
    }

    public function clickField(): ClickField
    {
        return new ClickField(
            'client_reference_id starting with ' . self::CLICK_PREFIX,
            'the Payment Link',
            'client_reference_id=' . self::CLICK_PREFIX . ClickField::TOKEN
        );
    }

    public function storedSecrets(Connection $conn): array
    {
        return $this->sealed->all($conn, $this->now());
    }

    public function verify(InboundRequest $request, array $secrets): ?Verification
    {
        $header = trim((string) $request->header(self::SIGNATURE_HEADER));
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$scheme, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($scheme === 't' && preg_match('/^[1-9]\d{0,10}$/D', $value) === 1) {
                $time = (int) $value;
            } elseif ($scheme === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($time === null || $signatures === []) {
            throw Refusal::of(
                OutcomeKind::UNVERIFIED,
                'The webhook carries no ' . self::SIGNATURE_HEADER . ' header with a time and a v1 signature, so it'
                . ' cannot be verified; nothing was recorded.'
            );
        }
        $signed = $time . '.' . $request->body;
        $verification = $this->sealed->verifiedBy($secrets, static function (string $secret) use (
            $signed,
            $signatures
        ): bool {
            $expected = hash_hmac('sha256', $signed, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }

            return false;
        });
        if ($verification === null) {
            return null;
        }
        if ($time < $this->now() - self::TOLERANCE) {
            throw Refusal::of(
                OutcomeKind::UNVERIFIED,
                'The webhook was signed at ' . gmdate('Y-m-d\TH:i:s\Z', $time) . ', more than '
                . intdiv(self::TOLERANCE, 60) . ' minutes ago by this server\'s clock ('
                . gmdate('Y-m-d\TH:i:s\Z', $this->now()) . '), so it may be a copy sent again; nothing was recorded.'
                . ' Stripe signs each retry anew: if every webhook is refused so, set the server\'s clock.'
            );
        }
        $this->verified = $request;
        $this->accounts = $verification->accounts();

        return $verification;
    }

    /** What Stripe sends in Stripe-Signature for a body signed at a time with a secret. */
    public static function sign(string $body, #[\SensitiveParameter] string $secret, int $time): string
    {
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
    }

    public function parse(InboundRequest $request): Notification
    {
        if ($request !== $this->verified) {
            throw new \LogicException('StripeAdapter::parse() reads the request verify() verified');
        }
        $this->references = [];
        $this->logged = [];
        $this->takenBackAt = null;
        $event = self::decoded($request);
        if (($event['object'] ?? null) === 'v2.core.event') {
            throw self::malformed('This is one of Stripe\'s thin events, which name an object and do not carry it. Set'
                . ' the webhook endpoint\'s payload style to Snapshot.');
        }
        $type = $event['type'] ?? null;
        $object = is_array($event['data'] ?? null) ? ($event['data']['object'] ?? null) : null;
        if (!is_string($type) || $type === '' || !is_array($object)) {
            throw self::malformed('The webhook\'s body is not a Stripe event: it carries no type or no data.object.');
        }
        $shown = self::shown($type);
        $this->logged = array_filter(['type' => $shown, 'event_id' => self::idOf($event['id'] ?? null) ?? '']);
        $live = $event['livemode'] ?? null;
        if (!is_bool($live)) {
            throw self::malformed('livemode is not true or false; Stripe sends it as a JSON boolean.');
        }
        if (!$live) {
            return new Notification(NotificationKind::TEST, $shown);
        }
        $at = self::time($event['created'] ?? null, 'created');

        return match (true) {
            in_array($type, self::CHECKOUT, true) => $this->checkout($object, $shown, $at),
            $type === 'invoice.paid' => $this->invoice($object, $shown, $at),
            $type === 'invoice_payment.paid' => $this->invoicePayment($object, $shown),
            $type === 'payment_intent.succeeded' => self::paymentIntent($object, $shown, $at),
            in_array($type, self::REFUND, true) => $this->refund($object, $shown, $at),
            $type === 'charge.dispute.funds_withdrawn' => $this->dispute($object, $shown, $at, false),
            $type === 'charge.dispute.funds_reinstated' => $this->dispute($object, $shown, $at, true),
            default => new Notification(NotificationKind::IGNORED, $shown),
        };
    }

    public function paymentReferences(): array
    {
        return $this->references;
    }

    /**
     * The status Stripe is answered with: 200 for a refusal a retry cannot
     * change, which the body and the inbound log still call one, since Stripe
     * retries any other answer for three days. A refund or dispute whose sale
     * is not on file is a 404 for RETRY_WINDOW: the sale's own webhook may
     * still be on its way.
     */
    public function deliveryStatus(OutcomeKind $kind): int
    {
        $status = Response::status($kind);
        if (
            in_array(
                $kind,
                [OutcomeKind::NOTHING_TO_REVERSE, OutcomeKind::NO_CLICK],
                true
            ) && $this->takenBackAt !== null
            && $this->now() - $this->takenBackAt < self::RETRY_WINDOW
        ) {
            return 404;
        }

        return in_array($status, [400, 404, 409, 415, 422], true) ? 200 : $status;
    }

    public function ignoredNote(InboundRequest $request): string
    {
        return match ($this->logged['type'] ?? '') {
            'charge.refunded' => ' Send refund.created and refund.updated for refunds: this one does not say which'
                . ' refund it is.',
            'charge.dispute.created' => ' The dispute is recorded when Stripe withdraws the money'
                . ' (charge.dispute.funds_withdrawn).',
            'invoice.payment_succeeded' => ' Send invoice.paid for subscription payments.',
            default => '',
        };
    }

    public function readingNote(): string
    {
        return '';
    }

    public function logFields(): array
    {
        return $this->logged;
    }

    public function refusedReading(InboundRequest $request): array
    {
        $event = json_decode($request->body, true, 64, JSON_BIGINT_AS_STRING);
        $type = is_array($event) ? ($event['type'] ?? null) : null;
        $object = is_array($event) && is_array($event['data'] ?? null) ? ($event['data']['object'] ?? null) : null;

        return [
            'type' => is_string($type) && $type !== '' ? self::shown($type) : null,
            'receipt' => self::idOf($object),
        ];
    }

    public function sample(#[\SensitiveParameter] string $secret, int $clickId, int $now): InboundRequest
    {
        $body = json_encode([
            'id' => 'evt_P202TEST' . $now,
            'object' => 'event',
            'type' => self::CHECKOUT[0],
            'created' => $now,
            'livemode' => true,
            'data' => ['object' => [
                'id' => 'cs_P202TEST' . $now,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'payment_intent' => 'P202TEST' . $now,
                'client_reference_id' => self::CLICK_PREFIX . $clickId,
                'amount_total' => 100,
                'currency' => 'usd',
            ]],
        ], JSON_THROW_ON_ERROR);

        return new InboundRequest('POST', 'application/json', [], body: $body, headers: [
            strtolower(self::SIGNATURE_HEADER) => self::sign($body, $secret, $now),
        ]);
    }

    /** @param array<array-key, mixed> $session */
    private function checkout(array $session, string $event, ?int $at): Notification
    {
        $mode = $session['mode'] ?? null;
        if ($mode !== 'payment' && $mode !== 'subscription') {
            return new Notification(NotificationKind::IGNORED, $event);
        }
        $click = self::clickOf($session, true);
        if ($mode === 'subscription' && $click !== null) {
            // Kept whatever was paid now: after a free trial the first payment is a renewal's.
            $this->references[] = PaymentReference::ofClick(
                self::id($session['subscription'] ?? null, 'subscription', $event),
                $click
            );
        }
        $status = $session['payment_status'] ?? null;
        if ($status !== 'paid') {
            return new Notification(NotificationKind::IGNORED, $event . ' (nothing paid yet: '
                . (is_string($status) ? self::shown($status) : 'no payment_status') . ')');
        }
        [$amount, $currency] = self::money($session, 'amount_total', $event);
        if ($amount === null) {
            return self::nothingPaid($event);
        }

        return new Notification(
            NotificationKind::SALE,
            $event,
            $mode === 'payment'
                ? self::id($session['payment_intent'] ?? null, 'payment_intent', $event)
                : self::id($session['invoice'] ?? null, 'invoice', $event),
            null,
            $amount,
            $currency,
            $click,
            $at
        );
    }

    /**
     * A subscription's payment. An invoice of any other kind is left alone:
     * the one a one-time checkout makes is that checkout's sale.
     *
     * @param array<array-key, mixed> $invoice
     */
    private function invoice(array $invoice, string $event, ?int $at): Notification
    {
        $parent = is_array($invoice['parent'] ?? null) ? $invoice['parent'] : [];
        $details = is_array($parent['subscription_details'] ?? null) ? $parent['subscription_details'] : [];
        // Before API version 2025-03-31 the invoice named its subscription, payment and charge itself.
        $subscription = self::idOf($details['subscription'] ?? null) ?? self::idOf($invoice['subscription'] ?? null);
        if ($subscription === null) {
            return new Notification(NotificationKind::IGNORED, $event . ' (not a subscription\'s)');
        }
        $id = self::id($invoice, 'id', $event);
        foreach (['payment_intent', 'charge'] as $field) {
            $payment = self::idOf($invoice[$field] ?? null);
            if ($payment !== null) {
                $this->references[] = PaymentReference::ofSale($payment, $id);
            }
        }
        [$amount, $currency] = self::money($invoice, 'amount_paid', $event);
        if ($amount === null) {
            return self::nothingPaid($event);
        }
        $older = is_array($invoice['subscription_details'] ?? null) ? $invoice['subscription_details'] : [];
        $click = self::clickOf($details, false) ?? self::clickOf($older, false) ?? self::clickOf($invoice, false)
            ?? $this->kept()?->click($this->accounts, $this->source(), $subscription);
        $paidAt = is_array($invoice['status_transitions'] ?? null) ? (
            $invoice['status_transitions']['paid_at']
            ?? null
        ) : null;

        return new Notification(
            ($invoice['billing_reason'] ?? null) === 'subscription_create'
                ? NotificationKind::SALE
                : NotificationKind::REBILL,
            $event,
            $id,
            null,
            $amount,
            $currency,
            $click,
            self::time($paidAt, 'paid_at') ?? $at
        );
    }

    /**
     * Which payment paid an invoice, which newer invoices do not say: a
     * refund names the payment. It is no sale of its own.
     *
     * @param array<array-key, mixed> $object
     */
    private function invoicePayment(array $object, string $event): Notification
    {
        $payment = is_array($object['payment'] ?? null) ? $object['payment'] : [];
        $invoice = self::idOf($object['invoice'] ?? null);
        foreach (['payment_intent', 'charge'] as $field) {
            $paid = self::idOf($payment[$field] ?? null);
            if ($paid !== null && $invoice !== null) {
                $this->references[] = PaymentReference::ofSale($paid, $invoice);
            }
        }

        return new Notification(NotificationKind::IGNORED, $event);
    }

    /**
     * A payment the seller's own code makes, when it names a click. One that
     * names none is a checkout's or an invoice's as often as not, which are
     * read from their own events.
     *
     * @param array<array-key, mixed> $payment
     */
    private static function paymentIntent(array $payment, string $event, ?int $at): Notification
    {
        $click = self::clickOf($payment, false);
        if ($click === null || self::idOf($payment['invoice'] ?? null) !== null) {
            return new Notification(NotificationKind::IGNORED, $event);
        }
        [$amount, $currency] = self::money($payment, 'amount_received', $event);

        return $amount === null ? self::nothingPaid($event) : new Notification(
            NotificationKind::SALE,
            $event,
            self::id($payment, 'id', $event),
            null,
            $amount,
            $currency,
            $click,
            $at
        );
    }

    /** @param array<array-key, mixed> $refund */
    private function refund(array $refund, string $event, ?int $at): Notification
    {
        $status = $refund['status'] ?? null;
        $kind = match ($status) {
            'succeeded' => NotificationKind::REFUND,
            'failed', 'canceled' => NotificationKind::RESTORED,
            'pending', 'requires_action' => null,
            default => throw self::malformed('The refund\'s status is not one Stripe documents.'),
        };
        if ($kind === null) {
            return new Notification(
                NotificationKind::IGNORED,
                $event . ' (' . $status . '; it is recorded when it succeeds)'
            );
        }

        return $this->takenBack($refund, $kind, $event, self::time($refund['created'] ?? null, 'created') ?? $at);
    }

    /** @param array<array-key, mixed> $dispute */
    private function dispute(array $dispute, string $event, ?int $at, bool $won): Notification
    {
        return $this->takenBack(
            $dispute,
            $won ? NotificationKind::RESTORED : NotificationKind::CHARGEBACK,
            $event,
            $at
        );
    }

    /** @param array<array-key, mixed> $object a refund or a dispute, which name their payment alike */
    private function takenBack(array $object, NotificationKind $kind, string $event, ?int $at): Notification
    {
        $payments = array_values(array_filter([
            self::idOf($object['payment_intent'] ?? null),
            self::idOf($object['charge'] ?? null),
        ]));
        if ($payments === []) {
            throw self::malformed(
                'The '
                . $event
                . ' webhook names neither the payment_intent nor the charge it takes back.'
            );
        }
        $id = self::id($object, 'id', $event);
        $sale = $this->saleOf($payments);
        if ($kind === NotificationKind::RESTORED) {
            // Kept, so the refund it undoes does not count when it is delivered after this.
            $this->references[] = PaymentReference::ofSale(self::UNDONE . $id, $sale);

            return new Notification($kind, $event, $id, $sale, occurredAt: $at);
        }
        if ($this->kept()?->sale($this->accounts, $this->source(), [self::UNDONE . $id]) !== null) {
            return new Notification(NotificationKind::IGNORED, $event . ' (undone since)');
        }
        [$amount, $currency] = self::money($object, 'amount', $event);
        if ($amount === null) {
            return new Notification(NotificationKind::IGNORED, $event . ' (no money returned)');
        }
        $this->takenBackAt = $at ?? $this->now();

        return new Notification($kind, $event, $id, $sale, $amount, $currency, null, $at);
    }

    /**
     * The transaction id the payment's sale is recorded under: its invoice's
     * for a subscription, else its own. A one-time checkout can make an
     * invoice too, so where the sale is on file decides.
     *
     * @param non-empty-list<string> $payments the payment's ids
     */
    private function saleOf(array $payments): string
    {
        $invoice = $this->kept()?->sale($this->accounts, $this->source(), $payments);
        if ($invoice === null || $this->db === null) {
            return $payments[0];
        }
        $held = new HeldNotifications($this->db);
        foreach ([$invoice, ...$payments] as $id) {
            if (
                ProviderSaleLookup::find(new Connection($this->db), $this->source(), $this->accounts, [$id]) !== []
                || $held->salesUnder($this->accounts, $this->source()->value, $id) !== []
            ) {
                return $id;
            }
        }

        return $invoice;
    }

    private static function nothingPaid(string $event): Notification
    {
        return new Notification(NotificationKind::IGNORED, $event . ' (nothing was paid)');
    }

    private function kept(): ?PaymentReferences
    {
        return $this->db === null || $this->accounts === [] ? null : new PaymentReferences(new Connection($this->db));
    }

    /**
     * The click an object names: its metadata's t202subid, or a session's
     * client_reference_id that starts with CLICK_PREFIX. Any other reference
     * is the seller's own.
     *
     * @param array<array-key, mixed> $object
     */
    private static function clickOf(array $object, bool $session): ?ClickRef
    {
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $value = $metadata[self::METADATA] ?? null;
        $field = 'metadata.' . self::METADATA;
        if ($value === null || $value === '') {
            $reference = $session ? ($object['client_reference_id'] ?? null) : null;
            if (!is_string($reference) || !str_starts_with($reference, self::CLICK_PREFIX)) {
                return null;
            }
            $value = substr($reference, strlen(self::CLICK_PREFIX));
            $field = 'client_reference_id';
        }
        $click = ClickRef::parse(is_string($value) ? trim($value) : $value);
        if ($click === null) {
            throw self::malformed($field . ' is "' . self::shown(is_scalar($value) ? (string) $value : gettype($value))
                . '"' . (
                    $field === 'client_reference_id'
                    ? ' after '
                    . self::CLICK_PREFIX
                    : ''
                ) . ', which is not a click'
                . ' id. The Payment Link carries client_reference_id=' . self::CLICK_PREFIX . '[[subid]], which a'
                . ' Prosper202 tracker fills with the click id; send buyers through the tracker.');
        }

        return $click;
    }

    /**
     * An object's amount in its currency's units, null for none, and the currency.
     *
     * @param array<array-key, mixed> $object
     * @return array{?string, string}
     */
    private static function money(array $object, string $field, string $event): array
    {
        $amount = $object[$field] ?? null;
        $currency = $object['currency'] ?? null;
        if (!is_int($amount) || $amount < 0) {
            throw self::malformed('The ' . $event . ' webhook\'s ' . $field . ' is not a whole number of the'
                . ' currency\'s smallest unit, which Stripe states every amount in.');
        }
        if (!is_string($currency) || preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
            throw self::malformed('The ' . $event . ' webhook\'s currency is not an ISO 4217 code such as usd.');
        }
        $currency = strtoupper($currency);
        if ($amount === 0) {
            return [null, $currency];
        }
        $decimal = StripeAmount::decimal($amount, $currency);
        if (preg_match(self::MOST, $decimal) !== 1) {
            throw self::malformed(
                'The amount is '
                . $decimal
                . ' '
                . $currency
                . '; a conversion holds at most 999999.99.'
            );
        }

        return [$decimal, $currency];
    }

    /** The id Stripe names an object by, alone or expanded into the object; null when it names none. */
    private static function idOf(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return is_string($id) && preg_match(self::ID, $id) === 1 ? $id : null;
    }

    private static function id(mixed $value, string $field, string $event): string
    {
        return self::idOf($value) ?? throw self::malformed('The ' . $event . ' webhook carries no ' . $field
            . ' that is a Stripe id.');
    }

    private static function time(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value <= 0 || $value > Notification::LAST_TIME) {
            throw self::malformed($field . ' is not a Unix time, which Stripe states every time in.');
        }

        return $value;
    }

    /** @return array<array-key, mixed> */
    private static function decoded(InboundRequest $request): array
    {
        $event = json_decode($request->body, true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($event) || array_is_list($event)) {
            throw self::malformed('The webhook\'s body is not a JSON object.');
        }

        return $event;
    }

    private function now(): int
    {
        return $this->now ?? time();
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
