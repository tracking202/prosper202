<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use Api\V3\Controllers\UsersController;
use Prosper202\Click\ClickRef;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\DedupeKey;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\ReversalCap;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\Ledger\TransactionSale;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PurLinkCampaignChanged;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\Redactor;
use Prosper202\Integrations\Registry;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;

/**
 * What a verified notification does to the ledger, for every provider: a
 * sale or rebill is a conversion on its click under its transaction id, a
 * refund or chargeback a reversal of the sale it names, through the writer
 * every legacy endpoint uses (p202RecordLegacyConversion()), with pixel
 * type 2 and the provider's ledger source.
 *
 * The click must be an account's whose secret verified the notification:
 * a click of another account reads as no click at all, so the answers do
 * not tell one key holder which click ids another account has. A retry of
 * a payment or refund already on file is a duplicate only when it states
 * the same amount (a refund that states none takes back the whole sale);
 * one that states another is refused, never answered as the first
 * (CLAUDE.md #15). Where the provider says what one notification is
 * (FingerprintsNotifications), a refund is a duplicate only when it is that
 * notification. A refund told apart from every other (its own id, a
 * fingerprint, Shopify's) takes back what it states of what its sale still
 * credits, so a sale takes several partial refunds; one keyed only by its
 * body is the sale's one reversal. Either takes back at most what is left:
 * one stating more is capped there and its answer names both amounts.
 * From a provider whose 1.9.56 handler wrote no rows (ReversesPreUpgradeSales),
 * a refund naming no sale on file takes its stated amount back from the value
 * the click carried from before the upgrade, at most what is left of it.
 * From a provider whose refunds can name no click
 * (FindsReversedSalesByTransactionId), a refund naming none takes back the
 * provider's sale under its transaction id in the verified account.
 * A refund or chargeback its provider says was undone (NotificationKind::
 * RESTORED) takes its own reversal off again.
 */
final class Processor
{
    /** How many accounts' stored secret verified the notification process() is answering. */
    private int $verifiedBy = 1;

    public function __construct(private readonly \mysqli $db)
    {
    }

    public function process(
        Notification $notification,
        Verification $verification,
        ProviderAdapter $provider,
        InboundRequest $request
    ): Outcome {
        $event = $notification->event;
        $accounts = $verification->accounts();
        $this->verifiedBy = count($accounts);
        $account = count($accounts) === 1 ? $accounts[0] : null;
        if ($notification->kind === NotificationKind::TEST) {
            if ($account !== null && $provider instanceof ConfirmsTestNotifications) {
                try {
                    $provider->confirmTest(new Connection($this->db), $account);
                } catch (\Throwable $e) {
                    error_log(sprintf(
                        '%s notification: the %s verified for account %d, which could not be marked verified: %s',
                        $provider->name(),
                        $event,
                        $account,
                        $e->getMessage()
                    ));

                    return new Outcome(
                        OutcomeKind::FAILED,
                        'The ' . $event . ' notification verified, but Prosper202 could not mark the key verified'
                        . ' just now. Send the test again.',
                        null,
                        $account
                    );
                }
            }

            return new Outcome(
                OutcomeKind::TEST,
                'Verified. This is a test-mode ' . $event . ' notification, so nothing was recorded.',
                null,
                $account
            );
        }
        if ($notification->kind === NotificationKind::IGNORED) {
            return new Outcome(
                OutcomeKind::IGNORED,
                'Verified. Prosper202 records sales and refunds; a ' . $event . ' notification records nothing.'
                . ($provider instanceof DescribesIgnoredNotifications ? $provider->ignoredNote($request) : ''),
                null,
                $account
            );
        }

        try {
            return match (true) {
                $notification->kind->records() => $this->sale($notification, $verification, $provider, $request),
                $notification->kind === NotificationKind::RESTORED
                    => $this->restore($notification, $verification, $provider),
                default => $this->reversal($notification, $verification, $provider, $request),
            };
        } catch (AmountOutOfRange $e) {
            // Not worth a retry: the same amount is refused again (Y5N2).
            return new Outcome(OutcomeKind::MALFORMED, 'The ' . $event . ' was not recorded: ' . $e->getMessage() . '.', null, $account);
        } catch (\Throwable $e) {
            error_log(sprintf(
                '%s notification: the %s on click %s could not be recorded: %s',
                $provider->name(),
                Redactor::sentence($event),
                $notification->clickId ?? 'none',
                Redactor::sentence($e->getMessage())
            ));

            // A retry is safe whether or not the row landed: the writer keys
            // it by its transaction id, so a second delivery is a duplicate.
            return new Outcome(
                OutcomeKind::FAILED,
                'The ' . $event . ' could not be recorded just now. Send it again: a transaction id is recorded'
                . ' once however often it arrives.'
            );
        }
    }

    private function sale(
        Notification $n,
        Verification $verification,
        ProviderAdapter $provider,
        InboundRequest $request
    ): Outcome {
        $transactionId = $n->transactionId;
        $amount = $n->amount;
        if ($transactionId === null || $amount === null) {
            return new Outcome(
                OutcomeKind::MALFORMED,
                'A ' . $n->event . ' notification needs its transaction id and its amount.'
            );
        }
        if ($n->clickId === null) {
            return self::noClick($n, $transactionId, $provider->clickField(), 'nothing was recorded');
        }
        $purLink = $this->purLink($n);
        if ($purLink === false) {
            return $this->unknownClick($n->clickId, $provider->clickField());
        }
        $owner = $this->owner($n->clickId, $verification);
        if ($owner === null) {
            return $this->unknownClick($n->clickId, $provider->clickField());
        }
        $currency = $this->currency($n, $owner, $provider, $request);
        if ($currency instanceof Outcome) {
            return $currency;
        }

        return self::noted(
            $this->recordSale($n, $n->clickId, $owner, $provider, $request, $transactionId, $amount, $purLink),
            $currency
        );
    }

    /** Held replay narrows ownership to one account, so use the stored verifier evidence. */
    private function uniquelyVerified(InboundRequest $request): bool
    {
        return $request->heldKeys === null
            ? $this->verifiedBy === 1
            : ($request->heldKeys['uniquely_verified'] ?? false);
    }

    private function recordSale(
        Notification $n,
        int $clickId,
        int $owner,
        ProviderAdapter $provider,
        InboundRequest $request,
        string $transactionId,
        string $amount,
        ?string $purLinkKey = null
    ): Outcome {
        if ($provider instanceof SignsThePaymentNotTheClick
            && $this->resignedSale($provider, $clickId, $transactionId, $amount, $owner)
        ) {
            return new Outcome(
                OutcomeKind::CONFLICT,
                'Transaction ' . $transactionId . ': this ' . $n->event . ' carries the signature of a sale already'
                . ' recorded under another click or transaction id, so it is not a new payment. Nothing was recorded.',
                null,
                $owner
            );
        }

        $shopifyRefunded = $provider instanceof ShopifyAdapter && ShopifyAdapter::isRefundedOrder($n);
        $receipt = new ProviderReceipt($provider->source(), $transactionId,
            $provider instanceof SignsThePaymentNotTheClick ? $provider->signedPayment($transactionId, $amount) : null,
            $this->uniquelyVerified($request) && !$shopifyRefunded);
        [$time, $dated] = self::dated($n->occurredAt, $this->latestVisitTime($clickId), 'the click');
        $what = [
            'transaction_id' => $transactionId,
            'use_pixel_payout' => true,
            'payout' => $amount,
            'conv_time' => $time,
            'provider_receipt' => $receipt,
            'shopify_order_refunded' => $shopifyRefunded,
        ];
        if ($n->currency !== null) {
            // Keep the provider's unit even when it matches today's preference.
            // The ledger compares with the account at the time of this sale.
            $what['currency'] = strtoupper($n->currency);
        }
        if ($purLinkKey !== null) {
            // A signed PurLink SubID records on its offer, as on pb.php and gpb.php.
            $what += ['purlink_subid' => $n->purLinkSubid, 'purlink_key' => $purLinkKey];
        }
        try {
            $result = $this->record($clickId, $owner, $provider, $request, $what);
        } catch (ProviderReceiptConflict) {
            return self::receiptConflict($transactionId, $owner);
        } catch (PurLinkCampaignChanged) {
            return $this->unknownClick($clickId, $provider->clickField());
        }
        $on = 'Transaction ' . $transactionId . ' on click ' . $clickId;
        if ($result['recorded']) {
            return new Outcome(
                OutcomeKind::RECORDED,
                'Recorded transaction ' . $transactionId . ' on click ' . $clickId . ' at ' . $amount . '.' . $dated,
                $result['conv_id'],
                $owner
            );
        }
        if ($result['reason'] === 'duplicate') {
            $stored = $this->storedAmount($result['conv_id'], $owner);
            if (Amount::toUnits($stored) !== Amount::toUnits($amount)) {
                return new Outcome(
                    OutcomeKind::CONFLICT,
                    'Transaction ' . $transactionId . ' is already recorded on click ' . $clickId . ' at '
                    . self::plain($stored) . '; this notification states ' . $amount . '. Nothing was changed.',
                    $result['conv_id'],
                    $owner
                );
            }
            // A sale sent again after its refund (JVZoo's when a refund is
            // undone) is not on file as counted, so it is no duplicate.
            $reversal = $this->liveReversalOf($result['conv_id'], $owner);
            // This is the verified sale path, after amount and reversal checks.
            // A prior generic postback did not itself prove payment.
            if ($provider->source()->isPaymentProvider() && ($reversal === null || $shopifyRefunded)) {
                // A signature that covers payment fields only cannot attest
                // the provider time for deriving an unstated currency.
                $providerTime = $provider instanceof SignsThePaymentNotTheClick ? time() : $time;
                try {
                    \Prosper202\Bridge\PaidConfirmation::enqueue(
                        new Connection($this->db), $owner, $clickId, $result['conv_id'],
                        $receipt, $amount, $n->currency, $providerTime, shopifyRefunded: $shopifyRefunded,
                    );
                } catch (ProviderReceiptConflict) {
                    return self::receiptConflict($transactionId, $owner);
                }
            }

            if ($reversal !== null) {
                return new Outcome(
                    OutcomeKind::CONFLICT,
                    'Transaction ' . $transactionId . ' on click ' . $clickId . ' is recorded and reversed by'
                    . ' conversion ' . $reversal . '; this ' . $n->event . ' states the sale again. Nothing was'
                    . ' changed: if the refund was undone, delete conversion ' . $reversal . ' to count the sale.',
                    $result['conv_id'],
                    $owner
                );
            }

            return new Outcome(
                OutcomeKind::DUPLICATE,
                'Transaction ' . $transactionId . ' is already recorded on click ' . $clickId
                . '; nothing was changed.',
                $result['conv_id'],
                $owner
            );
        }
        if ($result['reason'] === 'unknown_click' || $result['reason'] === 'foreign_click') {
            return $this->unknownClick($clickId, $provider->clickField());
        }

        throw new \RuntimeException($on . ': the conversion writer answered "' . $result['reason'] . '"');
    }

    private static function receiptConflict(string $transactionId, int $owner): Outcome
    {
        return new Outcome(OutcomeKind::CONFLICT, 'Transaction ' . $transactionId
            . ' is already attached to another sale of this payment provider. Nothing was recorded.', null, $owner);
    }

    private function reversal(
        Notification $n,
        Verification $verification,
        ProviderAdapter $provider,
        InboundRequest $request,
        bool $retryIfTargetChanged = true,
    ): Outcome {
        $original = $n->originalTransactionId;
        if ($original === null) {
            return new Outcome(
                OutcomeKind::MALFORMED,
                'A ' . $n->event . ' notification needs the transaction id of the sale it takes back.'
            );
        }
        // Read before the sale on file: one recorded in between is found there, never missed by both.
        $heldSale = $this->heldSale($n, $original, $provider, $verification);
        if ($heldSale instanceof Outcome) {
            return $heldSale;
        }
        if ($heldSale !== null && $heldSale['click_id'] !== $n->clickId) {
            $n = $n->onClick($heldSale['click_id']);
        }
        $clickId = $n->clickId;
        if ($clickId === null) {
            if (!($provider instanceof FindsReversedSalesByTransactionId)) {
                return self::noClick($n, $original, $provider->clickField(), 'there is no sale to reverse');
            }
            $clickId = $this->clickOfSale($n, $original, $provider, $verification);
            if ($clickId instanceof Outcome) {
                return $clickId;
            }
        }
        if ($this->purLink($n) === false) {
            return $this->unknownClick($clickId, $provider->clickField());
        }
        $owner = $this->owner($clickId, $verification);
        if ($owner === null) {
            return $this->unknownClick($clickId, $provider->clickField());
        }
        $conn = new Connection($this->db);
        // A sale that came as a postback and is not recorded yet is the one to find.
        PostbackWorker::settleClick($conn, $clickId);
        $stamped = RowCurrency::columnsPresent($conn);
        $target = TransactionSale::reversalTarget($conn, $owner, $clickId, $original, $provider->source(), $stamped,
            allowHistoricalDirect: $n->allowHistoricalDirect);
        if ($heldSale !== null && $target['sale'] === null && !$target['claimed']) {
            return $this->holdWithSale($n, $original, $owner, $provider, $request, $heldSale['currencies']);
        }
        $currency = $this->currency($n, $owner, $provider, $request, $stamped && $target['sale'] !== null
            ? RowCurrency::read($target['sale']['currency'])
            : null);
        if ($currency instanceof Outcome) {
            return $currency;
        }

        try {
            return self::noted(
                $this->recordReversal($n, $clickId, $owner, $provider, $request, $original, $target),
                $currency
            );
        } catch (ProviderReceiptConflict) {
            return self::receiptConflict($original, $owner);
        } catch (ReversalException $e) {
            if (!$retryIfTargetChanged || $e->kind !== ReversalException::TARGET_CHANGED) {
                throw $e;
            }
            // A sale that committed while its refund waited can now be read
            // with its own currency, cap and identity.
            return $this->reversal($n, $verification, $provider, $request, retryIfTargetChanged: false);
        }
    }

    /**
     * The held sale a reversal takes back (HeldNotifications), in the
     * accounts whose secret verified it: the click the sale names, and the
     * currency of each copy held on it. Null when none is held. The
     * reversal's own click decides, as for a sale on file; one naming none
     * takes the sale's, and so does Shopify's refund of another item of an
     * order that is not on file, as it does for one that is
     * (ShopifyAdapter::clickOfOrder()). On more than one click, it cannot
     * say which.
     *
     * @return array{click_id: int, currencies: non-empty-list<string>}|Outcome|null
     */
    private function heldSale(
        Notification $n,
        string $original,
        ProviderAdapter $provider,
        Verification $verification
    ): array|Outcome|null {
        $source = $provider->source();
        if (!in_array($source->value, Registry::holding(), true)) {
            return null;
        }
        $accounts = $verification->accounts();
        $currencies = [];
        foreach ((new HeldNotifications($this->db))->salesUnder($accounts, $source->value, $original) as $sale) {
            $currencies[$sale['click_id']][] = $sale['currency'];
        }
        if ($currencies === []) {
            return null;
        }
        $clickId = $n->clickId;
        if ($clickId === null || !isset($currencies[$clickId])) {
            if ($clickId !== null && ($source !== ConversionSource::SHOPIFY
                || ProviderSaleLookup::find(new Connection($this->db), $source, $accounts, [$original]) !== [])) {
                return null;
            }
            if (count($currencies) > 1) {
                return new Outcome(
                    OutcomeKind::CONFLICT,
                    'Transaction ' . $original . ' is held on more than one click, and this ' . $n->event . ' names'
                    . ' none of them, so it cannot say which sale it takes back; nothing was recorded.',
                    null,
                    count($accounts) === 1 ? $accounts[0] : null
                );
            }
            $clickId = array_key_first($currencies);
        }

        return ['click_id' => $clickId, 'currencies' => $currencies[$clickId]];
    }

    /**
     * A reversal of a sale that is held and not on file yet: held with it,
     * whatever the account counts in by now, and recorded after it
     * (HeldReplay). One that states no currency is in its sale's; one in
     * another would never net with it and is refused, as it is for a sale
     * on file.
     *
     * @param non-empty-list<string> $saleCurrencies
     */
    private function holdWithSale(
        Notification $n,
        string $original,
        int $owner,
        ProviderAdapter $provider,
        InboundRequest $request,
        array $saleCurrencies
    ): Outcome {
        if ($n->currency === null) {
            $n = $n->inCurrency($saleCurrencies[0]);
        } elseif (!in_array(strtoupper($n->currency), $saleCurrencies, true)) {
            return new Outcome(
                OutcomeKind::CURRENCY_MISMATCH,
                'The amount is in ' . strtoupper($n->currency) . ' and the sale it takes back is held in '
                . implode(' and ', array_unique($saleCurrencies))
                . '; Prosper202 does not convert it, so nothing was recorded.',
                null,
                $owner
            );
        }
        $held = $this->hold($n, $owner, $provider, $request);
        if ($held instanceof Outcome) {
            return $held;
        }
        $accountCurrency = $this->otherCurrency($n, $owner);

        return new Outcome(
            OutcomeKind::CURRENCY_MISMATCH,
            $accountCurrency === null
                ? CurrencyMismatch::saleIsHeld($original, $provider->name(), $held)
                : CurrencyMismatch::message((string) $n->currency, $accountCurrency, $provider->name(), $held),
            null,
            $owner
        );
    }

    /**
     * The click of the provider's sale under a reversal's transaction id, in
     * the accounts whose secret verified it, for a reversal that names no
     * click (FindsReversedSalesByTransactionId); no_click when none is on
     * file, and a conflict when the id is on more than one click, which
     * leaves the reversal no way to say whose sale it takes back. Deleted
     * sales and reversals are not sales on file.
     */
    private function clickOfSale(
        Notification $n,
        string $original,
        ProviderAdapter $provider,
        Verification $verification
    ): int|Outcome {
        $accounts = $verification->accounts();
        $conn = new Connection($this->db);
        $sales = ProviderSaleLookup::find($conn, $provider->source(), $accounts, [$original]);
        $clicks = array_values(array_unique(array_map('intval', array_column($sales, 'click_id'))));
        if ($clicks === []) {
            return self::noClick(
                $n,
                $original,
                $provider->clickField(),
                'there is no ' . $provider->name() . ' sale under it to reverse in the account whose secret'
                . ' verified it'
            );
        }
        if (count($clicks) > 1) {
            return new Outcome(
                OutcomeKind::CONFLICT,
                'Transaction ' . $original . ' is recorded on more than one click, and this ' . $n->event . ' names'
                . ' none, so it cannot say which sale it takes back; nothing was recorded.',
                null,
                count($accounts) === 1 ? $accounts[0] : null
            );
        }

        return $clicks[0];
    }

    /**
     * The money a refund or chargeback took back returned to the seller: the
     * reversal recorded under its id is deleted, as the Conversion Logs page
     * deletes one, so its sale counts again, and a copy held for its currency
     * is held no longer. With none on file there is nothing to put back.
     */
    private function restore(Notification $n, Verification $verification, ProviderAdapter $provider): Outcome
    {
        $original = $n->originalTransactionId;
        $reversalId = $n->transactionId;
        if ($original === null || $reversalId === null) {
            return new Outcome(
                OutcomeKind::MALFORMED,
                'A ' . $n->event . ' notification needs the id of the refund or dispute it undoes, and of its payment.'
            );
        }
        $accounts = $verification->accounts();
        $source = $provider->source();
        $dropped = 0;
        foreach ($accounts as $account) {
            $dropped += (new HeldNotifications($this->db))->dropRefund($account, $source->value, $reversalId);
        }
        $conn = new Connection($this->db);
        $gone = null;
        foreach (ProviderSaleLookup::find($conn, $source, $accounts, [$original]) as $sale) {
            $owner = (int) $sale['user_id'];
            $reversal = $this->reversalUnderKey(
                (int) $sale['click_id'],
                DedupeKey::reversal((int) $sale['conv_id'], $reversalId),
                $owner
            );
            if ($reversal === null) {
                continue;
            }
            $on = 'Transaction ' . $original . ' on click ' . (int) $sale['click_id'];
            if ($this->storedReversal($reversal, $owner)['deleted']) {
                $gone = new Outcome(
                    OutcomeKind::DUPLICATE,
                    $on . ': conversion ' . $reversal . ', which took ' . $reversalId
                    . ' back, is deleted already; nothing was changed.',
                    $reversal,
                    $owner
                );
                continue;
            }
            (new MysqlConversionRepository($conn))->softDelete($reversal, $owner);

            return new Outcome(
                OutcomeKind::RESTORED,
                $on . ' counts again: ' . $reversalId . ' was undone, so conversion ' . $reversal
                . ', which took it back, is deleted.',
                $reversal,
                $owner
            );
        }

        return $gone ?? new Outcome(
            OutcomeKind::IGNORED,
            'Verified. No reversal of transaction ' . $original . ' is recorded under ' . $reversalId
            . ', so there is nothing to put back.' . (
                $dropped > 0
                ? ' The copy held for its currency was dropped.'
                : ''
            ),
            null,
            count($accounts) === 1 ? $accounts[0] : null
        );
    }

    /** @param array{sale:?array<string, mixed>, claimed:bool, manual_direct:bool} $target */
    private function recordReversal(
        Notification $n,
        int $clickId,
        int $owner,
        ProviderAdapter $provider,
        InboundRequest $request,
        string $original,
        array $target,
    ): Outcome {
        // A refund with an id of its own is told apart from another refund
        // of the same sale by that id. One without is keyed by its body: a
        // retry sent again unchanged is that refund, whether or not its
        // reversal still stands, and any other is compared with the reversal
        // that stands (a sale is reversed once), or reverses the sale again
        // when none does: the one on file was deleted. A provider that says
        // what one notification is (FingerprintsNotifications) sends a retry
        // as that same notification, so any other is another refund, never
        // a duplicate of the one that stands, whatever amount it states.
        $ownId = $n->transactionId !== null && $n->transactionId !== $original;
        $exact = $provider instanceof FingerprintsNotifications;
        // A refund told apart from every other (its own id, the provider's
        // fingerprint, Shopify's refunds) takes back what it states of what
        // the sale still credits, so a sale takes several partial refunds;
        // one keyed only by its body cannot be told from that body rendered
        // again, so it stays the sale's one reversal (T4PZ).
        $shopify = $provider->source() === ConversionSource::SHOPIFY;
        $partial = $ownId || $exact || $shopify;
        $canWritePartial = $shopify || ($partial && ReversalCap::columnsPresent(new Connection($this->db)));
        $bodyKey = $request->heldKeys['body'] ?? self::bodyFingerprint($request->fields);
        $body = $exact ? ($request->heldKeys['notification'] ?? $provider->fingerprint($request)) : $bodyKey;
        $reference = $ownId ? (string) $n->transactionId : 'body:' . $body;
        $on = 'Transaction ' . $original . ' on click ' . $clickId;
        // A refund is dated when it happened, the sale keeping its own day;
        // never before the sale it takes back.
        $sale = $target['sale'];
        [$time, $dated] = self::dated($n->occurredAt, (int) ($sale['conv_time'] ?? 0), 'the sale');
        // A refund recorded under the key its provider used before, sent
        // again, is that refund, whether or not its reversal still stands.
        if (!$ownId && $sale !== null && $provider instanceof KeyedRefundsByBodyBefore1980) {
            $before = $this->reversalUnderKey(
                $clickId,
                DedupeKey::reversal((int) $sale['conv_id'], 'body:' . $bodyKey),
                $owner
            );
            if ($before !== null) {
                return $this->repeatedReversal($n, $on, $before, $owner, false, $partial);
            }
        }
        // A refund takes back at most what its sale still credits: one
        // stating more (a fee, a mismatched payment) is capped there and
        // answered 200 naming both amounts, which the log keeps, since a
        // provider retries a refusal for days. The writer caps it under the
        // click's lock (cap_at_sale, reverses_partially), and the answer is
        // worded from the row it wrote: a read here comes before the lock,
        // and a sale still committing reads as none (R4CE).
        $amount = $n->amount;
        // A sale credited before the upgrade left no row to name: the writer
        // takes its refund back from the value the click carried over, capped
        // under the click lock at what is left of it.
        $carriedPath = $sale === null && !$target['claimed'] && $amount !== null && $provider instanceof ReversesPreUpgradeSales;
        $write = fn (string $ref, ?string $replacementFingerprint = null): array => $this->record(
            $clickId,
            $owner,
            $provider,
            $request,
            [
                'transaction_id' => $original,
                'reversal' => true,
                'expected_reversal_target' => TransactionSale::reversalExpectation($target),
                'reversal_ref' => $ref,
                'reversal_replacement_fingerprint' => $replacementFingerprint,
                'reverses_carried_value' => $carriedPath,
                'cap_at_sale' => true,
                'reverses_partially' => $canWritePartial,
                'use_pixel_payout' => $amount !== null,
                'payout' => $amount ?? '',
                'conv_time' => $time,
            ]
        );
        try {
            $result = $write($reference);
            // A provider may reuse the time of a deleted refund for a refund
            // of a different amount. Use that amount and the provider's
            // fingerprint for the replacement so a rerendered retry deduplicates.
            if (
                $result['reason'] === 'duplicate' && !$carriedPath && !$ownId
                && $provider instanceof KeyedRefundsByBodyBefore1980
            ) {
                $replacementAmount = $this->replacementAmount($n, $result['conv_id'], $owner, $partial);
                if ($replacementAmount !== null) {
                    $result = $write(DedupeKey::refundReplacement($body, $replacementAmount), $body);
                }
            }
        } catch (ReversalException $e) {
            if ($e->kind === ReversalException::TARGET_CHANGED) {
                throw $e;
            }
            // Partial refunds conflict only when nothing of the sale is left.
            $standing = !$canWritePartial && $e->kind === ReversalException::CONFLICT && $sale !== null
                ? $this->liveReversalOf((int) $sale['conv_id'], $owner)
                : null;
            if ($standing !== null) {
                return $this->repeatedReversal($n, $on, $standing, $owner, $exact);
            }

            return new Outcome(
                $e->kind === ReversalException::CONFLICT ? OutcomeKind::CONFLICT : OutcomeKind::NOTHING_TO_REVERSE,
                $e->getMessage() . ' Nothing was changed.',
                null,
                $owner
            );
        }
        $taken = $carriedPath && $result['conv_id'] > 0 ? $this->carriedTaken($result['conv_id'], $owner) : null;
        if ($result['recorded']) {
            $by = $taken === null
                ? $this->reversedBy($n, $this->storedReversal($result['conv_id'], $owner))
                : (string) $amount;
            if ($taken !== null) {
                if ($taken !== abs(Amount::toUnits((string) $amount))) {
                    $by = self::units($taken) . ', all that was left of it: this ' . $n->event . ' states ' . $amount;
                }
                $by .= ', from the value the click carried from before the upgrade (no sale under ' . $original
                    . ' was recorded since)';
            }

            return new Outcome(
                OutcomeKind::REVERSED,
                'Reversed transaction ' . $original . ' on click ' . $clickId . ' by '
                . $by . '.' . $dated,
                $result['conv_id'],
                $owner
            );
        }
        if ($result['reason'] === 'duplicate') {
            if ($taken !== null) {
                // Keyed by this notification, so a hit is this refund sent again.
                return new Outcome(
                    OutcomeKind::DUPLICATE,
                    $on . ' is already taken back from the value the click carried from before the upgrade;'
                    . ' nothing was changed.',
                    $result['conv_id'],
                    $owner
                );
            }

            return $this->repeatedReversal($n, $on, $result['conv_id'], $owner, false, $partial);
        }
        if ($result['reason'] === 'unknown_click' || $result['reason'] === 'foreign_click') {
            return $this->unknownClick($clickId, $provider->clickField());
        }

        throw new \RuntimeException($on . ': the conversion writer answered "' . $result['reason'] . '"');
    }

    /**
     * The row, as a server-to-server postback (pixel type 2) under the
     * provider's source, for the click's account; the address is the
     * provider's server.
     *
     * @param array<string, mixed> $what the transaction, the amount, a reversal
     * @return array{recorded: bool, duplicate: bool, conv_id: int, reason: string}
     */
    private function record(
        int $clickId,
        int $owner,
        ProviderAdapter $provider,
        InboundRequest $request,
        array $what
    ): array {
        require_once dirname(__DIR__) . '/static-endpoint-helpers.php';

        // The notification's tracking code named the click.
        return p202RecordLegacyConversion($this->db, $clickId, 2, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, [
            'user_id' => $owner,
            'ip' => $request->senderAddress,
            'user_agent' => $request->userAgent,
            'source' => $provider->source()->value,
            // Verification passed for the click's account (owner()).
            'confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::PROVIDER,
            // A sale is the traffic source's conversion too: its server postbacks are queued with the row,
            // as gpb.php's, and sent after the answer or by the worker (QZ3M). A reversal announces nothing.
            'notify_traffic_source' => true,
        ] + $what);
    }

    /**
     * The installation key that verified the notification's signed PurLink
     * SubID; null for a plain click id, false when the SubID is forged or its
     * click is gone. A key that cannot be read throws: the provider retries.
     */
    private function purLink(Notification $n): string|false|null
    {
        if ($n->purLinkSubid === null) {
            return null;
        }
        $verified = ClickRef::verify(new Connection($this->db), $n->purLinkSubid);

        return $verified === null || $verified['claims']['click_id'] !== $n->clickId ? false : $verified['key'];
    }

    /**
     * The account a sale on this click would be recorded for, as a real
     * notification finds it, or null; nothing is written. For a test.
     */
    public function creditedAccount(Notification $n, Verification $verification): ?int
    {
        return $n->clickId === null || $this->purLink($n) === false ? null : $this->owner($n->clickId, $verification);
    }

    /**
     * The click's account when it is one whose secret verified the
     * notification, or null. Every visit of a click has its account.
     */
    private function owner(int $clickId, Verification $verification): ?int
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead('SELECT c.user_id FROM ' . LatestVisit::of('?') . ' AS c LIMIT 1');
        $conn->bind($stmt, 'i', [$clickId]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $owner = (int) $row['user_id'];

        return $verification->verifies($owner) ? $owner : null;
    }

    /**
     * When the row is dated: the time the notification says the payment or
     * refund happened, held between the earliest it can be (the click a sale
     * credits, the sale a refund takes back) and its arrival, which a clock
     * ahead of this server's would pass. Refusing either would lose the
     * payment over a clock, and the provider would send the same time again.
     * With no time stated, its arrival.
     *
     * @return array{int, string} the time, and what the answer says when it is not the one stated
     */
    private static function dated(?int $stated, int $earliest, string $after): array
    {
        $now = time();
        $earliest = min($earliest, $now);
        if ($stated === null) {
            return [$now, ''];
        }
        if ($stated > $now) {
            return [$now, ' Dated when it arrived, ' . self::utc($now) . ': the time it states, ' . self::utc($stated)
                . ', is later than this server\'s clock.'];
        }
        if ($stated < $earliest) {
            return [$earliest, ' Dated at ' . $after . ', ' . self::utc($earliest) . ': the time it states, '
                . self::utc($stated) . ', is before ' . $after . '.'];
        }

        return [$stated, ''];
    }

    private static function utc(int $time): string
    {
        return gmdate('Y-m-d\\TH:i:s\\Z', $time);
    }

    /** The time of the click's latest visit, the one a conversion credits. */
    private function latestVisitTime(int $clickId): int
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead('SELECT c.click_time FROM ' . LatestVisit::of('?') . ' AS c LIMIT 1');
        $conn->bind($stmt, 'i', [$clickId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? 0 : (int) $row['click_time'];
    }

    /**
     * Whether a sale of the account under this provider, on another click or
     * another transaction id, has the same signed payment text: the same
     * signed body re-aimed at another click, or with digits moved between its
     * transaction id and amount. The same id on the same click is the
     * writer's duplicate, answered as such.
     */
    private function resignedSale(
        SignsThePaymentNotTheClick $provider,
        int $clickId,
        string $transactionId,
        string $amount,
        int $owner
    ): bool {
        $signed = $provider->signedPayment($transactionId, $amount);
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'SELECT c.conv_id, c.click_id, c.transaction_id, c.click_payout, NULL AS receipt_hash FROM 202_conversion_logs c'
            . ' WHERE c.user_id = ? AND c.source = ? AND c.reverses_conv_id IS NULL AND c.transaction_id IS NOT NULL'
            . ' AND c.transaction_id = LEFT(?, CHAR_LENGTH(c.transaction_id))'
            . ' UNION ALL SELECT c.conv_id, c.click_id, c.transaction_id, c.click_payout, p.receipt_hash'
            . ' FROM 202_provider_receipt_claims p JOIN 202_conversion_logs c'
            . ' ON c.user_id = p.user_id AND c.click_id = p.click_id AND c.conv_id = p.conv_id'
            . ' WHERE p.user_id = ? AND p.provider = ? AND c.source <> p.provider AND c.reverses_conv_id IS NULL'
            . ' AND c.transaction_id = LEFT(?, CHAR_LENGTH(c.transaction_id))'
        );
        $source = $provider->source()->value;
        $conn->bind($stmt, 'ississ', [$owner, $source, $signed, $owner, $source, $signed]);
        foreach ($conn->fetchAll($stmt) as $row) {
            $onFile = (string) $row['transaction_id'];
            if ($row['receipt_hash'] !== null && $row['receipt_hash'] !== hash('sha256', $onFile)) {
                continue;
            }
            if ((int) $row['click_id'] === $clickId && $onFile === $transactionId) {
                continue;
            }
            $rest = substr($signed, strlen($onFile));
            try {
                $same = $rest !== '' && Amount::toUnits($rest) === abs(Amount::toUnits((string) $row['click_payout']));
            } catch (\InvalidArgumentException) {
                $same = false;
            }
            if ($same) {
                error_log(sprintf(
                    'Payment notification: transaction %s on click %d is signed like conversion %d (transaction %s on'
                    . ' click %d) of account %d; refused as a re-aimed copy.',
                    Redactor::scalar($transactionId),
                    $clickId,
                    (int) $row['conv_id'],
                    Redactor::scalar($onFile),
                    (int) $row['click_id'],
                    $owner
                ));

                return true;
            }
        }

        return false;
    }

    /**
     * What a reversal row took back, in positive units, when the row it nets
     * against is a legacy baseline (the value a click carried from before
     * the ledger), or null when it reverses a sale of its own.
     */
    private function carriedTaken(int $conversionId, int $owner): ?int
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead(
            'SELECT r.click_payout FROM 202_conversion_logs r'
            . ' JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id'
            . ' WHERE r.conv_id = ? AND r.user_id = ? AND s.dedupe_key = ? LIMIT 1'
        );
        $conn->bind($stmt, 'iis', [$conversionId, $owner, DedupeKey::legacy()]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : abs(Amount::toUnits((string) $row['click_payout']));
    }

    /** The outcome with a sentence added to its answer. */
    private static function noted(Outcome $outcome, string $note): Outcome
    {
        return $note === ''
            ? $outcome
            : new Outcome($outcome->kind, $outcome->message . $note, $outcome->conversionId, $outcome->accountId);
    }

    /**
     * An amount in another currency than the account's: refused, since
     * nothing here converts it, or, from a provider that states every
     * account's amounts in one currency, kept as stated with the answer
     * saying so ('' when the currencies agree or none is stated). A refused
     * one is held (HeldNotifications) to be recorded once the account counts
     * in its currency.
     *
     * A refund is held to the currency its sale recorded ($saleCurrency,
     * when the sale is on file and recorded one), not to the account's now:
     * a sale recorded before the account's currency changed is refunded in
     * the currency it was sold in, and the two net. One stated in any other
     * currency than its sale's is refused and not held: no change of the
     * account's currency would make it net with its sale.
     */
    private function currency(
        Notification $n,
        int $owner,
        ProviderAdapter $provider,
        InboundRequest $request,
        ?string $saleCurrency = null
    ): Outcome|string {
        $accountCurrency = $this->otherCurrency($n, $owner);
        $stated = strtoupper((string) $n->currency);
        // A sale on file with no currency recorded: the refund is recorded
        // beside it, in the same unrecorded currency, and the two net. When
        // the owner records the sale's currency (RowCurrency::recordBefore())
        // its refunds follow it. Held, it would wait for a currency change
        // that has nothing to do with it.
        if ($n->currency !== null && $saleCurrency === RowCurrency::UNKNOWN && !($provider instanceof RecordsAmountsAsStated)) {
            return ' The sale it takes back has no currency recorded, so the refund is recorded beside it the same way;'
                . ' record the currency of earlier conversions under Personal settings › Account currency.';
        }
        if ($n->currency !== null && $saleCurrency !== null && !($provider instanceof RecordsAmountsAsStated)) {
            if ($stated === $saleCurrency) {
                return $accountCurrency === null ? '' : ' The amount is in ' . $stated . ', the currency the sale it takes back'
                    . ' was recorded in; this account counts in ' . $accountCurrency . ' now.';
            }

            return new Outcome(
                OutcomeKind::CURRENCY_MISMATCH,
                'The amount is in ' . $stated . ' and the sale it takes back was recorded in ' . $saleCurrency
                . '; Prosper202 does not convert it, so nothing was recorded.',
                null,
                $owner
            );
        }
        if ($accountCurrency === null) {
            return '';
        }
        if ($provider instanceof RecordsAmountsAsStated) {
            return ' The amount is in ' . strtoupper((string) $n->currency) . ' and this account counts in '
                . $accountCurrency . '; Prosper202 does not convert it, so it stands as stated.';
        }

        // Held only when the account could count in it: otherwise nothing would ever record it.
        $settable = in_array(strtoupper((string) $n->currency), UsersController::SUPPORTED_CURRENCIES, true);
        $held = $settable ? $this->hold($n, $owner, $provider, $request) : false;
        if ($held instanceof Outcome) {
            return $held;
        }

        return new Outcome(
            OutcomeKind::CURRENCY_MISMATCH,
            CurrencyMismatch::message((string) $n->currency, $accountCurrency, $provider->name(), $held, $settable),
            null,
            $owner
        );
    }

    /**
     * Whether the notification is held for the account: kept now, or the
     * held row being recorded, which is not kept again; false when the
     * account holds all it can. One the database could not keep is a failure
     * for the provider to retry, never a refusal, which may not be sent
     * again (Shopify is answered 200) and would be on record nowhere. A
     * retry is safe, as what is held is held once.
     */
    private function hold(Notification $n, int $owner, ProviderAdapter $provider, InboundRequest $request): bool|Outcome
    {
        if ($request->heldKeys !== null) {
            return true;
        }
        try {
            return (new HeldNotifications($this->db))->hold(
                $owner,
                $provider,
                $n,
                $request,
                time(),
                $this->uniquelyVerified($request)
            );
        } catch (\Throwable $e) {
            error_log(sprintf(
                '%s notification: the %s refused for its currency could not be held for account %d: %s',
                $provider->name(),
                Redactor::sentence($n->event),
                $owner,
                Redactor::sentence($e->getMessage())
            ));

            return new Outcome(
                OutcomeKind::FAILED,
                'The ' . $n->event . ' could not be held for its currency just now; nothing was recorded. Send it'
                . ' again: it is held once however often it arrives.',
                null,
                $owner
            );
        }
    }

    /** The account's currency when the notification states another, or null. */
    private function otherCurrency(Notification $n, int $owner): ?string
    {
        if ($n->currency === null) {
            return null;
        }
        $accountCurrency = RowCurrency::knownOf(new Connection($this->db), $owner);
        return strtoupper($n->currency) === $accountCurrency ? null : $accountCurrency;
    }

    private function storedAmount(int $conversionId, int $owner): string
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead(
            'SELECT click_payout FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$conversionId, $owner]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('conversion ' . $conversionId . ', which the writer named, is not there');
        }

        return (string) $row['click_payout'];
    }

    /**
     * A refund that repeats a reversal on file: a duplicate only when it takes
     * back what that reversal took back (one that states no amount takes the
     * whole sale, or with $partial all that was left of it), and refused
     * naming both otherwise (CLAUDE.md #15). One that is known to be another
     * notification than the reversal's ($another) is refused whatever it
     * states: it is another refund, and a sale is reversed once.
     */
    private function repeatedReversal(
        Notification $n,
        string $on,
        int $reversalId,
        int $owner,
        bool $another = false,
        bool $partial = false
    ): Outcome {
        $stored = $this->storedReversal($reversalId, $owner);
        // Capped as the reversal was: at the sale, or at what the sale still credited before it.
        $cap = $stored['cap'] ?? ($partial
            ? $this->remainingCredit($reversalId, $owner, $stored['sale'], true)
            : $stored['sale']);
        $stated = $n->amount !== null ? min(abs(Amount::toUnits($n->amount)), $cap) : $cap;
        $matches = $stored['requested'] === null
            ? $stated === $stored['reversed']
            : self::refundAmountAtSale($n, $stored['sale']) === $stored['requested'];
        $by = self::units($stored['reversed']);
        if ($another || !$matches) {
            $states = '; this ' . $n->event . ($another ? ' is another notification than that reversal\'s and' : '')
                . ' states ' . ($n->amount ?? 'its full amount, ' . self::units($stored['sale']));
            if ($stored['deleted']) {
                return new Outcome(
                    OutcomeKind::CONFLICT,
                    $on . ' was reversed by ' . $by . ' in conversion ' . $reversalId . ', since deleted, under this '
                    . $n->event . '\'s id' . $states . '. Nothing was changed.',
                    $reversalId,
                    $owner
                );
            }
            $rest = $partial
                ? $this->remainingCredit($reversalId, $owner, $stored['sale'])
                : $stored['sale'] - $stored['reversed'];
            $credited = $rest > 0
                ? ', and ' . self::units($rest) . ' of its ' . self::units($stored['sale']) . ' is still credited'
                : '';

            return new Outcome(
                OutcomeKind::CONFLICT,
                $partial
                    ? $on . ' is already reversed by ' . $by . ' in conversion ' . $reversalId . ', recorded for this '
                        . $n->event . $credited . $states . '. Nothing was changed.'
                    : $on . ' is already reversed by ' . $by . ($another ? ' in conversion ' . $reversalId : '')
                        . $credited . $states . ', and a sale is reversed once. Nothing was changed.',
                $reversalId,
                $owner
            );
        }

        return new Outcome(
            OutcomeKind::DUPLICATE,
            $stored['deleted']
                ? $on . ' was reversed by conversion ' . $reversalId . ', since deleted; this ' . $n->event
                    . ' is that refund sent again, so nothing was changed.'
                : $on . ' is already reversed; nothing was changed.',
            $reversalId,
            $owner
        );
    }

    /** Current credit, or the estimate from live predecessors for an older refund without a stored cap. */
    private function remainingCredit(int $reversalId, int $owner, int $sale, bool $before = false): int
    {
        $conn = new Connection($this->db);
        // The writer just found this reversal on the primary. A lagging replica
        // can otherwise misclassify a retry immediately after it was recorded.
        $stmt = $conn->prepareWrite(
            'SELECT refund.click_payout FROM 202_conversion_logs current'
            . ' JOIN 202_conversion_logs refund ON refund.reverses_conv_id = current.reverses_conv_id'
            . ' AND refund.user_id = current.user_id AND (? = 0 OR refund.conv_id < current.conv_id)'
            . ' AND refund.deleted = 0 WHERE current.conv_id = ? AND current.user_id = ?'
        );
        $conn->bind($stmt, 'iii', [$before ? 1 : 0, $reversalId, $owner]);
        foreach ($conn->fetchAll($stmt) as $row) {
            $sale -= abs(Amount::toUnits((string) $row['click_payout']));
        }

        return max(0, $sale);
    }

    /**
     * How much a reversal on file took back and how much the sale it
     * reverses holds, both as positive units, and whether it was deleted.
     *
     * @return array{deleted: bool, reversed: int, sale: int, cap: int|null, requested: int|null}
     */
    private function storedReversal(int $conversionId, int $owner): array
    {
        $conn = new Connection($this->db);
        // The duplicate was found on the primary, so read the same database.
        $refundAmounts = ReversalCap::columnsPresent($conn) ? 'r.reversal_cap, r.reversal_requested'
            : 'NULL AS reversal_cap, NULL AS reversal_requested';
        $stmt = $conn->prepareWrite(
            'SELECT r.click_payout AS reversed, r.deleted, s.click_payout AS sale, ' . $refundAmounts
            . ' FROM 202_conversion_logs r'
            . ' JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id'
            . ' WHERE r.conv_id = ? AND r.user_id = ? LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$conversionId, $owner]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException(
                'conversion ' . $conversionId . ', which the writer named, is not a reversal of a sale on file'
            );
        }

        $sale = abs(Amount::toUnits((string) $row['sale']));

        return [
            'deleted' => (int) $row['deleted'] === 1,
            'reversed' => abs(Amount::toUnits((string) $row['reversed'])),
            'sale' => $sale,
            'cap' => $row['reversal_cap'] === null ? null : Amount::toUnits((string) $row['reversal_cap']),
            'requested' => $row['reversal_requested'] === null ? null : Amount::toUnits((string) $row['reversal_requested']),
        ];
    }

    /** Normalized amount for a changed refund at a deleted refund's time. */
    private function replacementAmount(
        Notification $n,
        int $reversalId,
        int $owner,
        bool $partial
    ): ?int {
        $stored = $this->storedReversal($reversalId, $owner);
        if (!$stored['deleted']) {
            return null;
        }

        $stated = self::refundAmountAtSale($n, $stored['sale']);
        if ($stored['requested'] !== null) {
            $matches = $stated === $stored['requested'];
        } else {
            // Preserve the historical replay comparison for rows without a saved request.
            $cap = $stored['cap'] ?? ($partial
                ? $this->remainingCredit($reversalId, $owner, $stored['sale'], true)
                : $stored['sale']);
            $matches = min($stated, $cap) === $stored['reversed'];
        }

        return $matches ? null : $stated;
    }

    /** Normalize the requested refund against the sale, before applying available credit. */
    private static function refundAmountAtSale(Notification $notification, int $sale): int
    {
        return $notification->amount === null ? $sale : min(abs(Amount::toUnits($notification->amount)), $sale);
    }

    /**
     * What a recorded reversal took back, as its answer says it: the amount
     * stated, or the cap the writer applied naming both.
     *
     * @param array{deleted: bool, reversed: int, sale: int, cap: int|null, requested: int|null} $stored
     */
    private function reversedBy(Notification $n, array $stored): string
    {
        if ($n->amount === null) {
            return $stored['reversed'] < $stored['sale']
                ? self::units($stored['reversed']) . ', all that was left of the sale'
                : 'its full amount';
        }
        if ($stored['reversed'] === abs(Amount::toUnits($n->amount))) {
            return $n->amount;
        }

        return $stored['reversed'] === $stored['sale']
            ? self::units($stored['sale']) . ', the whole sale: this ' . $n->event . ' states ' . $n->amount
                . ', more than the sale recorded'
            : self::units($stored['reversed']) . ', all that was left of the sale: this ' . $n->event . ' states '
                . $n->amount;
    }

    /** The account's row on a click under a dedupe key, deleted or not, or null. */
    private function reversalUnderKey(int $clickId, string $dedupeKey, int $owner): ?int
    {
        $conn = new Connection($this->db);
        // From the primary, as the writer reads its duplicates.
        $stmt = $conn->prepareWrite(
            'SELECT conv_id FROM 202_conversion_logs'
            . ' WHERE click_id = ? AND dedupe_key = ? AND user_id = ? AND reverses_conv_id IS NOT NULL LIMIT 1'
        );
        $conn->bind($stmt, 'isi', [$clickId, $dedupeKey, $owner]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['conv_id'];
    }

    /** The reversal that still nets a conversion, or null when none does. */
    private function liveReversalOf(int $conversionId, int $owner): ?int
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead(
            'SELECT conv_id FROM 202_conversion_logs WHERE reverses_conv_id = ? AND user_id = ? AND deleted = 0'
            . ' ORDER BY conv_id LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$conversionId, $owner]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['conv_id'];
    }

    private static function units(int $units): string
    {
        return self::plain(Amount::fromUnits($units));
    }

    /** A verified notification whose field for the click is empty, in its provider's names. */
    private static function noClick(Notification $n, string $transactionId, ClickField $click, string $so): Outcome
    {
        return new Outcome(
            OutcomeKind::NO_CLICK,
            'Verified. The ' . $n->event . ' notification of transaction ' . $transactionId . ' carries no '
            . $click->field . ' (' . $click->link . ' had no ' . $click->variable . '), so it names no click and '
            . $so . '.'
        );
    }

    /**
     * A click no account whose secret verified the notification has: one of
     * another account reads the same, so the answer tells no key holder which
     * click ids another account has. When several accounts store the key,
     * the click's owner among them is the one credited, whichever stored
     * key was read first (K4SH).
     */
    private function unknownClick(int $clickId, ClickField $click): Outcome
    {
        // Accounts sharing a key are counted, never named: their ids are for the server log (Receiver).
        $shared = $this->verifiedBy > 1;

        return new Outcome(
            OutcomeKind::UNKNOWN_CLICK,
            'There is no click ' . $clickId . ' '
            . ($shared
                ? 'in any of the ' . $this->verifiedBy . ' accounts whose secret verified this notification (each'
                    . ' stores that secret, and the click decides which of them a sale is credited to)'
                : 'in the account whose secret verified this notification')
            . '; nothing was recorded. The click is the notification\'s ' . $click->field . ', which '
            . $click->link . '\'s ' . $click->variable . ' carries when the buyer comes through a tracker of '
            . ($shared ? 'one of those accounts.' : 'that account.')
        );
    }

    /**
     * The request's body, which a retry sent unchanged repeats: its fields in
     * name order, lists included. A refund without an id of its own is keyed
     * by it unless its provider says what one notification is
     * (FingerprintsNotifications); KeyedRefundsByBodyBefore1980 reads the
     * keys it wrote before.
     *
     * @param array<array-key, mixed> $fields
     */
    public static function bodyFingerprint(array $fields): string
    {
        return hash('sha256', serialize(self::byName($fields)));
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function byName(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::byName($item);
            }
        }

        return $value;
    }

    /** A stored decimal(11,5) without its trailing zeros: 47.00000 reads 47. */
    private static function plain(string $amount): string
    {
        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }
}
