<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

use Prosper202\Bridge\EventBridge;
use Prosper202\Bridge\MaxxRefund;
use Prosper202\Bridge\PaidConfirmation;
use Prosper202\Consent\ConsentState;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Conversion\Ledger\ExplicitZeroPayout;
use Prosper202\Conversion\Ledger\IngestionTime;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\DedupeKey;
use Prosper202\Conversion\Ledger\ExchangeRateCache;
use Prosper202\Conversion\Ledger\LedgerIntegrityException;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\PayoutMode;
use Prosper202\Conversion\Ledger\ReversalCap;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Conversion\Ledger\SourceRef;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\Ledger\TransactionSale;
use Prosper202\Database\Connection;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\PaymentNotification\ProviderReceipt;
use RuntimeException;
use Throwable;

final class MysqlConversionRepository implements ConversionRepositoryInterface
{
    /**
     * The sources whose stated amount is in the campaign's currency: the
     * campaign's network sends it. Every other source states its amount in
     * the account's, or names the currency itself.
     */
    private const CONVERTED_SOURCES = [
        ConversionSource::PIXEL, ConversionSource::POSTBACK, ConversionSource::UNIVERSAL_PIXEL, ConversionSource::LEGACY_PIXEL,
    ];

    private MysqlCustomerRepository $customers;

    private ?NotificationOutbox $outbox = null;

    public function __construct(private Connection $conn)
    {
        $this->customers = new MysqlCustomerRepository($conn);
    }

    /** The traffic-source notification outbox, on this connection (built on first use). */
    private function outbox(): NotificationOutbox
    {
        return $this->outbox ??= new NotificationOutbox($this->conn);
    }

    public function list(int $userId, array $filters, int $offset, int $limit): array
    {
        $where = ['cl.user_id = ?', 'cl.deleted = 0'];
        $binds = [$userId];
        $types = 'i';

        if (!empty($filters['campaign_id'])) {
            $where[] = 'cl.campaign_id = ?';
            $binds[] = (int) $filters['campaign_id'];
            $types .= 'i';
        }
        if (!empty($filters['time_from'])) {
            $where[] = 'cl.conv_time >= ?';
            $binds[] = (int) $filters['time_from'];
            $types .= 'i';
        }
        if (!empty($filters['time_to'])) {
            $where[] = 'cl.conv_time <= ?';
            $binds[] = (int) $filters['time_to'];
            $types .= 'i';
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->conn->prepareRead("SELECT COUNT(*) AS total FROM 202_conversion_logs cl $whereClause");
        $this->conn->bind($countStmt, $types, $binds);
        $total = (int) ($this->conn->fetchOne($countStmt)['total'] ?? 0);

        $sql = "SELECT cl.conv_id, cl.click_id, cl.transaction_id, cl.campaign_id,
                cl.click_payout, cl.user_id, cl.click_time, cl.conv_time, cl.deleted, cl.match_method,
                ac.aff_campaign_name
            FROM 202_conversion_logs cl
            LEFT JOIN 202_aff_campaigns ac ON cl.campaign_id = ac.aff_campaign_id AND ac.user_id = cl.user_id
            $whereClause
            ORDER BY cl.conv_time DESC LIMIT ? OFFSET ?";

        $binds[] = $limit;
        $types .= 'i';
        $binds[] = $offset;
        $types .= 'i';

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, $types, $binds);

        return ['rows' => $this->conn->fetchAll($stmt), 'total' => $total];
    }

    public function findById(int $id, int $userId): ?array
    {
        $sql = "SELECT cl.conv_id, cl.click_id, cl.transaction_id, cl.campaign_id,
                cl.click_payout, cl.user_id, cl.click_time, cl.conv_time, cl.deleted, cl.match_method,
                ac.aff_campaign_name
            FROM 202_conversion_logs cl
            LEFT JOIN 202_aff_campaigns ac ON cl.campaign_id = ac.aff_campaign_id AND ac.user_id = cl.user_id
            WHERE cl.conv_id = ? AND cl.user_id = ? AND cl.deleted = 0 LIMIT 1";

        $stmt = $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, 'ii', [$id, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    public function create(int $userId, array $data, MatchMethod $matchedBy): int
    {
        $data['source'] ??= ConversionSource::API->value;
        $result = $this->record($userId, $data, $matchedBy);

        if (!$result['clickFound']) {
            throw new ClickNotFoundException('Click not found or not owned by user');
        }

        return $result['convId'];
    }

    /**
     * Single owner of the transactional conversion write used by every ingestion
     * path (the V3 API, the static pixel and postback endpoints, both uploads).
     *
     * In one transaction it: locks the source click (MysqlConversionLedger::clickTransaction())
     * so concurrent and retried requests serialise, and reads the visit the
     * conversion credits, the click's latest; carries a pre-ledger click's
     * value into the ledger (MysqlConversionLedger::ensureManaged); decides the
     * row's dedupe key and answers a replay as a duplicate; inserts the ledger
     * row; runs the caller's click-side update (CPA cost, the filtered flag —
     * never the lead or the payout); recomputes the click's value from its
     * rows; and queues the conversion for MTA in the same transaction.
     *
     * @param array<string, mixed> $data Requires click_id. Optional:
     *        payout (an explicit amount; when absent the amount is the
     *        campaign's default — the click's current value in replace mode,
     *        the campaign payout in accumulate mode, because an accumulating
     *        click's cached value is a running total),
     *        transaction_id (the network's id; kept on the row for
     *        reconciliation and deduplicated as tx:<id>),
     *        dedupe_key (a source-built key from DedupeKey — uploads and goals
     *        pass their own; when absent the key is derived from the
     *        transaction id and the payout mode),
     *        source (a ConversionSource value; default api), source_ref,
     *        event_name, payable (default true),
     *        reversal (true = this reverses the earlier row carrying the same
     *        transaction_id; a negative explicit payout with a transaction id
     *        on file is a reversal too), reversal_ref (the network's reversal
     *        id, default "1"), expected_reversal_target (the provider's
     *        preflight sale identity and currency, rechecked under the click lock),
     *        reversal_replacement_fingerprint (PayKickstart:
     *        the provider's fingerprint shared by replacements at that time),
     *        reverses_carried_value (true = with no row
     *        under the transaction_id, the reversal nets against the click's
     *        legacy baseline, the value it carried from before the ledger;
     *        each transaction_id is taken back from it once),
     *        cap_at_sale (true = a reversal stating more than the sale it
     *        reverses takes back the whole sale; applied under the click lock),
     *        reverses_partially (true = a sale already partly reversed takes
     *        another reversal rather than refusing it: each takes back what it
     *        states, at most what is still credited (none stated: all of it),
     *        summed under the click lock; with nothing left it is refused),
     *        once_per_click (true = record only while the click is not yet a
     *        lead; checked under the click lock),
     *        once_per_click_unkeyed (true = the same check, applied only when
     *        the row's ledger key does not already make it once per click:
     *        an accumulating plain conversion is keyed "conversion" and is
     *        owed once even on a click that is a lead through keyed sales;
     *        a replace-mode id-less row is keyed by its own id and would
     *        otherwise be recorded again on every retry),
     *        skip_ltv (do not write a revenue event), skip_bridge (do not emit
     *        conversion.recorded) — both for rows that are not new sales, such
     *        as upload lines,
     *        conv_time, campaign_id, click_time, and the legacy columns
     *        time_difference, ip, pixel_type, user_agent; legacy_time_difference
     *        (true = store time_difference as the pixels' text, from the
     *        credited visit's time: legacyTimeDifference()).
     *        consent_withheld (true = the conversion's own request withheld
     *        consent, RequestSignals::consentGiven(): no destination is sent
     *        it; a duplicate that refuses sets it on the row it repeats;
     *        ConsentWithheld).
     *        confirmed_by (a ConfirmedBy: what proved the report; absent is
     *        not recorded, which proves nothing. A duplicate that is
     *        authenticated confirms the row it repeats: BotHold::confirm()).
     *        LTV keys (all optional): customer_id, customer_ref +
     *        customer_ref_type, customer_crm, items; ltv_requires_customer
     *        (true = refuse items or customer_crm when no customer resolves,
     *        rather than record the conversion without them).
     * @param MatchMethod $matchedBy how the caller found the click (stored as
     *        match_method). Required, with no default: a path that does not
     *        say how it found its click would record a guess as a match.
     * @param (callable(int $clickId, float $payout): void)|null $clickSideUpdate
     *        Runs inside the transaction after the insert. It must not write
     *        click_lead or click_payout (ClickValueWritersTest enforces it):
     *        the recompute that follows owns both.
     * @return array{convId: int, duplicate: bool, clickFound: bool, customerId: int|null, dedupeKey?: string, deleted?: bool, reversesConvId?: int|null, campaignId?: int, clickTime?: int, payout?: float, ltvDropped?: list<string>}
     *         A duplicate of a keyed row names the row it matched (convId,
     *         dedupeKey) and says whether it is deleted: a deleted row keeps
     *         its key, so the same conversion is not recorded again.
     *         ltvDropped names the LTV fields of a recorded row that were
     *         stored nowhere because no customer resolved.
     * @throws ReversalException when a reversal names no row, or a different reversal of that row is on file
     * @throws LtvDataWithoutCustomer when ltv_requires_customer is set and items or customer_crm have no customer
     */
    public function record(int $userId, array $data, MatchMethod $matchedBy, ?callable $clickSideUpdate = null): array
    {
        // A postback of this click that was answered and not recorded yet comes first.
        $settled = PostbackWorker::settleClick($this->conn, (int) ($data['click_id'] ?? 0));
        try {
            $prepared = $this->prepareRecord($data, $matchedBy);
            if (!$settled && !$prepared['wantsReversal'] && ($prepared['explicitPayout'] ?? 0) < 0
                && $prepared['transactionId'] !== null
                && !$this->hasSale((int) $prepared['clickId'], $userId, (string) $prepared['transactionId'], $prepared['source'])) {
                // Recorded now it would take the id of the sale it takes back.
                throw self::saleMayBeWaiting((int) $prepared['clickId']);
            }
            $ledger = new MysqlConversionLedger($this->conn);
            // The click's lock opens the transaction, so what is read after it
            // is current without locking it (clickTransaction()).
            $work = fn (): array => $ledger->clickTransaction(
                (int) $prepared['clickId'],
                $userId,
                fn (?array $click): array => $this->recordLocked($userId, $prepared, $clickSideUpdate, $click)
            );

            // Sales at once can deadlock on the indexes they share. The
            // callback is a pure function of its arguments, so it is safe
            // to run again.
            $result = Connection::retryLockErrors($work);
        } catch (Throwable $failure) {
            // A request that refused consent and then failed rolled its
            // refusal back with it: the refusal is stored on its own.
            $clickId = (int) ($data['click_id'] ?? 0);
            if (($data[ConsentWithheld::COLUMN] ?? false) === true && $clickId > 0) {
                $at = (int) ($data['conv_time'] ?? time());
                ConsentRefusal::recordOnItsOwn($this->conn, $clickId, $userId, $at);
            }
            if (!$settled && $failure instanceof ReversalException && $failure->kind === ReversalException::NO_TARGET) {
                throw self::saleMayBeWaiting($clickId, $failure);
            }
            throw $failure;
        }

        $this->afterRecordCommit($userId, $prepared, $result);

        return $result;
    }

    private function hasSale(int $clickId, int $userId, string $transactionId, ConversionSource $source): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT 1 AS found FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND transaction_id = ?'
            . TransactionSale::restriction('source', $source) . ' LIMIT 1'
        );
        $this->conn->bind($stmt, 'iis', [$clickId, $userId, $transactionId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /** Not "there is no such sale": a failure, so the sender sends the refund again. */
    private static function saleMayBeWaiting(int $clickId, ?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException('A postback of click ' . $clickId . ' is still being recorded, and it may be the sale'
            . ' this takes back. Send it again in a minute.', 0, $previous);
    }

    /**
     * The time from a click to its conversion as the legacy pixels store it
     * in time_difference: "D days, H hours, M min and S sec".
     */
    public static function legacyTimeDifference(int $clickTime, int $convTime): string
    {
        $diff = (new \DateTime('@' . max(0, $clickTime)))->diff(new \DateTime('@' . max(0, $convTime)));

        return $diff->d . ' days, ' . $diff->h . ' hours, ' . $diff->i . ' min and ' . $diff->s . ' sec';
    }

    /**
     * record()'s write, inside a transaction the CALLER holds — for a writer
     * that must record several ledger rows atomically with its own rows (the
     * goals engine: an event, its outcomes and their conversions commit or
     * roll back together). Same rules, same row, same recompute and outbox;
     * the only differences are that it opens no transaction (it joins the
     * caller's, Connection::joinTransaction(), and is refused outside one)
     * and does not retry on a deadlock (the caller retries its whole
     * transaction). After the caller commits it must hand the result
     * to afterRecordCommit(), which refreshes the report row exactly as
     * record() does.
     *
     * Lock order: the caller may hold its own locks, but must take them before
     * this call locks the click and never lock anything after it that another
     * record() path locks before the click. The click's lock comes before the
     * transaction's first plain read, or it is refused
     * (MysqlConversionLedger::lockClick()).
     *
     * @param array<string, mixed> $data as record()
     * @return array<string, mixed> as record(), plus '_prepared' for afterRecordCommit()
     * @throws ReversalException
     */
    public function recordInTransaction(
        int $userId,
        array $data,
        MatchMethod $matchedBy,
        ?callable $clickSideUpdate = null,
    ): array {
        return $this->conn->joinTransaction(function () use ($userId, $data, $matchedBy, $clickSideUpdate): array {
            $prepared = $this->prepareRecord($data, $matchedBy);
            $click = (new MysqlConversionLedger($this->conn))->lockClick((int) $prepared['clickId'], $userId);
            $result = $this->recordLocked($userId, $prepared, $clickSideUpdate, $click);
            $result['_prepared'] = $prepared;

            return $result;
        });
    }

    /**
     * The post-commit half of a recordInTransaction() call: run it once the
     * caller's transaction has committed, never before (the report row
     * describes committed state).
     *
     * @param array<string, mixed> $result what recordInTransaction() returned
     */
    public function afterRecordInTransaction(int $userId, array $result): void
    {
        $prepared = $result['_prepared'] ?? null;
        if (!is_array($prepared)) {
            throw new RuntimeException('afterRecordInTransaction() needs the result recordInTransaction() returned');
        }
        $this->afterRecordCommit($userId, $prepared, $result);
    }

    /**
     * Normalise and validate what a caller hands record(): everything that
     * can be refused is refused here, before any lock is taken.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function prepareRecord(array $data, MatchMethod $matchedBy): array
    {
        $clickId = (int) ($data['click_id'] ?? 0);
        if ($clickId <= 0) {
            throw new RuntimeException('click_id is required');
        }

        // Trim centrally so a blank/whitespace-only id is treated as absent
        // (stored NULL) across every ingestion path.
        $rawTransactionId = trim((string) ($data['transaction_id'] ?? ''));
        $transactionId = $rawTransactionId !== '' ? $rawTransactionId : null;
        $convTime = (int) ($data['conv_time'] ?? time());
        $explicitPayout = null;
        if (array_key_exists('payout', $data) && $data['payout'] !== null && $data['payout'] !== '') {
            $rawPayout = $data['payout'];
            if (!is_int($rawPayout) && !is_float($rawPayout) && !is_string($rawPayout)) {
                throw new RuntimeException('payout must be a number');
            }
            // Throws on anything that is not a decimal number: an amount that
            // cannot be read must never be recorded as 0.
            $explicitPayout = Amount::checkedForColumn(Amount::toUnits($rawPayout), 'payout');
        }
        // The ip column is varchar(45): exactly one address fits, a forwarding
        // chain does not, and an over-long value fails the INSERT under strict
        // sql_mode and rolls the conversion back. Whatever a caller hands in,
        // the row gets one valid address or nothing (p202StoredVisitorIp()
        // picks the address at the endpoints; this is the writer's own floor).
        $ip = trim((string) ($data['ip'] ?? ''));
        $data['ip'] = $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';

        $source = ConversionSource::tryFrom((string) ($data['source'] ?? ConversionSource::API->value));
        if ($source === null) {
            throw new RuntimeException('source "' . (string) $data['source'] . '" is not a ledger source');
        }
        $payable = !array_key_exists('payable', $data) || (bool) $data['payable'];
        $wantsReversal = !empty($data['reversal']);

        return [
            'clickId' => $clickId,
            'transactionId' => $transactionId,
            'convTime' => $convTime,
            'explicitPayout' => $explicitPayout,
            'data' => $data,
            'source' => $source,
            'payable' => $payable,
            'wantsReversal' => $wantsReversal,
            'consentWithheld' => ConsentWithheld::from($data),
            'confirmedBy' => ConfirmedBy::fromData($data),
            'matchedBy' => $matchedBy,
        ];
    }

    /**
     * The transactional body of record(): runs inside a transaction someone
     * else opened, which holds the source click's lock so concurrent and
     * retried requests serialise there. $click is the click as the lock
     * read it (clickTransaction() or lockClick()): the conversion credits
     * its latest visit.
     *
     * @param array<string, mixed> $prepared from prepareRecord()
     * @param array<string, mixed>|null $click
     * @return array<string, mixed>
     */
    private function recordLocked(int $userId, array $prepared, ?callable $clickSideUpdate, ?array $click): array
    {
        $clickId = (int) $prepared['clickId'];
        $transactionId = $prepared['transactionId'];
        $convTime = (int) $prepared['convTime'];
        $explicitPayout = $prepared['explicitPayout'];
        /** @var array<string, mixed> $data */
        $data = $prepared['data'];
        /** @var ConversionSource $source */
        $source = $prepared['source'];
        $payable = (bool) $prepared['payable'];
        $wantsReversal = (bool) $prepared['wantsReversal'];
        $consentWithheld = (bool) $prepared['consentWithheld'];
        /** @var ConfirmedBy $confirmedBy */
        $confirmedBy = $prepared['confirmedBy'];
        /** @var MatchMethod $matchedBy */
        $matchedBy = $prepared['matchedBy'];
        $ledger = new MysqlConversionLedger($this->conn);

        if ($click === null) {
            return ['convId' => 0, 'duplicate' => false, 'clickFound' => false, 'customerId' => null];
        }

        $clickCampaignId = (int) $click['aff_campaign_id'];
        // An unsigned legacy PurLink names an offer but cannot authorize a
        // route change. Check again under this lock: a re-click could have
        // moved the click since the endpoint resolved its SubID.
        if (isset($data['expected_campaign_id']) && (int) $data['expected_campaign_id'] !== $clickCampaignId) {
            throw new PurLinkCampaignChanged('The click no longer belongs to the PurLink campaign');
        }
        // A conversion whose own request refused refuses its click, under the
        // click's lock and in this transaction, a repeat of one included: no
        // conversion credited to the click is sent from then on (ConsentRefusal).
        if ($consentWithheld) {
            ConsentRefusal::record($this->conn, $clickId, $convTime);
        }
        // The currency the row's amount is in is stamped on it (RowCurrency);
        // without the columns (the upgrade has not run) the row is written
        // as before them and the upgrade stamps it.
        $stamped = RowCurrency::columnsPresent($this->conn);
        // The account's currency when the conversion happened, which a
        // conversion dated in the past (a replay, an import) may not be
        // the account's now (RowCurrency::inForceAt()).
        [$accountCurrency, $atConversion] = $stamped
            ? RowCurrency::inForceAt($this->conn, $userId, $convTime, false)
            : [RowCurrency::UNKNOWN, RowCurrency::BASIS_WRITTEN];
        $terms = $ledger->campaignTerms($clickCampaignId, $userId, $stamped ? $accountCurrency : null);

        // A reversal names the row it reverses by that row's transaction
        // id. It is its own row with its own key (never tx:<id>, which the
        // original holds), so a replay of the same reversal is a
        // duplicate and a second, different reversal of one sale is
        // refused rather than netting the sale twice. A payment platform's
        // reversal takes back its own sale under the id, never another
        // platform's (TransactionSale).
        $reverses = $prepared['reverses'] ?? null;
        $reversesCarried = false;
        $receiptTarget = null;
        if ($reverses !== null) {
            // One row of a goal sale reverseGoalSaleLocked() takes back.
        } elseif ($transactionId !== null && ($wantsReversal || ($explicitPayout !== null && $explicitPayout < 0))) {
            $expectation = $data['expected_reversal_target'] ?? null;
            $receiptTarget = TransactionSale::reversalTarget($this->conn, $userId, $clickId, $transactionId, $source,
                $stamped, lockClaim: true, allowHistoricalDirect: ($expectation['manual_direct'] ?? false) === true);
            $target = $receiptTarget['sale'];
            if ($expectation !== null && $expectation !== TransactionSale::reversalExpectation($receiptTarget)) {
                throw new ReversalException(
                    'The refund sale changed before it could be locked.',
                    ReversalException::TARGET_CHANGED
                );
            }
            if ($receiptTarget['event'] !== []) {
                return $this->reverseGoalSaleLocked($userId, $prepared, $clickSideUpdate, $click, $receiptTarget['event']);
            }
            if ($receiptTarget['unpaid']) {
                throw new ReversalException(
                    'The conversion with transaction id "' . $transactionId . '" on click ' . $clickId
                    . ' was tracked and paid nothing, so there is nothing to take back.',
                    ReversalException::NO_TARGET
                );
            }
            // A retry of a standalone negative correction has the original
            // transaction key. It is not an implicit reversal of itself.
            if ($target !== null && (int) $target['deleted'] === 0
                && ($wantsReversal || Amount::toUnits((string) $target['click_payout']) >= 0)) {
                $reverses = $target;
            } elseif ($target === null && !$receiptTarget['claimed'] && $wantsReversal && !empty($data['reverses_carried_value'])) {
                $reverses = $this->carriedValue($ledger, $clickId, $userId);
                $reversesCarried = $reverses !== null;
            }
            if ($reverses === null && ($wantsReversal || ($target !== null && DedupeKey::goalEvent((string) ($target['dedupe_key'] ?? '')) !== null))) {
                throw new ReversalException(
                    'There is no conversion with transaction id "' . $transactionId . '" on click ' . $clickId
                    . ' to reverse' . ($target !== null ? ' (it was deleted)' : '') . '.',
                    ReversalException::NO_TARGET
                );
            }
        } elseif ($wantsReversal) {
            throw new ReversalException(
                'A reversal needs the transaction id of the conversion it reverses.',
                ReversalException::NO_TARGET
            );
        }

        $keyedByOwnRow = false;
        $reversalRef = '1';
        if ($reverses !== null) {
            $reversalRef = trim((string) ($data['reversal_ref'] ?? ''));
            $reversalRef = $reversalRef !== '' ? $reversalRef : '1';
            $dedupeKey = DedupeKey::reversal((int) $reverses['conv_id'], $reversalRef);
        } elseif (isset($data['dedupe_key']) && $data['dedupe_key'] !== '') {
            $dedupeKey = (string) $data['dedupe_key'];
        } elseif ($transactionId !== null) {
            // tx:<id>, unless another payment platform's sale holds it here, or
            // a refund's own when its sale has not come, which leaves the sale tx:<id>.
            $dedupeKey = $explicitPayout !== null && $explicitPayout < 0 && !$source->isPaymentProvider()
                && !$this->keyIsHeld($clickId, DedupeKey::transaction($transactionId))
                ? $this->earlyRefundKey($clickId, $transactionId, trim((string) ($data['reversal_ref'] ?? '')))
                : TransactionSale::key($this->conn, $clickId, $transactionId, $source);
        } elseif ($terms['mode'] === PayoutMode::ACCUMULATE && $payable) {
            // With no id of its own an accumulating row would double the
            // money on every retry, so it is the campaign's one plain
            // conversion: once per click.
            $dedupeKey = DedupeKey::plainConversion();
        } else {
            $dedupeKey = DedupeKey::rowPlaceholder();
            $keyedByOwnRow = true;
        }
        if (strlen($dedupeKey) > DedupeKey::MAX_LENGTH) {
            throw new RuntimeException('dedupe key is longer than ' . DedupeKey::MAX_LENGTH . ' bytes');
        }

        // Idempotency: a key already on this click is a replay. The lookup
        // ignores `deleted` so it matches UNIQUE (click_id, dedupe_key)
        // and never collides on insert; `deleted` says whether the row it
        // matched still counts, since a deleted row keeps its key.
        $dupStmt = $this->conn->prepareWrite(
            'SELECT conv_id, customer_id, deleted, click_payout, superseded_reason FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key = ? LIMIT 1'
        );
        $this->conn->bind($dupStmt, 'is', [$clickId, $dedupeKey]);
        $dup = $this->conn->fetchOne($dupStmt);
        if ($dup !== null && $transactionId !== null && $dedupeKey === DedupeKey::transaction($transactionId)
            && ($explicitPayout === null || $explicitPayout >= 0) && self::isEarlyRefund($dup)) {
            // A refund recorded before refunds had a key of their own gives its sale its place.
            // Another refund of it may hold the key it would have now.
            $key = DedupeKey::earlyRefund($transactionId, '1');
            $this->rekey((int) $dup['conv_id'], $this->keyIsHeld($clickId, $key)
                ? DedupeKey::earlyRefund($transactionId, 'conv:' . (int) $dup['conv_id']) : $key);
            $dup = null;
        }
        if (
            $dup === null && $source === ConversionSource::PAYKICKSTART && $reverses !== null && !$reversesCarried
            && isset($data['reversal_replacement_fingerprint'])
        ) {
            // The exact alias above keeps tombstone retries idempotent. Only
            // one replacement can stand at the provider's time, regardless of
            // the amount. Check under the click lock before writing either one.
            $prefix = DedupeKey::reversal(
                (int) $reverses['conv_id'],
                DedupeKey::refundReplacement($data['reversal_replacement_fingerprint'])
            );
            $existing = $this->conn->prepareWrite(
                'SELECT conv_id, customer_id, deleted, dedupe_key FROM 202_conversion_logs'
                . ' WHERE click_id = ? AND dedupe_key LIKE ? AND user_id = ? AND source = ? AND deleted = 0'
                . ' ORDER BY dedupe_key LIMIT 1'
            );
            $this->conn->bind($existing, 'isis', [$clickId, $prefix . '%', $userId, $source->value]);
            $dup = $this->conn->fetchOne($existing);
            if ($dup !== null) {
                $dedupeKey = (string) $dup['dedupe_key'];
            }
        }
        if ($dup !== null) {
            // A repeat that refuses tightens the row it repeats, under the
            // click's lock; nothing loosens it (ConsentWithheld). A delivery
            // already sent stays sent.
            if ($consentWithheld && ConsentWithheld::columnPresent($this->conn)) {
                $tighten = $this->conn->prepareWrite(
                    'UPDATE 202_conversion_logs SET consent_withheld = 1'
                        . ' WHERE conv_id = ? AND user_id = ? AND consent_withheld = 0'
                );
                $this->conn->bind($tighten, 'ii', [(int) $dup['conv_id'], $userId]);
                $this->conn->executeUpdate($tighten);
            }
            $stated = $explicitPayout === null || !empty($data['payout_defaulted']) ? null : Amount::fromUnits($explicitPayout);
            BotHold::confirm($this->conn, $userId, (int) $dup['conv_id'], $confirmedBy, $stated, time(), RowCurrency::read($data['currency'] ?? null) ?: null);

            return [
                'convId' => (int) $dup['conv_id'],
                'duplicate' => true,
                'clickFound' => true,
                'customerId' => $dup['customer_id'] !== null ? (int) $dup['customer_id'] : null,
                'dedupeKey' => $dedupeKey,
                'deleted' => (int) $dup['deleted'] === 1,
            ];
        }

        $shopifyPartial = $reverses !== null && !$reversesCarried
            && $source === ConversionSource::SHOPIFY && ($reverses['source'] ?? null) === ConversionSource::SHOPIFY->value;
        $partial = $reverses !== null && !$reversesCarried && !$shopifyPartial
            && !empty($data['reverses_partially']) && ReversalCap::columnsPresent($this->conn);
        if ($reverses !== null && !$shopifyPartial && !$partial) {
            // The carried value stands for every sale before the ledger: each
            // transaction id is taken back from it once.
            $otherStmt = $this->conn->prepareWrite(
                'SELECT conv_id, dedupe_key FROM 202_conversion_logs
                 WHERE click_id = ? AND reverses_conv_id = ? AND deleted = 0'
                . ($reversesCarried ? ' AND transaction_id = ?' . TransactionSale::restriction('source', $source) : '')
                . ' ORDER BY conv_id LIMIT 1'
            );
            $this->conn->bind(
                $otherStmt,
                $reversesCarried ? 'iis' : 'ii',
                $reversesCarried ? [$clickId, (int) $reverses['conv_id'], $transactionId] : [$clickId, (int) $reverses['conv_id']]
            );
            $other = $this->conn->fetchOne($otherStmt);
            if ($other !== null && $reversesCarried) {
                throw new ReversalException(
                    'Transaction id "' . $transactionId . '" was already taken back from the value click ' . $clickId
                    . ' carried from before the upgrade, by conversion ' . (int) $other['conv_id'] . '.',
                    ReversalException::CONFLICT
                );
            }
            if ($other !== null) {
                throw new ReversalException(
                    'Conversion ' . (int) $reverses['conv_id'] . ' (transaction id "' . $transactionId
                    . '") was already reversed by conversion ' . (int) $other['conv_id']
                    . ' (' . (string) $other['dedupe_key'] . '); a sale can be reversed once.',
                    ReversalException::CONFLICT
                );
            }
        }

        // One conversion per click for id-less pixels and postbacks. This
        // is the authoritative check: it reads whether any visit is a lead
        // after the click's lock, which opened record()'s transaction
        // (clickTransaction()), so a second id-less request waits on the
        // first's commit and then sees the lead.
        $oncePerClick = !empty($data['once_per_click'])
            || (!empty($data['once_per_click_unkeyed']) && $keyedByOwnRow);
        if ($oncePerClick && (int) ($click['click_lead'] ?? 0) === 1) {
            // A refund is no report of the sale.
            if (empty($data['reversal']) && ($explicitPayout ?? 0) >= 0) {
                $stated = $explicitPayout === null || !empty($data['payout_defaulted']) ? null : Amount::fromUnits($explicitPayout);
                $this->confirmIdlessSale($userId, $clickId, $confirmedBy, $stated, RowCurrency::read($data['currency'] ?? null) ?: null);
            }

            return ['convId' => 0, 'duplicate' => true, 'clickFound' => true, 'customerId' => null];
        }

        // A click converted before the ledger holds its value only in its
        // cache; carry it into the ledger before this row changes it.
        $ledger->ensureManaged($clickId, $userId);

        // Shopify and other networks cannot distinguish a new refund from a
        // replay of a debit imported for this sale. Exact retries returned above.
        if ($reverses !== null && !$reversesCarried
            && $this->linkedDebitUnits($userId, (int) $reverses['conv_id']) > 0
        ) {
            throw new ReversalException(
                'Review the existing debit on this purchase before recording another reversal.',
                ReversalException::CONFLICT,
                needsReview: true
            );
        }

        $money = [];
        $reversalCap = null;
        $reversalRequested = null;
        // What the refund states, in its sale's money: every cap below compares the two.
        $saleMoney = $reverses !== null && $stamped ? $this->rowMoney((int) $reverses['conv_id']) : null;
        $refund = null;
        if ($saleMoney !== null && $explicitPayout !== null) {
            $refund = $prepared['refund'] ?? $this->refundMoney(
                abs($explicitPayout), $saleMoney, $source, $data['currency'] ?? null, $prepared['sent'] ?? null, $accountCurrency, $userId
            );
            if ($refund === null) {
                throw self::noRate($transactionId, $clickId, $saleMoney['currency']);
            }
            $explicitPayout = -$refund['units'];
        }
        if ($reverses !== null && $reversesCarried) {
            // Capped under the lock, so concurrent refunds cannot take back more than is left.
            $left = $this->carriedLeft($reverses, $userId);
            if ($left <= 0) {
                throw new ReversalException(
                    'Nothing is left of the value click ' . $clickId . ' carried from before the upgrade to take'
                    . ' transaction id "' . $transactionId . '" back from.',
                    ReversalException::NO_TARGET
                );
            }
            $amountUnits = -min(abs($explicitPayout ?? $left), $left);
        } elseif ($shopifyPartial) {
            // The click transaction serializes refunds. Sum all live reversals,
            // including those made by another source, before limiting this one.
            $left = $this->creditedOf($reverses, $userId);
            if ($left <= 0) {
                throw new ReversalException('Nothing remains of this sale to refund.', ReversalException::CONFLICT);
            }
            $amountUnits = -min(abs($explicitPayout ?? $left), $left);
            if (ReversalCap::columnsPresent($this->conn)) {
                $reversalCap = $left;
                $saleUnits = Amount::toUnits((string) $reverses['click_payout']);
                $reversalRequested = min(abs($explicitPayout ?? $saleUnits), $saleUnits);
            }
        } elseif ($reverses !== null) {
            // Capped here, under the click's lock: a caller's own read of the
            // sale, made before the lock, misses a sale still committing (R4CE).
            $saleUnits = abs(Amount::toUnits((string) $reverses['click_payout']));
            if (!empty($data['cap_at_sale']) && $explicitPayout !== null && abs($explicitPayout) > $saleUnits) {
                $explicitPayout = $saleUnits;
            }
            if ($partial) {
                $reversalRequested = min(abs($explicitPayout ?? $saleUnits), $saleUnits);
                // Read under the click's lock, so two refunds of one sale cannot both take its last credit.
                $left = $this->creditedOf($reverses, $userId);
                if ($left <= 0) {
                    throw new ReversalException(
                        'Conversion ' . (int) $reverses['conv_id'] . ' (transaction id "' . $transactionId
                        . '") is already reversed in full; nothing of it is left to take back.',
                        ReversalException::CONFLICT
                    );
                }
                $reversalCap = $left;
                if ($explicitPayout !== null ? abs($explicitPayout) > $left : $left < $saleUnits) {
                    $explicitPayout = $left;
                }
            }
            $amountUnits = -abs($explicitPayout ?? Amount::toUnits((string) $reverses['click_payout']));
            if ($explicitPayout === null && ($saleMoney['stated_units'] ?? null) !== null) {
                $money = ['stated_units' => -abs($saleMoney['stated_units']), 'stated_currency' => $saleMoney['stated_currency']];
            }
        } elseif ($explicitPayout !== null) {
            $money = $stamped
                ? $this->statedMoney($explicitPayout, $data['currency'] ?? null, $source, $terms['paid_in'], $accountCurrency, 'on click ' . $clickId)
                : ['units' => $explicitPayout, 'currency' => RowCurrency::UNKNOWN];
            if ($money['currency'] === $accountCurrency) {
                $money['basis'] = $atConversion;
            }
            $amountUnits = $money['units'];
        } elseif ($terms['mode'] === PayoutMode::ACCUMULATE || Amount::toUnits((string) ($click['click_payout'] ?? '0')) < 0) {
            // Also when a refund left the click below 0, which is no sale's worth.
            $amountUnits = Amount::toUnits($terms['default_payout']);
            // The campaign's payout is kept in the account's currency now.
            $money = ['currency' => $stamped ? RowCurrency::ofAccount($this->conn, $userId) : RowCurrency::UNKNOWN];
        } else {
            $amountUnits = Amount::toUnits((string) ($click['click_payout'] ?? '0'));
            // The click's payout (or its cached total, for a repeat
            // conversion) was set in the currency of its click's time.
            if ($stamped) {
                [$atClick, $basis] = RowCurrency::inForceAt($this->conn, $userId, (int) ($click['click_time'] ?? 0), true);
                $money = ['currency' => $atClick, 'basis' => $basis];
            }
        }
        if ($reverses !== null) {
            // A refund is in its sale's currency, as every reversal is; a cap leaves what was stated behind.
            $money['currency'] = $saleMoney['currency'] ?? RowCurrency::UNKNOWN;
            if (isset($refund['stated_units']) && $amountUnits === -$refund['units']) {
                $money = ['stated_units' => -$refund['stated_units'], 'stated_currency' => $refund['stated_currency']] + $money;
            }
        }
        // The campaign's default, or the click's cached total for a repeat
        // conversion, can be out of range too: refused, never clamped (Y5N2).
        Amount::checkedForColumn($amountUnits, $explicitPayout !== null ? 'payout' : 'default payout');
        $rowCurrency = $money['currency'] ?? $accountCurrency;
        $rowBasis = $money['basis'] ?? RowCurrency::BASIS_WRITTEN;
        $statedUnits = $money['stated_units'] ?? null;
        $statedCurrency = $statedUnits !== null ? ($money['stated_currency'] ?? null) : null;
        $payout = (float) Amount::fromUnits($amountUnits);
        $campaignId = isset($data['campaign_id']) ? (int) $data['campaign_id'] : $clickCampaignId;
        $clickTime = isset($data['click_time']) ? (int) $data['click_time'] : (int) ($click['click_time'] ?? 0);

        // LTV: resolve the customer AFTER the click lock and dedup guard
        // (lock ordering: click → customer → ledger → line items) so replays
        // never double-count. A conversion with no identity signal records
        // unlinked, exactly as before the LTV feature.
        $customerId = empty($data['skip_ltv']) ? $this->resolveCustomer($userId, $clickId, $data, $convTime) : null;

        // Line items and CRM fields belong to a customer (its revenue event,
        // its record). With none resolved they have nowhere to go: a caller
        // that can be answered asked to be refused, here, before the row is
        // written (the transaction rolls back what the click lock and
        // ensureManaged() touched); a pixel keeps its conversion, and the
        // result names what was not stored so it can say so.
        $ltvDropped = [];
        if ($customerId === null && empty($data['skip_ltv'])) {
            foreach (['items', 'customer_crm'] as $field) {
                if (!empty($data[$field])) {
                    $ltvDropped[] = $field;
                }
            }
            if ($ltvDropped !== [] && !empty($data['ltv_requires_customer'])) {
                throw new LtvDataWithoutCustomer($ltvDropped);
            }
        }

        $columns = ['click_id', 'transaction_id', 'campaign_id', 'click_payout', 'user_id', 'click_time', 'conv_time'];
        $types = 'isisiii';
        $values = [$clickId, $transactionId, $campaignId, Amount::fromUnits($amountUnits), $userId, $clickTime, $convTime];

        if ($customerId !== null) {
            $columns[] = 'customer_id';
            $types .= 'i';
            $values[] = $customerId;
        }

        // These columns are NOT NULL with no DB default. Callers that have the
        // context (the legacy pixel/postback paths) pass them in $data; callers
        // that don't (the V3 API) would otherwise omit them entirely, and the
        // INSERT then fails under STRICT sql_mode with "Field doesn't have a
        // default value" — silently dropping the conversion. Always include them,
        // using the caller's value when supplied and a sensible default otherwise.
        $legacyDefaults = [
            'time_difference' => !empty($data['legacy_time_difference'])
                ? self::legacyTimeDifference($clickTime, $convTime)
                : (string) max(0, $convTime - $clickTime),
            'ip' => '',
            'pixel_type' => 0,
            'user_agent' => '',
        ];
        foreach (['time_difference' => 's', 'ip' => 's', 'pixel_type' => 'i', 'user_agent' => 's'] as $col => $type) {
            $value = array_key_exists($col, $data) ? $data[$col] : $legacyDefaults[$col];
            $columns[] = $col;
            $types .= $type;
            $values[] = $type === 'i' ? (int) $value : (string) $value;
        }

        // Provenance: what produced this row and what it is linked to.
        $sourceRef = isset($data['source_ref']) && $data['source_ref'] !== '' ? (string) $data['source_ref'] : null;
        if ($reverses !== null) {
            $sourceRef = SourceRef::conversion((int) $reverses['conv_id']);
        }
        $eventName = isset($data['event_name']) && $data['event_name'] !== '' ? (string) $data['event_name'] : null;
        array_push($columns, 'source', 'source_ref', 'event_name', 'payable', 'reverses_conv_id', 'dedupe_key');
        $types .= 'sssiis';
        array_push(
            $values,
            $source->value,
            $sourceRef,
            $eventName,
            $payable ? 1 : 0,
            $reverses !== null ? (int) $reverses['conv_id'] : null,
            $dedupeKey
        );
        if ($stamped) {
            array_push($columns, 'currency', 'stated_amount', 'stated_currency', 'currency_basis');
            $types .= 'sssi';
            array_push($values, $rowCurrency, $statedUnits !== null ? Amount::fromUnits($statedUnits) : null, $statedCurrency, $rowBasis);
        }
        if ($reversalCap !== null) {
            array_push($columns, 'reversal_cap', 'reversal_requested');
            $types .= 'ss';
            array_push(
                $values,
                Amount::fromUnits($reversalCap),
                $reversalRequested === null ? null : Amount::fromUnits($reversalRequested)
            );
        }
        // A refusal is written by the row's own INSERT, so it cannot be lost
        // between the request and the send. Without the column (the 1.9.80
        // upgrade has not run) the row is not queued for a destination.
        $refusalStored = $consentWithheld && ConsentWithheld::columnPresent($this->conn);
        if ($refusalStored) {
            $columns[] = ConsentWithheld::COLUMN;
            $types .= 'i';
            $values[] = 1;
        }
        $consentState = ConsentState::forConversion($this->conn, $clickId, $consentWithheld);
        if ($consentState !== null) {
            $columns[] = ConsentState::COLUMN;
            $types .= 's';
            $values[] = $consentState;
        }
        if ($payable && $explicitPayout === 0 && $amountUnits === 0 && $reverses === null
            && !($data['payout_defaulted'] ?? false)
            && ExplicitZeroPayout::columnPresent($this->conn)
        ) {
            $columns[] = ExplicitZeroPayout::COLUMN;
            $types .= 'i';
            $values[] = 1;
        }
        if ($confirmedBy !== ConfirmedBy::NOT_RECORDED && ConfirmedBy::columnPresent($this->conn)) {
            $columns[] = ConfirmedBy::COLUMN;
            $types .= 's';
            $values[] = $confirmedBy->value;
        }
        if ($transactionId !== null && $payable && $amountUnits > 0 && $reverses === null
            && !$consentWithheld && empty($data['skip_bridge']) && !$source->isPaymentProvider()
            && $source !== ConversionSource::GOAL
            && PaidConfirmation::acceptsNewSale($this->conn, $userId)) {
            $columns[] = 'maxx_paid_confirmed';
            $types .= 'i';
            $values[] = PaidConfirmation::AWAITING_PROVIDER;
        }
        if (IngestionTime::columnPresent($this->conn, true)) {
            $columns[] = IngestionTime::COLUMN;
            $types .= 'i';
            $values[] = time();
        }
        // Last: prepareInsert() drops it while the 1.9.79 upgrade has not added it.
        $columns[] = 'match_method';
        $types .= 's';
        $values[] = $matchedBy->value;

        $insert = static fn (array $columns): string => 'INSERT INTO 202_conversion_logs (' . implode(', ', $columns)
            . ', deleted) VALUES (' . rtrim(str_repeat('?, ', count($columns)), ', ') . ', 0)';
        [$stmt, $named] = MatchMethod::prepareInsert($this->conn, $insert($columns), $insert(array_slice($columns, 0, -1)));
        if (!$named) {
            $types = substr($types, 0, -1);
            $values = array_slice($values, 0, -1);
        }
        $this->conn->bind($stmt, $types, $values);
        $convId = $this->conn->executeInsert($stmt);
        if ($convId <= 0) {
            throw new RuntimeException('conversion insert for click ' . $clickId . ' returned no id');
        }
        // Nothing of a visitor who refused is kept for an ad platform.
        $contactHashes = $data['contact_hashes'] ?? [];
        $hashesLeftOut = $contactHashes !== [] && ($consentWithheld || ConsentRefusal::stands($this->conn, $clickId));
        if ($consentWithheld) {
            ContactHashes::forget($this->conn, $userId, 'click_id', [$clickId]);
        } elseif (!$hashesLeftOut) {
            ContactHashes::store($this->conn, $userId, $convId, $contactHashes, time());
        }

        // A verified refund may precede the provider's sale notification.
        // Bind the shared transaction now, in the reversal transaction, so
        // a retry cannot acquire a second target after another provider pays.
        if ($reverses !== null && !$reversesCarried && $source->isPaymentProvider()
            && isset($data['expected_reversal_target']) && ($receiptTarget['claimed'] ?? false) === false
            && $reverses['source'] !== $source->value) {
            (new ProviderReceipt($source, $transactionId, null))->claim(
                $this->conn, $userId, $clickId, (int) $reverses['conv_id']
            );
        }
        $receipt = $data['provider_receipt'] ?? null;
        if ($receipt instanceof ProviderReceipt && $payable && $amountUnits > 0 && $reverses === null) {
            if ($receipt->provider !== $source || $receipt->transactionId !== $transactionId) {
                throw new \LogicException('Verified provider receipt disagrees with the conversion.');
            }
            $receipt->claim($this->conn, $userId, $clickId, $convId);
            if ($source === ConversionSource::SHOPIFY && ($data['shopify_order_refunded'] ?? false) === true) {
                PaidConfirmation::rememberRefundedShopifyOrder($this->conn, $userId, $clickId, $convId);
            }
        }

        if (str_starts_with($dedupeKey, 'row-pending:')) {
            $dedupeKey = DedupeKey::row($convId);
            $this->rekey($convId, $dedupeKey);
        }

        // LTV: append the purchase to the revenue ledger (source of truth),
        // bump the customer's cached rollups, attach product line items, and
        // cache the customer on the click. All inside this transaction.
        if ($customerId !== null) {
            // The revenue event is in the row's currency, as the row is.
            $currency = $rowCurrency !== RowCurrency::UNKNOWN
                ? $rowCurrency
                : $this->customers->currencyAt($userId, $convTime);
            // A negative payout is a correction. Ledger it as an
            // adjustment: recording it as a "purchase" would bump
            // order_count while draining revenue, corrupting LTV/AOV.
            $eventType = $payout < 0 ? 'adjustment' : 'purchase';
            // A delayed sale may already be in the customer ledger. Link
            // the locked receipt to this conversion so a void unwinds it once.
            $import = $transactionId !== null && $reverses === null
                ? $this->customers->importedPayment($userId, $transactionId)
                : null;
            if ($import !== null) {
                // An unlinked correction may name either the imported
                // refund or its parent. Neither can be debited a second time.
                if ($eventType !== 'purchase') {
                    throw new LedgerIntegrityException('Review the existing imported transaction before applying a correction.');
                }
                if ($import['customer_id'] !== $customerId || $import['transaction_id'] !== $transactionId
                    || $import['event_type'] !== 'purchase' || $import['currency'] !== $currency
                    || Amount::toUnits($import['amount']) !== $amountUnits) {
                    throw new LedgerIntegrityException('The sale differs from the imported payment. Review the customer ledger.');
                }
                $link = $this->conn->prepareWrite(
                    'UPDATE 202_revenue_events SET conv_id = ?, click_id = ?
                     WHERE user_id = ? AND event_id = ? AND conv_id IS NULL AND click_id IS NULL'
                );
                $this->conn->bind($link, 'iiii', [$convId, $clickId, $userId, $import['event_id']]);
                if ($this->conn->executeUpdate($link) !== 1) {
                    throw new LedgerIntegrityException('The imported payment already belongs to another conversion.');
                }
                // A customer sync must see the new click and conversion even
                // when the purchase predates the last sync and totals stay put.
                $this->customers->stampCustomer($userId, $customerId, time());
                $eventId = $import['event_id'];
            } else {
                $ledgerEvent = $this->customers->insertRevenueEvent($userId, $customerId, [
                    'event_type' => $eventType,
                    'amount' => $payout,
                    'currency' => $currency,
                    'occurred_at' => $convTime,
                    'source' => 'conversion',
                    'conv_id' => $convId,
                    'click_id' => $clickId,
                    'transaction_id' => $transactionId,
                ], $convTime);
                if ($transactionId !== null && $reverses === null) {
                    $this->customers->retryIfImported($userId, $transactionId);
                }

                if ($ledgerEvent['inserted']) {
                    $this->customers->applyEventToRollups($userId, $customerId, $eventType, $payout, $convTime, $convTime);
                }
                $eventId = $ledgerEvent['inserted'] ? $ledgerEvent['eventId'] : null;
            }
            if ($eventId !== null) {
                $items = $data['items'] ?? [];
                if (!is_array($items)) {
                    // Skipped, the sale was recorded without its items.
                    throw new RuntimeException('items must be a list of line items');
                }
                if ($items !== []) {
                    $this->customers->insertLineItems($userId, $eventId, $items, $currency, $convTime, $payout);
                }
            }

            $this->customers->stampClickCustomer($clickId, $customerId);
        }

        // The traffic source's server-to-server postbacks for this row
        // (every conversion endpoint asks for them), queued in the notification
        // outbox in this transaction: the row and the promise to announce it
        // commit together, so a send that fails after the commit — or never
        // starts — is retried by the worker instead of being lost with the
        // request. A reversal is not a new conversion and announces nothing,
        // and an inferred click is not one to tell an ad platform about.
        if (!empty($data['notify_traffic_source']) && $reverses === null && !$matchedBy->isInferred()) {
            $this->outbox()->queueReached(
                $userId,
                $convId,
                $clickId,
                $eventName ?? '',
                Amount::fromUnits($amountUnits),
                $dedupeKey,
                $transactionId,
                null,
                $consentWithheld
            );
        }

        // The account's destinations (ad platforms), queued in this transaction; only a
        // paid sale. A failure to queue is logged and loses the send, never the conversion.
        if ($reverses === null && $amountUnits >= 0 && $payable && $consentWithheld && !$refusalStored) {
            error_log('Conversion ' . $convId . ' of user ' . $userId . ' was recorded but not queued for its'
                . ' destinations: its request withheld consent, and the 1.9.80 upgrade has not added'
                . ' the column that keeps that.');
        } elseif ($reverses === null && $amountUnits >= 0 && $payable) {
            try {
                $this->conn->withSavepoint(fn (): int => (new DestinationQueue($this->conn))->queueConversion($userId, $convId, $campaignId, time()));
            } catch (Throwable $e) {
                if (Connection::isRetryableLockError($e) || $this->conn->isRollbackOnly()) {
                    throw $e;
                }
                error_log('Conversion ' . $convId . ' of user ' . $userId . ' was recorded but not queued for its destinations: ' . $e->getMessage());
            }
        } elseif ($reverses !== null && $payable) {
            // A refund goes back as a correction to the destinations that take one and had the sale.
            try {
                $this->conn->withSavepoint(fn (): int => (new DestinationQueue($this->conn))->queueCorrections($userId, $convId, (int) $reverses['conv_id'], time()));
            } catch (Throwable $e) {
                if (Connection::isRetryableLockError($e) || $this->conn->isRollbackOnly()) {
                    throw $e;
                }
                error_log('Refund ' . $convId . ' of user ' . $userId . ' was recorded but not queued as a correction for its destinations: ' . $e->getMessage());
            }
        }

        if ($reverses !== null && !isset($prepared['reverses'])) { // else a part of reverseGoalSaleLocked()'s
            $this->queueMaxxRefund($userId, $prepared, [['reversal' => $convId, 'sale' => (int) $reverses['conv_id'], 'units' => -$amountUnits]], $reversalRef);
        }

        if ($clickSideUpdate !== null) {
            $clickSideUpdate($clickId, $payout);
        }

        $ledger->recompute($clickId, $clickCampaignId, $userId);
        $ledger->enqueue(array_values(array_filter([$convId, $reverses !== null ? (int) $reverses['conv_id'] : null])), 'recorded');
        if ($transactionId !== null && $reverses === null && $payable && $amountUnits >= 0
            && $source !== ConversionSource::GOAL && $source !== ConversionSource::APP_INSTALL) {
            $this->settleEarlyRefunds($userId, $clickId, $transactionId);
        }
        if ($reverses !== null && !$reversesCarried && !isset($prepared['reverses'])) {
            $this->deleteEarlyRefundsTaken($userId, $prepared, [$reverses]);
        }

        $result = [
            'convId' => $convId, 'duplicate' => false, 'clickFound' => true, 'customerId' => $customerId,
            'dedupeKey' => $dedupeKey,
            'reversesConvId' => $reverses !== null ? (int) $reverses['conv_id'] : null,
            // for the bridge's payload
            'campaignId' => $campaignId, 'clickTime' => $clickTime, 'payout' => $payout,
            // The currency the amount is in (RowCurrency), and whether it is
            // an amount sent in another currency that no kept rate converted.
            'currency' => $rowCurrency,
            'unconverted' => $stamped && $statedUnits === null && $rowCurrency !== $accountCurrency,
            // LTV fields recorded nowhere, as no customer resolved
            'ltvDropped' => $ltvDropped,
            // The hashed email and phone, not kept as the visitor refused
            'hashesLeftOut' => $hashesLeftOut,
        ];

        if ($receipt instanceof ProviderReceipt && !$consentWithheld && empty($data['skip_bridge'])) {
            $payload = self::bridgePayload($prepared, $result, false);
            if ($payload['paid_order'] && $result['reversesConvId'] === null) {
                // The click lock and receipt own this conversion. An outbox failure
                // must roll back both, so a provider retry can safely do all three.
                $result['pairedWebhookId'] = PaidConfirmation::enqueueRecorded($this->conn, $userId, $payload);
            }
        }
        // The accounts' other webhooks. A reversal or a negative amount is never a conversion;
        // Maxx alone is told of a reversal (queueMaxxRefund()).
        if (empty($data['skip_bridge']) && $reverses === null && (float) $payout >= 0) {
            $this->queueConversionEvent($userId, $prepared, $result);
        }

        return $result;
    }

    /** Whether a row holds the dedupe key on the click, deleted ones included. */
    private function keyIsHeld(int $clickId, string $dedupeKey): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key = ? LIMIT 1');
        $this->conn->bind($stmt, 'is', [$clickId, $dedupeKey]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Tell Maxx the ledger took money back (MaxxRefund), in this transaction.
     * A failure to queue is logged and the refund stands, except a lock
     * error: that ends the transaction and the refund with it, so it is
     * passed on for the transaction's owner to retry.
     *
     * @param array<string, mixed> $prepared from prepareRecord(), of the refund
     * @param non-empty-list<array{reversal: int, sale: int, units: int}> $parts the rows it reversed
     */
    private function queueMaxxRefund(int $userId, array $prepared, array $parts, string $reference): void
    {
        if (!$prepared['payable'] || !empty($prepared['data']['skip_bridge'])) {
            return;
        }
        try {
            $this->conn->withSavepoint(function () use ($userId, $prepared, $parts, $reference): void {
                MaxxRefund::queue($this->conn, $userId, $parts, (int) $prepared['convTime'], $reference);
            });
        } catch (Throwable $e) {
            if (Connection::isRetryableLockError($e) || $this->conn->isRollbackOnly()) {
                throw $e;
            }
            error_log('The refund by conversion ' . $parts[0]['reversal'] . ' of user ' . $userId . ' was recorded but was not queued for Maxx: '
                . $e->getMessage());
        }
    }

    /**
     * An authenticated report without a transaction id, on a click that has
     * converted: it confirms the one conversion a pixel or postback without
     * an id recorded there (BotHold). Several could each be the one, so none
     * is confirmed.
     */
    private function confirmIdlessSale(int $userId, int $clickId, ConfirmedBy $confirmedBy, ?string $stated, ?string $currency): void
    {
        if (!$confirmedBy->authenticated()) {
            return;
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND transaction_id IS NULL'
                . ' AND reverses_conv_id IS NULL AND deleted = 0 AND superseded_by IS NULL AND source IN (?, ?, ?, ?) LIMIT 2'
        );
        $this->conn->bind($stmt, 'iissss', [
            $clickId, $userId, ConversionSource::PIXEL->value, ConversionSource::POSTBACK->value,
            ConversionSource::UNIVERSAL_PIXEL->value, ConversionSource::LEGACY_PIXEL->value,
        ]);
        $rows = $this->conn->fetchAll($stmt);
        if (count($rows) === 1) {
            BotHold::confirm($this->conn, $userId, (int) $rows[0]['conv_id'], $confirmedBy, $stated, time(), $currency);
        }
    }

    /**
     * Whether the holder of tx:<id> is a refund whose sale had not come, not a sale.
     *
     * @param array<string, mixed> $holder
     */
    private static function isEarlyRefund(array $holder): bool
    {
        return Amount::toUnits((string) ($holder['click_payout'] ?? '0')) < 0
            && ($holder['superseded_reason'] ?? null) !== SupersededReason::PRE_LEDGER->value;
    }

    private function rekey(int $convId, string $dedupeKey): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_conversion_logs SET dedupe_key = ? WHERE conv_id = ?');
        $this->conn->bind($stmt, 'si', [$dedupeKey, $convId]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new RuntimeException('conversion ' . $convId . ': its dedupe key was not written');
        }
    }

    /**
     * The key of a refund whose sale has not come. A sale is reversed once,
     * so a different refund of the same transaction is refused.
     */
    private function earlyRefundKey(int $clickId, string $transactionId, string $ref): string
    {
        $key = DedupeKey::earlyRefund($transactionId, $ref !== '' ? $ref : '1');
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key LIKE ? AND dedupe_key <> ? AND deleted = 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'iss', [$clickId, DedupeKey::earlyRefunds($transactionId) . '%', $key]);
        $other = $this->conn->fetchOne($stmt);
        if ($other !== null) {
            throw new ReversalException(
                'A refund of transaction id "' . $transactionId . '" is already on file as conversion ' . (int) $other['conv_id']
                . ', before its sale; a sale can be reversed once.',
                ReversalException::CONFLICT
            );
        }

        return $key;
    }

    /**
     * settleEarlyRefunds() for the goals engine, in its transaction: called
     * once every row of the event is written, so the refund is taken from
     * all of the sale's paid goals.
     */
    public function settleEarlyRefundsInTransaction(int $userId, int $clickId, string $transactionId): void
    {
        $this->conn->joinTransaction(fn () => $this->settleEarlyRefunds($userId, $clickId, $transactionId));
    }

    /**
     * Take a refund that came before its sale off the sale now on file. The
     * row that stood for it is deleted and the refund recorded again as the
     * reversal it is, from what that row kept, so its currency, customer and
     * destinations follow the one path every reversal takes.
     *
     * The sale is recorded whatever becomes of the refund. One that cannot
     * be taken off it (no rate between their currencies, its own is not
     * recorded, or the customer's ledger holds a debit of the sale to review)
     * stays on file as it is, until the refund sent again is
     * recorded as the reversal (deleteEarlyRefundsTaken()). One of a sale already refunded is
     * deleted, as the same refund sent after its sale is refused: a sale is
     * taken back once.
     */
    private function settleEarlyRefunds(int $userId, int $clickId, string $transactionId): void
    {
        $prefix = DedupeKey::earlyRefunds($transactionId);
        foreach ($this->earlyRefunds($userId, $clickId, $transactionId) as $early) {
            $source = ConversionSource::from((string) $early['source']);
            $sale = TransactionSale::reversalTarget($this->conn, $userId, $clickId, $transactionId, $source, false, lockClaim: true)['sale'];
            if ($sale === null || (int) $sale['deleted'] === 1) {
                continue; // nothing it can be taken from
            }
            $key = (string) $early['dedupe_key'];
            $data = [
                'click_id' => $clickId,
                'transaction_id' => $transactionId,
                'payout' => (string) ($early['stated_amount'] ?? $early['click_payout']),
                'reversal' => true,
                'reversal_ref' => str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : '1',
                'source' => $source->value,
                'customer_id' => $early['customer_id'],
                'confirmed_by' => ConfirmedBy::fromStored($early['confirmed_by'] ?? null),
                ConsentWithheld::COLUMN => (int) ($early[ConsentWithheld::COLUMN] ?? 0) === 1,
                // A payment platform's refund takes back at most what its sale still credits (Processor).
                'cap_at_sale' => $source->isPaymentProvider(),
                'reverses_partially' => $source->isPaymentProvider(),
            ];
            foreach (['conv_time', 'click_time', 'campaign_id', 'time_difference', 'ip', 'pixel_type', 'user_agent', 'event_name'] as $kept) {
                $data[$kept] = $early[$kept];
            }
            $matchedBy = MatchMethod::tryFrom((string) ($early['match_method'] ?? '')) ?? MatchMethod::UNKNOWN;
            $stated = RowCurrency::read($early['stated_currency'] ?? null);
            $prepared = $this->prepareRecord($data, $matchedBy) + ['sent' => [
                'currency' => $stated !== RowCurrency::UNKNOWN ? $stated : RowCurrency::read($early['currency'] ?? null),
                'recorded' => $stated === RowCurrency::UNKNOWN ? null : [
                    'stated' => Amount::toUnits((string) $early['stated_amount']),
                    'units' => Amount::toUnits((string) $early['click_payout']),
                    'currency' => RowCurrency::read($early['currency'] ?? null),
                ],
            ]];
            try {
                $this->conn->withSavepoint(function () use ($early, $userId, $clickId, $prepared): void {
                    $this->softDeleteLocked((int) $early['conv_id'], $userId, $clickId);
                    $click = (new MysqlConversionLedger($this->conn))->lockClick($clickId, $userId);
                    $this->recordLocked($userId, $prepared, null, $click);
                });
            } catch (ReversalException | AmountOutOfRange | LedgerIntegrityException $e) {
                $refused = $e instanceof ReversalException && $e->kind === ReversalException::CONFLICT && !$e->needsReview;
                if ($refused) {
                    $this->softDeleteLocked((int) $early['conv_id'], $userId, $clickId);
                }
                error_log('p202 conversion ' . (int) $early['conv_id'] . ', a refund that came before its sale, was '
                    . ($refused ? 'deleted' : 'left as it was recorded') . ' when the sale arrived: ' . $e->getMessage());
            }
        }
    }

    /**
     * Delete the refunds settleEarlyRefunds() left on file beside their sale
     * that the refund just recorded stands for: every one once nothing of
     * the sale is left, as a sale is taken back once, and else only the same
     * refund sent again. Another refund of a part keeps its row, which is the
     * only record of it.
     *
     * The same refund is one under the same reference; sent without one, it
     * also states the same amount or none. A payment platform sends its
     * parts under one transaction id, so its resend cannot be told from a
     * second part.
     *
     * @param array<string, mixed> $prepared from prepareRecord(), of the refund
     * @param non-empty-list<array<string, mixed>> $sales the rows it could be taken from
     */
    private function deleteEarlyRefundsTaken(int $userId, array $prepared, array $sales): void
    {
        $clickId = (int) $prepared['clickId'];
        $transactionId = (string) $prepared['transactionId'];
        $onFile = $this->earlyRefunds($userId, $clickId, $transactionId);
        if ($onFile === []) {
            return;
        }
        $sold = 0;
        $left = 0;
        foreach ($sales as $sale) {
            $sold += max(0, Amount::toUnits((string) $sale['click_payout']));
            $left += $this->creditedOf($sale, $userId);
        }
        $allTaken = $sold > 0 && $left === 0;
        $ref = trim((string) ($prepared['data']['reversal_ref'] ?? ''));
        $stated = $prepared['explicitPayout'];
        foreach ($onFile as $early) {
            $key = $early['dedupe_key'] === DedupeKey::transaction($transactionId)
                ? DedupeKey::earlyRefund($transactionId, '1') : (string) $early['dedupe_key'];
            $again = !$prepared['source']->isPaymentProvider()
                && !ConversionSource::from((string) $early['source'])->isPaymentProvider()
                && $key === DedupeKey::earlyRefund($transactionId, $ref !== '' ? $ref : '1')
                && ($ref !== '' || $stated === null
                    || abs($stated) === abs(Amount::toUnits((string) ($early['stated_amount'] ?? $early['click_payout']))));
            if ($allTaken || $again) {
                $this->softDeleteLocked((int) $early['conv_id'], $userId, $clickId);
            }
        }
    }

    /**
     * The live refunds on file of a transaction that came before its sale.
     *
     * @return list<array<string, mixed>>
     */
    private function earlyRefunds(int $userId, int $clickId, string $transactionId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT * FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND deleted = 0 AND click_payout < 0'
            . ' AND reverses_conv_id IS NULL AND (dedupe_key LIKE ? OR dedupe_key = ?) ORDER BY conv_id'
        );
        $this->conn->bind($stmt, 'iiss', [$clickId, $userId, DedupeKey::earlyRefunds($transactionId) . '%', DedupeKey::transaction($transactionId)]);

        return array_values(array_filter(
            $this->conn->fetchAll($stmt),
            static fn (array $early): bool => $early['superseded_reason'] !== SupersededReason::PRE_LEDGER->value
        ));
    }

    /**
     * A reversal of a sale that goals recorded: one event under the
     * transaction id reached $rows, each a paid row of its own, and the
     * reversal takes back all of them, each by a reversal row that names it.
     *
     * Stating no amount it takes back whatever of them no reversal has yet,
     * so a retry finds them all reversed under its reference and is a
     * duplicate. Stating one it takes that much, from the rows that count
     * first, and is complete: whatever comes under its reference again is a
     * duplicate. A second, different reversal of the sale is refused, as for any sale.
     *
     * A duplicate also answers what all the refund's reversals took
     * (`refundUnits`): no one of them holds the amount the refund stated.
     *
     * @param array<string, mixed> $prepared from prepareRecord()
     * @param array<string, mixed> $click
     * @param non-empty-list<array<string, mixed>> $rows from TransactionSale::reversalTarget()
     * @return array<string, mixed> as recordLocked(), of the first row's reversal
     */
    private function reverseGoalSaleLocked(int $userId, array $prepared, ?callable $clickSideUpdate, array $click, array $rows): array
    {
        $ref = trim((string) ($prepared['data']['reversal_ref'] ?? ''));
        $repeated = [];
        $reversed = [];
        $parts = [];
        $refundUnits = 0;
        $statedAmount = false;
        foreach (TransactionSale::eventReversals($this->conn, $userId, (int) $prepared['clickId'], (string) $prepared['transactionId'], $rows[0]) as $reversal) {
            $id = (int) $reversal['reverses_conv_id'];
            if ($reversal['dedupe_key'] === DedupeKey::reversal($id, $ref !== '' ? $ref : '1')) {
                $repeated[$id] = ['conv_id' => $id];
                $units = Amount::toUnits((string) $reversal['click_payout']);
                $refundUnits += $units;
                if ((int) $reversal['deleted'] === 0) {
                    $parts[] = ['reversal' => (int) $reversal['conv_id'], 'sale' => $id, 'units' => -$units];
                }
                $statedAmount = $statedAmount || abs($units) !== abs(Amount::toUnits((string) $reversal['sale_payout']));
            } elseif ((int) $reversal['deleted'] === 0) {
                $reversed[$id] = true;
            }
        }
        usort($rows, static fn (array $a, array $b): int => [(string) $a['superseded_reason'] !== '', (int) $a['conv_id']]
            <=> [(string) $b['superseded_reason'] !== '', (int) $b['conv_id']]);
        $only = static fn (array $of): array => array_values(array_filter($rows, static fn (array $row): bool => isset($of[(int) $row['conv_id']])));
        $open = array_values(array_filter(
            $rows,
            static fn (array $row): bool => !isset($repeated[(int) $row['conv_id']]) && !isset($reversed[(int) $row['conv_id']])
        ));

        $stated = $prepared['explicitPayout'];
        $takes = [];
        if ($repeated !== [] && ($open === [] || $stated !== null || $statedAmount)) {
            // This refund again: its first reversal, the one it was answered with.
            $takes[] = [reset($repeated), $stated, null];
        } elseif ($open === [] || ($stated !== null && $only($reversed) !== [])) {
            // Nothing to take: the first of these answers as the conflict it is.
            $takes[] = [$only($reversed)[0], $stated, null];
        } elseif ($stated === null) {
            foreach ($open as $row) {
                $takes[] = [$row, null, null];
            }
        } else {
            $takes = $this->splitRefund($userId, $prepared, abs($stated), $open);
        }

        $first = null;
        foreach ($takes as [$row, $units, $refund]) {
            $one = ['reverses' => $row, 'explicitPayout' => $units, 'refund' => $refund] + $prepared;
            if ($first !== null) {
                // What the refund says of its products and customer is kept once.
                unset($one['data']['items'], $one['data']['customer_crm']);
            }
            $result = $this->recordLocked($userId, $one, $clickSideUpdate, $click);
            $first ??= $result;
            if (!$result['duplicate']) {
                $parts[] = ['reversal' => $result['convId'], 'sale' => (int) $row['conv_id'], 'units' => -Amount::toUnits($result['payout'])];
            }
        }

        if ($first['duplicate']) {
            return $first + ['refundUnits' => $refundUnits];
        }
        // One refund, whatever it was split over: with what an earlier notice of it took too.
        $this->queueMaxxRefund($userId, $prepared, $parts, $ref !== '' ? $ref : '1');
        $counting = array_values(array_filter($rows, static fn (array $row): bool => (string) $row['superseded_reason'] === ''));
        $this->deleteEarlyRefundsTaken($userId, $prepared, $counting !== [] ? $counting : $rows);

        return $first;
    }

    /**
     * How much of a refund of $left (as stated, without its sign) comes off
     * each row of a goal sale: up to what the row recorded, in the row's own
     * money (refundMoney()), until the refund is used up. More than the sale
     * recorded comes off its first row, as it does off a sale's one row.
     *
     * A row that recorded the amount its event sent goes first: it is the
     * one the refund states the amount of. Rows in one currency share one
     * conversion, so the parts add up to the whole.
     *
     * @param array<string, mixed> $prepared from prepareRecord()
     * @param non-empty-list<array<string, mixed>> $rows in the order they count
     * @return non-empty-list<array{array<string, mixed>, int, array{units: int, stated_units?: int, stated_currency?: string}|null}>
     *         the row, its explicit amount and that amount as refundMoney() answers it
     */
    private function splitRefund(int $userId, array $prepared, int $left, array $rows): array
    {
        $stamped = RowCurrency::columnsPresent($this->conn);
        $accountCurrency = $stamped ? RowCurrency::inForceAt($this->conn, $userId, (int) $prepared['convTime'], false)[0] : RowCurrency::UNKNOWN;
        $sales = [];
        foreach ($rows as $i => $row) {
            $sales[$i] = $stamped
                ? $this->rowMoney((int) $row['conv_id'])
                : ['units' => Amount::toUnits((string) $row['click_payout']), 'currency' => RowCurrency::UNKNOWN, 'valued_as_sent' => false];
        }
        $order = array_keys($rows);
        $counts = static fn (int $i): bool => (string) $rows[$i]['superseded_reason'] === '';
        usort($order, static fn (int $a, int $b): int => [!$counts($a), !$sales[$a]['valued_as_sent'], $a] <=> [!$counts($b), !$sales[$b]['valued_as_sent'], $b]);
        $inMoneyOf = function (int $units, array $sale) use ($stamped, $prepared, $accountCurrency, $userId): array {
            return !$stamped ? ['units' => $units] : ($this->refundMoney(
                $units, $sale, $prepared['source'], $prepared['data']['currency'] ?? null, $prepared['sent'] ?? null, $accountCurrency, $userId
            ) ?? throw self::noRate($prepared['transactionId'], (int) $prepared['clickId'], $sale['currency']));
        };

        /** @var array<int, array{units: int, stated: int, as: array{units: int, stated_units?: int, stated_currency?: string}}> $parts by row */
        $parts = [];
        $money = null;
        $of = null;
        $rest = 0;
        foreach ($order as $i) {
            $in = [$sales[$i]['currency'], $sales[$i]['valued_as_sent']];
            if ($money === null || $of !== $in) {
                $money = $inMoneyOf($left, $sales[$i]);
                $of = $in;
                $rest = $money['units'];
            }
            $units = min($rest, max(0, $sales[$i]['units']));
            if ($units <= 0) {
                continue;
            }
            $stated = $units === $rest ? $left : min($left, (int) round($left * ($units / $rest)));
            $parts[$i] = ['units' => $units, 'stated' => $stated, 'as' => $money];
            $rest -= $units;
            $left -= $stated;
            if ($rest === 0) {
                break;
            }
        }
        if ($rest > 0 || $parts === []) {
            $i = array_key_first($parts) ?? $order[0];
            $over = $inMoneyOf($left, $sales[$i]);
            $sameMoney = $of === [$sales[$i]['currency'], $sales[$i]['valued_as_sent']];
            $parts[$i] ??= ['units' => 0, 'stated' => 0, 'as' => $over];
            $parts[$i]['units'] += $sameMoney ? $rest : $over['units'];
            $parts[$i]['stated'] += $left;
        }

        $takes = [];
        foreach ($parts as $i => $part) {
            $takes[] = [$rows[$i], -$part['units'], !$stamped ? null : ['units' => $part['units']]
                + (isset($part['as']['stated_currency']) ? ['stated_units' => $part['stated'], 'stated_currency' => $part['as']['stated_currency']] : [])];
        }

        return $takes;
    }

    /**
     * A sale's amount and currency, read under its click's lock.
     *
     * valued_as_sent: a goal that takes its value from its event recorded
     * the amount the event sent, as it was sent, so a refund the same sender
     * states is read the same way and the two net.
     *
     * @return array{units: int, campaign_id: int, currency: string, stated_units: ?int, stated_currency: ?string, valued_as_sent: bool}
     */
    private function rowMoney(int $convId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id, click_payout, campaign_id, source, ' . RowCurrency::COLUMNS
            . ' FROM 202_conversion_logs WHERE conv_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$convId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new RuntimeException('conversion ' . $convId . ' was not found to read its currency');
        }
        $stated = $row['stated_amount'] ?? null;
        $statedCurrency = RowCurrency::read($row['stated_currency'] ?? null);
        $outcome = null;
        if ($row['source'] === ConversionSource::GOAL->value) {
            $stmt = $this->conn->prepareWrite(
                'SELECT value_source FROM 202_goal_outcomes WHERE conversion_id = ? AND user_id = ? ORDER BY outcome_id DESC LIMIT 1'
            );
            $this->conn->bind($stmt, 'ii', [$convId, (int) $row['user_id']]);
            $outcome = $this->conn->fetchOne($stmt);
        }

        return [
            'units' => Amount::toUnits((string) $row['click_payout']),
            'campaign_id' => (int) $row['campaign_id'],
            'valued_as_sent' => ($outcome['value_source'] ?? null) === \Prosper202\Goals\Outcome::SOURCE_PROPERTY,
            'currency' => RowCurrency::read($row['currency'] ?? null),
            'stated_units' => $stated !== null && $statedCurrency !== RowCurrency::UNKNOWN ? Amount::toUnits((string) $stated) : null,
            'stated_currency' => $statedCurrency !== RowCurrency::UNKNOWN ? $statedCurrency : null,
        ];
    }

    /**
     * A refund's stated amount ($units, without its sign) in the money of the
     * row it comes off: a reversal is in its sale's currency, always, so the
     * two net. Converted, it keeps what was stated beside it.
     *
     * The amount is in the currency the caller names, or the one an earlier
     * record of the refund kept ($sent). A postback's or pixel's is in the
     * one its sale's amount was sent in, or else its campaign's network
     * reports in. Any other caller's, and one whose campaign does not say
     * (campaignTerms()), is in the sale's, as is a refund of a sale with no
     * currency recorded.
     *
     * One in another currency than its sale is converted with, in order: the
     * sale's own rate, so a refund of all that was sent takes back all that
     * was recorded, whatever today's rate is; the campaign payout's, for a
     * sale of just that amount; the rate the refund was first recorded with;
     * the kept rate. Null when there is none, and for a $sent whose currency
     * is not known: such an amount is never taken as the sale's currency.
     *
     * @param array<string, mixed> $sale rowMoney()
     * @param array{currency: string, recorded: array{stated: int, units: int, currency: string}|null}|null $sent
     * @return array{units: int, stated_units?: int, stated_currency?: string}|null
     */
    private function refundMoney(
        int $units,
        array $sale,
        ConversionSource $source,
        mixed $named,
        ?array $sent,
        string $accountCurrency,
        int $userId,
    ): ?array {
        $terms = (new MysqlConversionLedger($this->conn))->campaignTerms($sale['campaign_id'], $userId, $accountCurrency);
        if ($sent !== null) {
            $in = $sent['currency'];
        } elseif ($named !== null && $named !== '') {
            $in = self::namedCurrency($named);
        } elseif (in_array($source, self::CONVERTED_SOURCES, true)) {
            $in = $sale['stated_currency'] ?? $terms['currency'];
        } else {
            $in = RowCurrency::UNKNOWN;
        }
        if ($units === 0 || $sale['currency'] === RowCurrency::UNKNOWN || $in === $sale['currency'] || $sale['valued_as_sent']) {
            return ['units' => $units];
        }
        if ($in === RowCurrency::UNKNOWN) {
            return $sent !== null ? null : ['units' => $units];
        }
        $account = RowCurrency::ofAccount($this->conn, $userId);
        $foreign = $terms['foreign_payout'];
        $recorded = $sent['recorded'] ?? null;
        if ($sale['stated_units'] !== null && $sale['stated_currency'] === $in) {
            $converted = ExchangeRateCache::convertAs($units, $sale['stated_units'], $sale['units']);
        } elseif ($foreign !== null && $foreign['currency'] === $in && $sale['units'] === Amount::toUnits($terms['default_payout'])
            && $sale['currency'] === $account) {
            $converted = ExchangeRateCache::convertAs($units, $foreign['units'], $sale['units']);
        } elseif ($recorded !== null && $recorded['currency'] === $sale['currency']) {
            $converted = ExchangeRateCache::convertAs($units, $recorded['stated'], $recorded['units']);
        } else {
            $converted = ExchangeRateCache::between($this->conn, $units, $in, $sale['currency'], $account, time());
        }

        return $converted === null ? null : ['units' => $converted, 'stated_units' => $units, 'stated_currency' => $in];
    }

    /** The refusal of a refund refundMoney() had no rate for. */
    private static function noRate(?string $transactionId, int $clickId, string $saleCurrency): ReversalException
    {
        return new ReversalException(
            'The refund of transaction id "' . $transactionId . '" on click ' . $clickId . ' states its amount in another currency than '
            . $saleCurrency . ', which its sale was recorded in, and no exchange rate between the two is kept (the cron job'
            . ' fetches them daily). Send it again later, or with status=reversed and no amount to take back the whole sale.',
            ReversalException::NO_RATE
        );
    }

    private static function namedCurrency(mixed $named): string
    {
        $currency = RowCurrency::read($named);
        if ($currency === RowCurrency::UNKNOWN) {
            throw new RuntimeException('currency must be a three-letter code');
        }

        return $currency;
    }

    /**
     * An amount a request stated, as the row records it.
     *
     * - A caller that names the amount's currency ($named: a payment
     *   provider that states every account's amounts in one) has it recorded
     *   as stated, in that currency.
     * - A postback or pixel on a campaign paid in another currency than the
     *   account's ($paidIn) sends the amount in the campaign's: it is
     *   converted at the kept rate, and the row keeps what was sent. With no
     *   kept rate it is recorded as sent, in the campaign's currency, which
     *   every reader shows beside it. The rate service is never asked here.
     * - Anything else is in the account's currency, as it always was.
     *
     * @param string $where which conversion, for the log
     * @return array{units: int, currency: string, stated_units?: int, stated_currency?: string}
     */
    public function statedMoney(int $units, mixed $named, ConversionSource $source, string $paidIn, string $accountCurrency, string $where): array
    {
        if ($named !== null && $named !== '') {
            return ['units' => $units, 'currency' => self::namedCurrency($named)];
        }
        if ($units === 0 || $paidIn === RowCurrency::UNKNOWN || $paidIn === $accountCurrency
            || !in_array($source, self::CONVERTED_SOURCES, true)) {
            return ['units' => $units, 'currency' => $accountCurrency];
        }
        $rate = ExchangeRateCache::rate($this->conn, $paidIn, $accountCurrency, time());
        if ($rate === null) {
            error_log('p202 conversion ' . $where . ': no exchange rate from ' . $paidIn . ' to ' . $accountCurrency
                . ' is kept (the cron job refreshes them daily), so the amount is recorded as sent, in ' . $paidIn . '.');

            return ['units' => $units, 'currency' => $paidIn];
        }

        return [
            'units' => ExchangeRateCache::convert($units, $rate), 'currency' => $accountCurrency,
            'stated_units' => $units, 'stated_currency' => $paidIn,
        ];
    }

    /**
     * The click's live legacy baseline, carried in first when the click is
     * still a pre-ledger lead (ensureManaged()), or null when it has none.
     * Runs under the click's lock.
     *
     * @return array<string, mixed>|null
     */
    private function carriedValue(MysqlConversionLedger $ledger, int $clickId, int $userId): ?array
    {
        $ledger->ensureManaged($clickId, $userId);
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, click_payout, deleted, superseded_reason FROM 202_conversion_logs
             WHERE click_id = ? AND user_id = ? AND dedupe_key = ? AND reverses_conv_id IS NULL AND deleted = 0
             LIMIT 1'
        );
        $this->conn->bind($stmt, 'iis', [$clickId, $userId, DedupeKey::legacy()]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * What a sale still credits, in units, read under the click's lock: its
     * amount less what its live reversals took back, from any source.
     *
     * @param array<string, mixed> $sale the row a reversal reverses
     */
    private function creditedOf(array $sale, int $userId): int
    {
        $credited = max(0, Amount::toUnits((string) $sale['click_payout']));

        return max(0, $credited - $this->reversedOf((int) $sale['conv_id'], $userId));
    }

    /** What the live reversals of a conversion took back, in units, read from the primary. */
    private function reversedOf(int $convId, int $userId): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT click_payout FROM 202_conversion_logs WHERE reverses_conv_id = ? AND user_id = ? AND deleted = 0'
        );
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $taken = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $taken += abs(Amount::toUnits((string) $row['click_payout']));
        }

        return $taken;
    }

    /**
     * What is left of a legacy baseline, in units, read under the click's
     * lock: nothing once a later sale superseded it or when it carried no
     * value above 0, else its value less what live reversals took back.
     *
     * @param array<string, mixed> $baseline from carriedValue()
     */
    private function carriedLeft(array $baseline, int $userId): int
    {
        if ($baseline['superseded_reason'] !== null && $baseline['superseded_reason'] !== '') {
            return 0;
        }
        // Signed: 1.9.56 could leave a click below 0, which leaves nothing.
        $carried = Amount::toUnits((string) $baseline['click_payout']);

        return max(0, $carried - $this->reversedOf((int) $baseline['conv_id'], $userId));
    }

    /**
     * What follows a committed record(): the report row.
     *
     * @param array<string, mixed> $prepared
     * @param array<string, mixed> $result
     */
    private function afterRecordCommit(int $userId, array $prepared, array $result): void
    {
        $clickId = (int) $prepared['clickId'];
        /** @var array<string, mixed> $data */
        $data = $prepared['data'];

        if ($result['clickFound'] && !$result['duplicate']) {
            $this->refreshReportRollup($clickId);
        }
    }

    /**
     * Queue conversion.recorded in this conversion's transaction.
     *
     * @param array<string, mixed> $prepared
     * @param array<string, mixed> $result
     */
    private function queueConversionEvent(int $userId, array $prepared, array $result): void
    {
        $consentWithheld = true;
        try {
            $consentWithheld = ConsentWithheld::ofConversion($this->conn, $userId, (int) $prepared['clickId'], (int) $result['convId']);
        } catch (Throwable $e) {
            if (Connection::isRetryableLockError($e)) {
                throw $e;
            }
            error_log('p202 conversion bridge: consent could not be confirmed for conversion '
                . (int) $result['convId'] . ': ' . $e->getMessage());
        }
        EventBridge::emit(
            $this->conn,
            $userId,
            'conversion.recorded',
            self::bridgePayload($prepared, $result, $consentWithheld),
            excludeWebhookId: $result['pairedWebhookId'] ?? null
        );
    }

    /** Compose the same conversion event for paired and ordinary subscribers. */
    private static function bridgePayload(array $prepared, array $result, bool $consentWithheld): array
    {
        $clickId = (int) $prepared['clickId'];
        $transactionId = $prepared['transactionId'];
        $convTime = (int) $prepared['convTime'];
        $data = $prepared['data'];
        // A positive commission alone can be a lead or a cart. Only a
        // provider sale or an explicitly named purchase with an order
        // reference and a real amount qualifies for a purchase experiment.
        /** @var ConversionSource $source */
        $source = $prepared['source'];
        $receipt = $data['provider_receipt'] ?? null;
        $verifiedPayment = $source->isPaymentProvider()
            && $receipt instanceof ProviderReceipt && $receipt->allowsPaidCredit;
        $paidOrder = $prepared['payable'] && $transactionId !== null
            && empty($data['payout_defaulted']) && ($prepared['explicitPayout'] ?? 0) > 0
            && (float) ($result['payout'] ?? 0) > 0 && empty($result['unconverted'])
            && ($verifiedPayment || ($source === ConversionSource::GOAL
                && ($data['goal_paid_revenue'] ?? false) === true
                && in_array(strtolower(trim((string) ($data['event_name'] ?? ''))), ['purchase', 'order_paid'], true)));
        return [
            'paid_order'      => $paidOrder,
            'idempotency_key' => $clickId . ':' . ($transactionId !== null
                ? $transactionId
                // blank txids are stored as distinct rows: key by
                // conversion row id so consumers never collapse them
                : 'conv:' . $result['convId']),
            'click_id'        => $clickId,
            'transaction_id'  => $transactionId !== null ? $transactionId : '',
            'conv_id'         => $result['convId'],
            'campaign_id'     => (int) ($result['campaignId'] ?? 0),
            'payout'          => (float) ($result['payout'] ?? 0),
            // The currency the payout is in ('' when none was recorded).
            'currency'        => (string) ($result['currency'] ?? ''),
            'conv_time'       => $convTime,
            'click_time'      => (int) ($result['clickTime'] ?? 0),
            'pixel_type'      => (int) ($data['pixel_type'] ?? 0),
            'ip'              => (string) ($data['ip'] ?? ''),
            'consent_withheld' => $consentWithheld,
        ];
    }

    /**
     * Resolve the customer for this conversion from the ingest payload:
     * explicit internal id → external ref (alias upsert) → cached click link →
     * per-user c-param fallback. Returns null when no identity signal exists.
     *
     * @param array<string, mixed> $data
     */
    private function resolveCustomer(int $userId, int $clickId, array $data, int $now): ?int
    {
        $explicitId = isset($data['customer_id']) ? (int) $data['customer_id'] : 0;
        if ($explicitId > 0) {
            // Ownership check: an explicit id must belong to this account, or a
            // caller could attach revenue to another tenant's customer. Reject
            // loudly rather than silently recording unlinked.
            $owned = $this->customers->customerBelongsToUser($explicitId, $userId);
            if (!$owned) {
                throw new RuntimeException('customer_id ' . $explicitId . ' not found for this account');
            }
            return $this->customers->followMergePointer($explicitId);
        }

        $ref = isset($data['customer_ref']) ? trim((string) $data['customer_ref']) : '';
        $refType = isset($data['customer_ref_type']) ? (string) $data['customer_ref_type'] : null;
        $crm = $data['customer_crm'] ?? [];
        if (!is_array($crm)) {
            // Read as none, the conversion was recorded and the CRM dropped.
            throw new RuntimeException('customer_crm must be an object of CRM fields');
        }

        return $this->customers->resolveForConversion(
            $userId,
            $clickId,
            $ref !== '' ? $ref : null,
            $refType,
            $crm,
            $now
        );
    }

    /**
     * True for MySQL deadlock (1213) / lock wait timeout (1205). The
     * detection logic lives once on Connection so every ingest path applies
     * the same rules.
     */
    private static function isRetryableLockError(Throwable $e): bool
    {
        return Connection::isRetryableLockError($e);
    }

    /**
     * Soft-delete a conversion AND void its revenue ledger event, in one
     * transaction, so LTV totals and the conversion report cannot diverge.
     *
     * The void is a compensating 'adjustment' event (negative amount) with a
     * deterministic idempotency_key ('void:conv:{id}'), so repeated deletes of
     * the same conversion compensate exactly once. The ledger stays
     * append-only: the original purchase event is never mutated.
     */
    public function softDelete(int $id, int $userId): void
    {
        // The click is found before the transaction, so its lock is the
        // transaction's first statement and what it reads after is current
        // (MysqlConversionLedger::lockClick()). A conversion's click never
        // changes; softDeleteLocked() checks it under the lock.
        $find = $this->conn->prepareWrite(
            'SELECT click_id FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($find, 'ii', [$id, $userId]);
        $found = $this->conn->fetchOne($find);
        if ($found === null) {
            return;
        }
        $clickId = (int) $found['click_id'];
        $work = fn (): ?int => $this->softDeleteLocked($id, $userId, $clickId);

        try {
            $touched = $this->conn->transaction($work);
        } catch (Throwable $e) {
            if (!self::isRetryableLockError($e)) {
                throw $e;
            }
            $touched = $this->conn->transaction($work);
        }
        if ($touched !== null) {
            $this->refreshReportRollup($touched);
        }
    }

    /**
     * The goals engine retires a goal row with nothing in its place (a
     * re-evaluation under which the outcome is no longer reached): the row
     * is soft-deleted exactly as softDelete() does — click recomputed, MTA
     * queued, its revenue event voided — and, in the same statement, marked
     * with the engine's reason. The mark is the row's provenance: it is what
     * lets reviveGoalRowInTransaction() tell a deletion the engine made (and
     * may undo) from one an operator made (which it must not). A row that is
     * already deleted is left exactly as it is, unmarked, and null returned.
     *
     * Inside a transaction the caller holds (see recordInTransaction()),
     * whose first lock is the row's click: the row is read before the lock,
     * so lockClick() refuses a caller that did not lock it first.
     * Returns the click whose value changed, or null.
     */
    public function retireGoalRowInTransaction(int $convId, int $userId, SupersededReason $reason): ?int
    {
        if ($reason !== SupersededReason::REPLAY && $reason !== SupersededReason::REEVALUATION) {
            throw new LedgerIntegrityException('a goal row is retired by a replay or a re-evaluation, not by "' . $reason->value . '"');
        }

        return $this->conn->joinTransaction(function () use ($convId, $userId, $reason): ?int {
            $row = $this->assertGoalRow($convId, $userId);

            return $this->softDeleteLocked($convId, $userId, (int) $row['click_id'], $reason);
        });
    }

    /**
     * The goal engine's ledger rows $convIds of the account, whose reaching
     * event an authenticated request reported again (GoalEngine): confirmed
     * from now on (BotHold). Inside the caller's transaction, which holds
     * the click's lock.
     *
     * @param list<int> $convIds
     */
    public function confirmGoalRowsInTransaction(int $userId, array $convIds, ConfirmedBy $confirmedBy): void
    {
        $this->conn->joinTransaction(function () use ($userId, $convIds, $confirmedBy): void {
            foreach ($convIds as $convId) {
                BotHold::confirm($this->conn, $userId, $convId, $confirmedBy, null, time());
            }
        });
    }

    /**
     * The goal engine's ledger rows $convIds of the account, whose reaching
     * event a later request refused consent for (GoalEngine), refused from
     * now on: consent_withheld = 1, never set back (ConsentWithheld). Inside
     * the caller's transaction. Before the 1.9.80 upgrade adds the column
     * there is no destination to keep them from.
     *
     * @param list<int> $convIds
     */
    public function withholdGoalRowsInTransaction(int $userId, array $convIds): void
    {
        if ($convIds === []) {
            return;
        }
        $this->conn->joinTransaction(function () use ($userId, $convIds): void {
            if (!ConsentWithheld::columnPresent($this->conn)) {
                return;
            }
            $stmt = $this->conn->prepareWrite('UPDATE 202_conversion_logs SET consent_withheld = 1'
                . ' WHERE conv_id = ? AND user_id = ? AND consent_withheld = 0');
            foreach ($convIds as $convId) {
                $this->conn->bind($stmt, 'ii', [$convId, $userId]);
                $this->conn->executeUpdate($stmt);
            }
        });
    }

    /**
     * Undo the engine's retirement of a goal row: a reconciliation re-derived
     * exactly the outcome this row records (same goal, version, n and event),
     * so the row counts again as it did before the engine retired it.
     *
     * The row is restored from whichever retirement happened:
     * - superseded by the engine (reason replay/reevaluation, not deleted):
     *   the mark is lifted;
     * - deleted by the engine (deleted, reason replay/reevaluation, no
     *   superseding row — retireGoalRowInTransaction()): it is undeleted and
     *   the mark lifted, and when its deletion voided a revenue event the
     *   amount is posted to the customer again (see reinstateRevenueEvent());
     * - deleted by anyone else (no engine mark): left deleted — the engine
     *   restores what it retired, never what an operator removed;
     * - already counting as the ledger decides (no fixed mark): unchanged.
     * Any other state (a pre_ledger mark on a goal row) is refused.
     *
     * The caller names the click and dedupe key the outcome says its row
     * has; a row that is not that goal row (a broken link) is refused
     * rather than revived, so a revival can never pay a click for an
     * outcome that row does not record. The UNIQUE (click_id, dedupe_key)
     * key is what guarantees there is no second row for the outcome to
     * conflict with; the key check is what ties this row to it.
     *
     * Inside a transaction the caller holds, which has locked the click
     * first: the row is read before the lock, so lockClick() refuses
     * anything else. Lock order click, then conversion, as on every path
     * here. Returns the click whose value may
     * have changed (for refreshClickReport() after commit), or null when
     * nothing was written.
     *
     * @throws LedgerIntegrityException
     */
    public function reviveGoalRowInTransaction(int $convId, int $userId, int $clickId, string $dedupeKey): ?int
    {
        return $this->conn->joinTransaction(
            fn (): ?int => $this->reviveGoalRowLocked($convId, $userId, $clickId, $dedupeKey)
        );
    }

    /** reviveGoalRowInTransaction()'s write, in the caller's transaction. */
    private function reviveGoalRowLocked(int $convId, int $userId, int $clickId, string $dedupeKey): ?int
    {
        $found = $this->assertGoalRow($convId, $userId);
        if ((int) $found['click_id'] !== $clickId || (string) $found['dedupe_key'] !== $dedupeKey) {
            throw new LedgerIntegrityException(
                'conversion ' . $convId . ' is click ' . (int) $found['click_id'] . '\'s row "' . (string) $found['dedupe_key']
                . '", not click ' . $clickId . '\'s "' . $dedupeKey . '"; the outcome that names it does not record it, so it is not revived'
            );
        }

        $ledger = new MysqlConversionLedger($this->conn);
        $click = $ledger->lockClick($clickId, $userId);
        if ($click === null) {
            throw new LedgerIntegrityException('conversion ' . $convId . ' names click ' . $clickId . ', which does not exist');
        }

        $convStmt = $this->conn->prepareWrite(
            'SELECT conv_id, customer_id, deleted, superseded_reason, superseded_by FROM 202_conversion_logs
             WHERE conv_id = ? AND user_id = ? LIMIT 1 FOR UPDATE'
        );
        $this->conn->bind($convStmt, 'ii', [$convId, $userId]);
        $conv = $this->conn->fetchOne($convStmt);
        if ($conv === null) {
            throw new LedgerIntegrityException('conversion ' . $convId . ' disappeared under its click lock');
        }

        $reason = $conv['superseded_reason'] !== null && $conv['superseded_reason'] !== ''
            ? SupersededReason::tryFrom((string) $conv['superseded_reason']) : null;
        if ($conv['superseded_reason'] !== null && $conv['superseded_reason'] !== '' && $reason === null) {
            throw new LedgerIntegrityException('conversion ' . $convId . ' has superseded_reason "' . (string) $conv['superseded_reason'] . '", which is not a known reason');
        }
        $engineMark = $reason === SupersededReason::REPLAY || $reason === SupersededReason::REEVALUATION;
        $deleted = (int) $conv['deleted'] === 1;

        if ($deleted) {
            if (!$engineMark || $conv['superseded_by'] !== null) {
                return null; // deleted by someone other than the engine: it stays deleted
            }
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_conversion_logs SET deleted = 0, superseded_by = NULL, superseded_reason = NULL
                 WHERE conv_id = ? AND deleted = 1 AND superseded_reason IN ('replay', 'reevaluation') AND superseded_by IS NULL"
            );
            $this->conn->bind($stmt, 'i', [$convId]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new LedgerIntegrityException('conversion ' . $convId . ' was not undeleted');
            }
            $this->reinstateRevenueEvent($convId, $conv['customer_id'] !== null ? (int) $conv['customer_id'] : 0, $userId, $clickId);
            // Its live reversals net again, so the events its retirement
            // voided with it (softDeleteLocked()) are posted again too. A
            // reversal whose event was never voided — none on file, or no
            // customer — posts nothing (reinstateRevenueEvent() checks).
            foreach ($this->liveReversalsOf($convId, $userId) as $reversal) {
                $this->reinstateRevenueEvent($reversal['conv_id'], $reversal['customer_id'], $userId, $clickId);
            }
        } elseif ($engineMark) {
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_conversion_logs SET superseded_by = NULL, superseded_reason = NULL
                 WHERE conv_id = ? AND deleted = 0 AND superseded_reason IN ('replay', 'reevaluation')"
            );
            $this->conn->bind($stmt, 'i', [$convId]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new LedgerIntegrityException('conversion ' . $convId . '\'s supersession was not lifted');
            }
        } elseif ($reason !== null && !$reason->isDerived()) {
            throw new LedgerIntegrityException('goal conversion ' . $convId . ' is superseded as "' . $reason->value . '", which no goal row can be; it is not revived');
        } else {
            return null; // counting as the ledger decides: nothing was retired
        }

        $ledger->recompute($clickId, (int) $click['aff_campaign_id'], $userId);
        $ledger->enqueue([$convId], 'counted_state');

        return $clickId;
    }

    /**
     * A goal row of this account, or a refusal naming what it is instead.
     * The built-in install goal's row (source app_install) is a goal row
     * too: the engine writes it for that goal's outcome, and a withdrawn
     * install credit retires it and a restored one revives it
     * (GoalEngine::recreditInstallInTransaction()).
     *
     * @return array{click_id: int|string, dedupe_key: string}
     */
    private function assertGoalRow(int $convId, int $userId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT click_id, source, dedupe_key FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new LedgerIntegrityException('conversion ' . $convId . ' does not exist');
        }
        if ((string) $row['source'] !== ConversionSource::GOAL->value && (string) $row['source'] !== ConversionSource::APP_INSTALL->value) {
            throw new LedgerIntegrityException('conversion ' . $convId . ' is a ' . (string) $row['source'] . ' row, not a goal row');
        }

        return ['click_id' => $row['click_id'], 'dedupe_key' => (string) $row['dedupe_key']];
    }

    /**
     * Post-commit: refresh the report row of a click whose value a caller's
     * committed transaction changed (retireGoalRowInTransaction(), or a goal
     * row superseded through MysqlConversionLedger).
     */
    public function refreshClickReport(int $clickId): void
    {
        $this->refreshReportRollup($clickId);
    }

    /**
     * $clickId is the conversion's click, found by the caller: lock order is
     * click, then conversion, on every path that writes both (record() locks
     * the click first), and the click's lock comes before the transaction's
     * first plain read.
     *
     * @param SupersededReason|null $engineMark the goals engine's reason, written with the deletion
     *        (retireGoalRowInTransaction()); null for every other delete
     */
    private function softDeleteLocked(int $id, int $userId, int $clickId, ?SupersededReason $engineMark = null): ?int
    {
        $ledger = new MysqlConversionLedger($this->conn);
        $click = $ledger->lockClick($clickId);

        // Lock the conversion row so concurrent deletes serialize here.
        $convStmt = $this->conn->prepareWrite(
            'SELECT conv_id, click_id, customer_id, deleted, reverses_conv_id FROM 202_conversion_logs
             WHERE conv_id = ? AND user_id = ? LIMIT 1 FOR UPDATE'
        );
        $this->conn->bind($convStmt, 'ii', [$id, $userId]);
        $conv = $this->conn->fetchOne($convStmt);
        if ($conv === null || (int) $conv['deleted'] === 1) {
            // Missing or already deleted: nothing to do (matches the
            // historical silent-no-op semantics of this method).
            return null;
        }
        if ((int) $conv['click_id'] !== $clickId) {
            throw new LedgerIntegrityException(
                'conversion ' . $id . ' is click ' . (int) $conv['click_id'] . '\'s, not click ' . $clickId
                    . '\'s, whose lock was taken for it'
            );
        }

        if ($click !== null) {
            // A pre-ledger click keeps the value only its cache knows;
            // carry it in first so deleting an old row cannot zero it.
            $ledger->ensureManaged($clickId, $userId);
        }

        if ($engineMark === null) {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ii', [$id, $userId]);
            $this->conn->executeUpdate($stmt);
            // What the traffic source was told about this row is settled the
            // way the goals engine settles a retirement with nothing in its
            // place (GoalEngine calls onReplaced() before it retires a row):
            // a postback not yet attempted is cancelled, one that may have
            // gone out gets a retraction. The engine's own retirements (the
            // branch below) are settled by the engine, never twice.
            $this->outbox()->onReplaced($userId, $id, null);
            ContactHashes::forget($this->conn, $userId, 'conv_id', [$id]);
        } else {
            // The mark is the provenance a revival reads; a deletion that
            // did not carry it would be one the engine can never undo.
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_conversion_logs SET deleted = 1, superseded_by = NULL, superseded_reason = ? WHERE conv_id = ? AND user_id = ? AND deleted = 0'
            );
            $this->conn->bind($stmt, 'sii', [$engineMark->value, $id, $userId]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new LedgerIntegrityException('goal conversion ' . $id . ' was not retired');
            }
        }

        // What counts changes for this row, for the reversals that name
        // it (they stop netting), and for the row it reverses (it nets
        // no more).
        $affected = [$id];
        if ($conv['reverses_conv_id'] !== null) {
            $affected[] = (int) $conv['reverses_conv_id'];
        }
        $revStmt = $this->conn->prepareWrite(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND reverses_conv_id = ?'
        );
        $this->conn->bind($revStmt, 'ii', [$clickId, $id]);
        foreach ($this->conn->fetchAll($revStmt) as $rev) {
            $affected[] = (int) $rev['conv_id'];
        }

        if ($click !== null) {
            $ledger->recompute($clickId, (int) $click['aff_campaign_id'], $userId);
        }
        $ledger->enqueue($affected, 'counted_state');

        $this->voidRevenueEvent($id, $conv['customer_id'] !== null ? (int) $conv['customer_id'] : 0, $userId);

        // A reversal nets only while the sale it reverses counts
        // (ClickValueCalculator rule 4), so with the sale gone the ledger
        // stops counting its live reversal too — the reversal row stays,
        // NOT_NETTED. LTV follows: the reversal's event is voided with the
        // sale's, or the customer is left holding a refund of a sale that no
        // longer exists (a $10 sale and its -$10 reversal ended at -$10).
        // Deleting the reversal later voids nothing twice: its void key is
        // the same. A revival of the sale posts it again
        // (reviveGoalRowInTransaction()).
        foreach ($this->liveReversalsOf($id, $userId) as $reversal) {
            $this->voidRevenueEvent($reversal['conv_id'], $reversal['customer_id'], $userId);
        }

        return $clickId;
    }

    /**
     * The live (not deleted) reversals naming a conversion: what a delete of
     * it also stops counting. The caller holds the click's lock on a write
     * path; the delete preview reads it unlocked.
     *
     * @return list<array{conv_id: int, customer_id: int}>
     */
    public function liveReversalsOf(int $convId, int $userId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, customer_id FROM 202_conversion_logs
             WHERE reverses_conv_id = ? AND user_id = ? AND deleted = 0 ORDER BY conv_id'
        );
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);

        return array_map(
            static fn (array $r): array => [
                'conv_id' => (int) $r['conv_id'],
                'customer_id' => $r['customer_id'] !== null ? (int) $r['customer_id'] : 0,
            ],
            $this->conn->fetchAll($stmt)
        );
    }

    /**
     * Refresh the click's row in 202_dataengine, the table every report
     * reads, after a committed change to its value. The ledger updates
     * 202_clicks inside the transaction; without this the reports kept the
     * old figures until something else happened to re-roll the click, and a
     * conversion recorded through the API, the revenue upload or the subid
     * pages never reached them at all (only the pixel helpers re-rolled).
     *
     * Post-commit and best-effort: the write has landed, so a failure here
     * must not read as a failed write (CLAUDE.md #13). It is logged with the
     * click id and the step that failed, and the click's hour is queued for
     * the cron job to roll up again (ClickRollupSql::queueRetry()): a failed
     * rollup leaves the report row as it was, and a failed removal of the
     * earlier visits' rows leaves them beside the latest visit's, so the
     * click counts once per visit until then. Then where the outcomes of a
     * repeat visit count in the real-only reports, the same way.
     */
    private function refreshReportRollup(int $clickId): void
    {
        try {
            ClickRollupSql::rollUpClick($this->conn, $clickId);
        } catch (Throwable $e) {
            error_log('conversion ledger: click ' . $clickId . ' changed but its report row was not refreshed: '
                . $e->getMessage() . '; ' . ClickRollupSql::queueRetry($this->conn, $clickId));
        }
        RepeatVisitOutcomes::refreshOrQueue($this->conn, $clickId, 'conversion ledger');
    }

    /**
     * Use the same debit types as reconciliation. API and import debits name the purchase by its
     * exact transaction ID. They have no conversion to unwind on deletion.
     * A later click can reuse an order ID and backdate its timestamp. Use the ledger
     * insertion order to identify payments present when each debit was posted.
     * If the debit arrived first, only the earliest matching payment owns it.
     * An older payment excludes a later reuse of the same receipt. A revival
     * of this conversion restores its value without adding a competing sale.
     * Read current rows under lock, even if the transaction has an older snapshot.
     */
    private function linkedDebitUnits(int $userId, int $convId): int
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT r.amount, other.event_id AS ambiguous FROM 202_revenue_events s
             JOIN 202_revenue_events r ON r.user_id = s.user_id AND r.customer_id = s.customer_id
                AND r.currency = s.currency AND r.external_ref = BINARY s.transaction_id
             LEFT JOIN 202_revenue_events other ON other.user_id = s.user_id
                AND other.transaction_id = s.transaction_id AND other.transaction_id = BINARY s.transaction_id
                AND other.customer_id = s.customer_id AND other.currency = s.currency
                AND other.event_type IN ('purchase', 'one_time', 'renewal')
                AND (other.source <> 'conversion'
                     OR COALESCE(other.idempotency_key, '') NOT LIKE CONCAT('reinstate:conv:', s.conv_id, ':%'))
                AND other.event_id <> s.event_id AND other.event_id < GREATEST(s.event_id, r.event_id)
             WHERE s.conv_id = ? AND s.user_id = ? AND s.event_type = 'purchase'
               AND (s.event_id < r.event_id OR other.event_id IS NULL)
               AND r.source IN ('api', 'import') AND r.amount < 0
               AND r.event_type IN ('refund', 'chargeback', 'adjustment')
               AND s.transaction_id IS NOT NULL AND s.transaction_id <> ''
             FOR UPDATE"
        );
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $units = 0;
        foreach ($this->conn->fetchAll($stmt) as $refund) {
            if ($refund['ambiguous'] !== null) {
                throw new LedgerIntegrityException('Several payments match the debit. Review the customer ledger.');
            }
            $units -= Amount::toUnits($refund['amount']);
        }
        return $units;
    }

    /**
     * Void a deleted conversion's revenue event: a compensating 'adjustment'
     * with a deterministic idempotency key ('void:conv:{id}'), so repeated
     * deletes compensate exactly once and the ledger stays append-only. Runs
     * inside the caller's transaction.
     */
    private function voidRevenueEvent(int $id, int $customerId, int $userId): void
    {
        if ($customerId <= 0) {
            return; // unlinked conversion — no ledger event to void
        }

        $eventStmt = $this->conn->prepareWrite(
            'SELECT event_id, amount, currency, event_type, occurred_at
             FROM 202_revenue_events WHERE conv_id = ? LIMIT 1'
        );
        $this->conn->bind($eventStmt, 'i', [$id]);
        $event = $this->conn->fetchOne($eventStmt);
        if ($event === null) {
            return; // conversion predates the ledger — nothing to void
        }

        $now = time();
        // Only an order-type event may subtract an order — a voided
        // negative-payout conversion was ledgered as an adjustment and
        // never bumped order_count. The external_ref PREFIX encodes this
        // for the reconcile jobs ('void:' counts -1 order, 'void-nc:'
        // does not); the idempotency key stays identical either way so a
        // repeated delete can never double-void. A goal row the engine
        // revived was posted again (reinstateRevenueEvent()), so its next
        // deletion voids that posting: the key carries the generation
        // (void:conv:<id> first, then void:conv:<id>:<n> after the n-th
        // reinstatement), and within a generation a repeat is still one void.
        $voidedAnOrder = in_array((string) $event['event_type'], MysqlCustomerRepository::ORDER_EVENT_TYPES, true);
        $units = Amount::toUnits($event['amount']);
        if ($event['event_type'] === 'purchase') {
            $units -= $this->linkedDebitUnits($userId, $id);
            if ($units < 0) {
                throw new LedgerIntegrityException('The linked debits exceed the purchase. Review the customer ledger.');
            }
        }
        // Even a fully refunded purchase needs its one order removed.
        $voidAmount = (float) Amount::fromUnits(-$units);
        $suffix = self::revenueGenerationSuffix($this->revenueGeneration($id, $userId));
        $void = $this->customers->insertRevenueEvent($userId, $customerId, [
            'event_type' => 'adjustment',
            'amount' => $voidAmount,
            'currency' => (string) $event['currency'],
            'occurred_at' => $now,
            'source' => 'conversion',
            'external_ref' => ($voidedAnOrder ? 'void:conv:' : 'void-nc:conv:') . $id . $suffix,
            'idempotency_key' => 'void:conv:' . $id . $suffix,
        ], $now);

        if ($void['inserted']) {
            $this->customers->adjustRollups($userId, $customerId, $voidedAnOrder ? -1 : 0, $voidAmount, 0.0, $now, $now);

            // Mirror the sale's line items negated (amount AND quantity)
            // onto the void event so product revenue/unit reports net the
            // deleted conversion out, exactly like the customer totals do.
            $itemsStmt = $this->conn->prepareWrite(
                'INSERT INTO 202_revenue_line_items
                    (user_id, event_id, product_id, sku, product_name, quantity, unit_price, amount, created_at)
                 SELECT user_id, ?, product_id, sku, product_name, -quantity, unit_price, -amount, ?
                 FROM 202_revenue_line_items WHERE event_id = ?'
            );
            $this->conn->bind($itemsStmt, 'iii', [$void['eventId'], $now, (int) $event['event_id']]);
            $this->conn->execute($itemsStmt);
            $itemsStmt->close();
        }
    }

    /**
     * The revived half of voidRevenueEvent(): a goal row the engine had
     * deleted counts again, so the revenue its deletion voided is posted to
     * the customer again — a new event of the original's type for the amount voided
     * (an order again when it was one, so the reconcile jobs' order count
     * and the cache agree), keyed reinstate:conv:<id>:<n>. The ledger stays
     * append-only: neither the purchase nor its void is touched. Nothing is
     * posted when the deletion voided nothing (an unlinked row, or none on
     * file for this generation). Runs inside the caller's transaction.
     */
    private function reinstateRevenueEvent(int $id, int $customerId, int $userId, int $clickId): void
    {
        if ($customerId <= 0) {
            return;
        }
        $eventStmt = $this->conn->prepareWrite(
            'SELECT event_id, amount, currency, event_type, transaction_id FROM 202_revenue_events WHERE conv_id = ? LIMIT 1'
        );
        $this->conn->bind($eventStmt, 'i', [$id]);
        $event = $this->conn->fetchOne($eventStmt);
        if ($event === null) {
            return;
        }
        $generation = $this->revenueGeneration($id, $userId);
        $voidStmt = $this->conn->prepareWrite(
            'SELECT amount FROM 202_revenue_events WHERE user_id = ? AND idempotency_key = ? LIMIT 1'
        );
        $this->conn->bind($voidStmt, 'is', [$userId, 'void:conv:' . $id . self::revenueGenerationSuffix($generation)]);
        $void = $this->conn->fetchOne($voidStmt);
        if ($void === null) {
            return; // the deletion voided nothing, so there is nothing to post again
        }

        $now = time();
        $key = 'reinstate:conv:' . $id . ':' . ($generation + 1);
        $eventType = (string) $event['event_type'];
        $amount = -(float) $void['amount'];
        $posted = $this->customers->insertRevenueEvent($userId, $customerId, [
            'event_type' => $eventType,
            'amount' => $amount,
            'currency' => (string) $event['currency'],
            'occurred_at' => $now,
            'source' => 'conversion',
            'click_id' => $clickId,
            'external_ref' => $key,
            'transaction_id' => $event['transaction_id'] !== null ? (string) $event['transaction_id'] : null,
            'idempotency_key' => $key,
        ], $now);
        if (!$posted['inserted']) {
            throw new LedgerIntegrityException('conversion ' . $id . ': its revenue was already reinstated as ' . $key . ' without a void since');
        }
        $this->customers->applyEventToRollups($userId, $customerId, $eventType, $amount, $now, $now);

        // The sale's line items again, as the void mirrored them negated.
        $itemsStmt = $this->conn->prepareWrite(
            'INSERT INTO 202_revenue_line_items
                (user_id, event_id, product_id, sku, product_name, quantity, unit_price, amount, created_at)
             SELECT user_id, ?, product_id, sku, product_name, quantity, unit_price, amount, ?
             FROM 202_revenue_line_items WHERE event_id = ?'
        );
        $this->conn->bind($itemsStmt, 'iii', [$posted['eventId'], $now, (int) $event['event_id']]);
        $this->conn->execute($itemsStmt);
        $itemsStmt->close();
    }

    /** How many times a conversion's revenue was reinstated (reinstateRevenueEvent()). */
    private function revenueGeneration(int $id, int $userId): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT COUNT(*) AS n FROM 202_revenue_events WHERE user_id = ? AND idempotency_key LIKE ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, 'reinstate:conv:' . $id . ':%']);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new RuntimeException('conversion ' . $id . ': its revenue generation could not be read');
        }

        return (int) $row['n'];
    }

    private static function revenueGenerationSuffix(int $generation): string
    {
        return $generation === 0 ? '' : ':' . $generation;
    }

    /**
     * Undo one revenue upload batch on one click: the batch's live rows on it
     * are soft-deleted as softDeleteLocked() deletes a row (postbacks settled,
     * revenue events voided with those of the reversals that stop netting),
     * and the click is recomputed from what is left, so the value an earlier
     * batch or conversion gave it, which the batch had superseded, counts
     * again (ClickValueCalculator, rule 2). UploadBatchUndo runs it per click.
     *
     * One transaction, the click's lock first; a lock error is retried once.
     * The report row is refreshed after the commit.
     *
     * @return int the rows removed: 0 when the click holds no live row of
     *             the account's batch
     */
    public function undoUploadBatchOnClick(int $userId, int $batchId, int $clickId): int
    {
        $ledger = new MysqlConversionLedger($this->conn);
        $sourceRef = SourceRef::uploadBatch($batchId);
        // A click that is gone (click retention keeps its conversions) has no
        // value to recompute or report row to refresh, and its rows of the
        // batch are still removed.
        $work = function (?array $click) use ($clickId, $userId, $ledger, $sourceRef): int {
            $rowsStmt = $this->conn->prepareWrite(
                'SELECT conv_id, customer_id, reverses_conv_id FROM 202_conversion_logs
                 WHERE click_id = ? AND user_id = ? AND source = ? AND source_ref = ? AND deleted = 0
                 ORDER BY conv_id FOR UPDATE'
            );
            $this->conn->bind($rowsStmt, 'iiss', [$clickId, $userId, ConversionSource::REVENUE_UPLOAD->value, $sourceRef]);
            $rows = $this->conn->fetchAll($rowsStmt);
            if ($rows === []) {
                return 0;
            }

            if ($click !== null) {
                $ledger->ensureManaged($clickId, $userId);
            }

            $affected = [];
            foreach ($rows as $row) {
                $convId = (int) $row['conv_id'];
                $del = $this->conn->prepareWrite(
                    'UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = ? AND user_id = ? AND deleted = 0'
                );
                $this->conn->bind($del, 'ii', [$convId, $userId]);
                if ($this->conn->executeUpdate($del) !== 1) {
                    throw new LedgerIntegrityException('upload row ' . $convId . ' was locked live and not deleted');
                }
                $this->outbox()->onReplaced($userId, $convId, null);
                $affected[] = $convId;
                if ($row['reverses_conv_id'] !== null) {
                    $affected[] = (int) $row['reverses_conv_id'];
                }
                $revStmt = $this->conn->prepareWrite(
                    'SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND reverses_conv_id = ?'
                );
                $this->conn->bind($revStmt, 'ii', [$clickId, $convId]);
                foreach ($this->conn->fetchAll($revStmt) as $rev) {
                    $affected[] = (int) $rev['conv_id'];
                }
            }

            if ($click !== null) {
                $ledger->recompute($clickId, (int) $click['aff_campaign_id'], $userId);
            }
            $ledger->enqueue(array_values(array_unique($affected)), 'counted_state');

            foreach ($rows as $row) {
                $convId = (int) $row['conv_id'];
                $this->voidRevenueEvent($convId, $row['customer_id'] !== null ? (int) $row['customer_id'] : 0, $userId);
                foreach ($this->liveReversalsOf($convId, $userId) as $reversal) {
                    $this->voidRevenueEvent($reversal['conv_id'], $reversal['customer_id'], $userId);
                }
            }

            return count($rows);
        };

        try {
            $removed = $ledger->clickTransaction($clickId, $userId, $work);
        } catch (Throwable $e) {
            if (!self::isRetryableLockError($e)) {
                throw $e;
            }
            $removed = $ledger->clickTransaction($clickId, $userId, $work);
        }
        if ($removed > 0) {
            $this->refreshReportRollup($clickId);
        }

        return $removed;
    }

    /**
     * Clear the conversions of the given clicks: the "delete subids" and
     * "clear subids" pages.
     *
     * Those pages used to set click_lead = 0 and leave every conversion row
     * in place, so the rows and the click disagreed from then on. Now each
     * click is cleared the way the ledger clears anything: under the click's
     * lock, a pre-ledger value is first carried in as its baseline row, every
     * live row is soft-deleted (and its revenue event voided, as softDelete()
     * does), and the click's value is recomputed from what is left — nothing,
     * so it is no longer a lead. One transaction per click, so a failure
     * part-way through a large clear leaves every click either cleared or
     * untouched, never half of one.
     *
     * @param list<int> $clickIds
     * @return int How many of the clicks belonged to the account and were cleared.
     */
    public function clearClicks(int $userId, array $clickIds): int
    {
        $ledger = new MysqlConversionLedger($this->conn);
        $cleared = 0;

        foreach (array_unique($clickIds) as $clickId) {
            $clickId = (int) $clickId;
            if ($clickId <= 0) {
                continue;
            }
            $work = function (?array $click) use ($clickId, $userId): bool {
                if ($click === null) {
                    return false;
                }
                $this->clearClickInTransaction($userId, $clickId, $click);

                return true;
            };

            try {
                $ok = $ledger->clickTransaction($clickId, $userId, $work);
            } catch (Throwable $e) {
                if (!self::isRetryableLockError($e)) {
                    throw $e;
                }
                $ok = $ledger->clickTransaction($clickId, $userId, $work);
            }
            if ($ok) {
                $cleared++;
                $this->refreshReportRollup($clickId);
            }
        }

        return $cleared;
    }

    /**
     * clearClicks()'s work on one click, in the caller's transaction, under
     * the click's lock the caller took first (MysqlConversionLedger::
     * lockClick(), whose row is $click): a pre-ledger value is carried in as
     * its baseline row, every live row is soft-deleted with its revenue
     * event voided and its postbacks cancelled or retracted, and the click
     * is recomputed. When the click itself is deleted, also retire all pending
     * notifications of older conversions so removing consent records is safe.
     * The report row is the caller's to refresh after the commit.
     *
     * @param array<string, mixed> $click
     * @return list<int> the conversions soft-deleted
     */
    public function clearClickInTransaction(int $userId, int $clickId, array $click, bool $deletingClick = false): array
    {
        if (!$this->conn->holdsLock('click:' . $clickId)) {
            throw new \LogicException('click ' . $clickId . ' is cleared under its lock, taken first in the transaction (MysqlConversionLedger::lockClick())');
        }

        return $this->conn->joinTransaction(function () use ($userId, $clickId, $click, $deletingClick): array {
            $ledger = new MysqlConversionLedger($this->conn);
            $ledger->ensureManaged($clickId, $userId);

            $rowsStmt = $this->conn->prepareWrite(
                'SELECT conv_id, customer_id FROM 202_conversion_logs
                 WHERE click_id = ? AND user_id = ? AND deleted = 0 FOR UPDATE'
            );
            $this->conn->bind($rowsStmt, 'ii', [$clickId, $userId]);
            $rows = $this->conn->fetchAll($rowsStmt);

            $deleted = [];
            foreach ($rows as $row) {
                $convId = (int) $row['conv_id'];
                $del = $this->conn->prepareWrite('UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = ? AND user_id = ? AND deleted = 0');
                $this->conn->bind($del, 'ii', [$convId, $userId]);
                if ($this->conn->executeUpdate($del) !== 1) {
                    throw new LedgerIntegrityException('conversion ' . $convId . ' was locked live and not deleted');
                }
                $this->voidRevenueEvent($convId, $row['customer_id'] !== null ? (int) $row['customer_id'] : 0, $userId);
                ContactHashes::forget($this->conn, $userId, 'conv_id', [$convId]);
                // As softDeleteLocked(): its postbacks cancelled or retracted.
                if (!$deletingClick) {
                    $this->outbox()->onReplaced($userId, $convId, null);
                }
                $deleted[] = $convId;
            }
            if ($deletingClick) {
                $this->outbox()->retireClick($userId, $clickId);
            }

            $ledger->recompute($clickId, (int) $click['aff_campaign_id'], $userId);
            if ($deleted !== []) {
                $ledger->enqueue($deleted, 'counted_state');
            }

            return $deleted;
        });
    }
}
