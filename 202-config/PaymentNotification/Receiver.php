<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Prosper202\Database\Connection;
use Prosper202\Database\SchemaVersion;
use Prosper202\InboundLog\Entry;
use Prosper202\InboundLog\InboundLog;
use Prosper202\InboundLog\Redactor;
use Prosper202\Integrations\Registry;
use Prosper202\PaymentNotification\Shopify\SettlementCoordinator;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;

/**
 * One notification endpoint's work, for any provider: refuse what is not
 * a POST, verify the request against every account's stored secrets before
 * anything reads it as a notification, process it, and log one line saying
 * what became of it, in the server log and the inbound log (InboundLog).
 * Nothing else is written before the signature verifies.
 *
 * A failure while the files are deployed and the upgrade has not run says
 * so (a 503 naming the upgrade), as the API's answers do: the older schema
 * is the likely cause, and the provider's retry will land once it has run.
 */
final class Receiver
{
    public function __construct(
        private readonly ProviderAdapter $provider,
        private readonly \mysqli $db,
        private readonly ?InboundLog $inboundLog = null,
    ) {
    }

    /** @var list<int> the accounts whose stored secret verified the request, for the log line */
    private array $verifiedFor = [];

    /** @var array{type: ?string, receipt: ?string} what the adapter read of a verified request it refused */
    private array $refused = ['type' => null, 'receipt' => null];

    public function receive(InboundRequest $request): Outcome
    {
        $this->verifiedFor = [];
        $this->refused = ['type' => null, 'receipt' => null];
        [$outcome, $notification] = $this->decide($request);
        $logFields = [];
        if ($this->provider instanceof NotesHowItReadTheRequest) {
            $logFields = $this->provider->logFields();
            $note = $notification !== null && ($notification->kind->records() || $notification->kind->reverses())
                ? $this->provider->readingNote() : '';
            if ($note !== '') {
                $outcome = new Outcome(
                    $outcome->kind,
                    $outcome->message . $note,
                    $outcome->conversionId,
                    $outcome->accountId
                );
            }
        }
        if ($outcome->kind === OutcomeKind::FAILED) {
            require_once dirname(__DIR__) . '/version.php';
            $pending = SchemaVersion::pendingUpgrade($this->db, \PROSPER202_VERSION);
            if ($pending !== null) {
                $outcome = new Outcome(OutcomeKind::UPGRADE_PENDING, 'Nothing was recorded: ' . $pending
                    . ' Send it again once it has run.');
            }
        }
        if ($outcome->accountId === null && count($this->verifiedFor) === 1) {
            // One that names no click, or none of the account's: its account finds it in its own inbound log.
            $outcome = new Outcome($outcome->kind, $outcome->message, $outcome->conversionId, $this->verifiedFor[0]);
        }
        error_log($this->logLine($request, $outcome, $notification));
        try {
            $endpoint = $this->provider->source()->value;
            ($this->inboundLog ?? new InboundLog($this->db))->append(new Entry(
                $endpoint,
                $request->method !== '' ? $request->method : 'GET',
                $this->status($outcome),
                $outcome->kind->value,
                $outcome->message,
                $outcome->accountId ?? 0,
                $notification?->clickId,
                $outcome->conversionId,
                $notification?->transactionId ?? $this->refused['receipt'],
                ($this->provider instanceof ShopifyAdapter ? ShopifyAdapter::logged($request) : [])
                    + $logFields + Redactor::fields($request->fields, $endpoint),
            ));
        } catch (\Throwable $e) {
            error_log($this->provider->name() . ' notification: the inbound log could not be written: ' . $e->getMessage());
        }

        return $outcome;
    }

    /** The status the provider is answered with, which the log line names too. */
    public function status(Outcome $outcome): int
    {
        return $this->provider instanceof AnswersWithItsOwnStatus
            ? $this->provider->deliveryStatus($outcome->kind)
            : Response::status($outcome->kind);
    }

    /** @return array{0: Outcome, 1: ?Notification} */
    private function decide(InboundRequest $request): array
    {
        $name = $this->provider->name();
        if ($request->method !== 'POST') {
            return [new Outcome(
                OutcomeKind::METHOD_NOT_ALLOWED,
                'This URL takes ' . $name . '\'s notifications, which arrive as a POST.'
            ), null];
        }
        try {
            $secrets = $this->provider->storedSecrets(new Connection($this->db));
        } catch (\Throwable $e) {
            error_log($name . ' notification: the stored secrets could not be read: ' . $e->getMessage());

            return [new Outcome(
                OutcomeKind::FAILED,
                'The stored secrets could not be read just now; nothing was recorded. Send it again.'
            ), null];
        }
        $verification = null;
        try {
            $verification = $this->provider->verify($request, $secrets);
            if ($verification === null) {
                return [new Outcome(
                    OutcomeKind::UNVERIFIED,
                    'The notification\'s ' . $this->provider->signatureField() . ' does not verify with any '
                    . (
                        Registry::ofSource($this->provider->source())?->secret?->label
                        ?? $name
                        . ' secret'
                    ) . ' stored in'
                    . ' Prosper202 (Account > API integrations > ' . $name . '); nothing was recorded.'
                ), null];
            }
            $this->verifiedFor = $verification->accounts();
            if (ProviderReceiptSchema::needsRepair($this->db)) {
                return [new Outcome(
                    OutcomeKind::UPGRADE_PENDING,
                    'Payment receipt storage needs an upgrade. Open 202-config/upgrade.php while signed in, '
                        . 'then send the notification again.',
                    null,
                    count($this->verifiedFor) === 1 ? $this->verifiedFor[0] : null
                ), null];
            }
            $notification = $this->provider->parse($request);
        } catch (Refusal $refusal) {
            if ($verification !== null) {
                $this->refused = $this->provider->refusedReading($request);
            }
            // A verified request is its account's, so the inbound log can show it there.
            $accounts = $verification?->accounts() ?? [];
            $refused = $refusal->outcome;
            if ($refused->accountId === null && count($accounts) === 1) {
                $refused = new Outcome($refused->kind, $refused->message, $refused->conversionId, $accounts[0]);
            }
            return [$this->keepRefusedShopifyRefund($refused), null];
        } catch (\Throwable $e) {
            error_log($name . ' notification: it could not be read: ' . $e->getMessage());

            return [new Outcome(
                OutcomeKind::FAILED,
                'The notification could not be read just now; nothing was recorded. Send it again.'
            ), null];
        }

        $sale = null;
        try {
            if ($this->provider instanceof KeepsPaymentReferences) {
                // Kept before the sale, so a refund sent right after it finds them; kept again unchanged by a retry.
                (new PaymentReferences(new Connection($this->db)))->keep(
                    $verification->accounts(),
                    $this->provider->source(),
                    $this->provider->paymentReferences(),
                    time()
                );
            }
            if ($this->provider instanceof ShopifyAdapter && $this->provider->settlement() !== null) {
                $outcome = (new SettlementCoordinator($this->db, $this->provider))
                    ->accept($this->provider->settlement(), $verification, $request);
            } else {
                $outcome = (new Processor($this->db))->process($notification, $verification, $this->provider, $request);
                if ($this->provider instanceof ShopifyAdapter && $notification->kind->records()
                    && $notification->transactionId !== null && $outcome->accountId !== null
                    && $outcome->conversionId !== null
                    && in_array($outcome->kind, [OutcomeKind::RECORDED, OutcomeKind::DUPLICATE, OutcomeKind::CONFLICT], true)) {
                    $sale = $outcome;
                    $outcome = (new SettlementCoordinator($this->db, $this->provider))
                        ->afterSale($sale, $notification->transactionId, $request, $verification->accounts());
                }
                $outcome = $this->keepRefusedShopifyRefund($outcome);
            }
        } catch (\Throwable $e) {
            error_log($name . ' settlement: ' . $e->getMessage());
            $only = count($verification->accounts()) === 1 ? $verification->accounts()[0] : null;
            $missingSettlementTable = Connection::isMysqlError($e, 1146, "doesn't exist")
                && (str_contains($e->getMessage(), '202_shopify_pending_refunds')
                    || str_contains($e->getMessage(), '202_shopify_refund_transactions'));
            $outcome = new Outcome($missingSettlementTable ? OutcomeKind::UPGRADE_PENDING : OutcomeKind::FAILED,
                $missingSettlementTable
                    ? 'Shopify refund tables are missing. Open 202-config/upgrade.php to repair the database, then send the webhook again.'
                    : ($sale !== null
                        ? $sale->message
                            . ' Its pending refunds could not be reconciled just now. Send the webhook again.'
                        : 'The notification could not be processed just now. Send it again.'),
                $sale?->conversionId, $sale?->accountId ?? $only);
        }

        return [$outcome, $notification];
    }

    /**
     * A Shopify refund refused for good is kept where Setup › Inbound Log
     * lists it. One that could not be kept is answered as a failure, so
     * Shopify sends it again: answered as refused it would be in no list,
     * with its amount still counted. Nothing was written, so a retry is safe.
     */
    private function keepRefusedShopifyRefund(Outcome $outcome): Outcome
    {
        if (!$this->provider instanceof ShopifyAdapter || $this->provider->refundRead() === null) {
            return $outcome;
        }
        try {
            (new SettlementCoordinator($this->db, $this->provider))
                ->keepRefused($this->provider->refundRead(), $outcome);
        } catch (\Throwable $e) {
            error_log('Shopify notification: the refused refund could not be kept: ' . $e->getMessage());

            return new Outcome(
                OutcomeKind::FAILED,
                'The refund was not recorded (' . $outcome->message . ') and could not be kept for Setup ›'
                . ' Inbound Log just now. Send it again.',
                null,
                $outcome->accountId
            );
        }

        return $outcome;
    }

    /**
     * What the log keeps of a notification: the outcome and the values the
     * adapter read, never a secret or the buyer's details, nor an address
     * sent as one of them (Redactor). A request that did not verify is named
     * by the address it came from; one the adapter refused, by that and the
     * type and receipt it could read. One that more
     * than one account's stored secret verifies names them all: the
     * click's owner among them is the one credited (K4SH), and the
     * operator sees which accounts store the key.
     */
    private function logLine(InboundRequest $request, Outcome $outcome, ?Notification $notification): string
    {
        $line = $this->provider->name() . ' notification';
        if ($notification === null) {
            $line .= ' from ' . ($request->peerAddress !== '' ? $request->peerAddress : 'an unknown address');
        }
        $line .= ': ' . $outcome->kind->value . ' (' . $this->status($outcome) . ')';
        if (count($this->verifiedFor) > 1) {
            $line .= ', verified by the stored secret of accounts ' . implode(', ', $this->verifiedFor);
        }
        if ($this->refused['type'] !== null) {
            $line .= ', ' . Redactor::sentence($this->refused['type']);
        }
        if ($this->refused['receipt'] !== null) {
            $line .= ', transaction ' . Redactor::scalar($this->refused['receipt']);
        }
        if ($notification !== null) {
            $parts = [Redactor::sentence($notification->event) . ' (' . $notification->kind->value . ')'];
            if ($notification->clickId !== null) {
                $parts[] = 'click ' . $notification->clickId;
            }
            if ($notification->transactionId !== null) {
                $parts[] = 'transaction ' . Redactor::scalar($notification->transactionId);
            }
            if ($outcome->accountId !== null) {
                $parts[] = 'account ' . $outcome->accountId;
            }
            if ($outcome->conversionId !== null) {
                $parts[] = 'conversion ' . $outcome->conversionId;
            }
            $line .= ', ' . implode(', ', $parts);
        }

        return $line . ': ' . Redactor::sentence($outcome->message);
    }
}
