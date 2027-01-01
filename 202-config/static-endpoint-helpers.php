<?php

declare(strict_types=1);

if (!function_exists('p202RespondJsonError')) {
    function p202RespondJsonError(int $code, string $message): never
    {
        \Prosper202\InboundLog\RequestLog::current()?->refuse(null, $message, $code);
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode(['error' => true, 'code' => $code, 'msg' => $message]);
        die();
    }
}

if (!function_exists('p202InboundLogWatch')) {
    /** Logs this postback or pixel request when it ends (Prosper202\InboundLog\RequestLog). */
    function p202InboundLogWatch(mixed $db, string $endpoint): void
    {
        if (!$db instanceof mysqli) {
            return; // no database: the endpoint answers its own outage
        }
        try {
            \Prosper202\InboundLog\RequestLog::watch($db, $endpoint, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET);
        } catch (\Throwable $e) {
            error_log('Inbound log: could not watch the ' . $endpoint . ' request: ' . $e->getMessage());
        }
    }
}

const P202_POSTBACK_USER_AGENT = \Prosper202\Conversion\TrafficSourcePixels::POSTBACK_USER_AGENT;

// ── Postback authentication (9FZ0): one block, called once per endpoint ──
if (!function_exists('p202PostbackAuthRefusal')) {
    /**
     * Why this postback or pixel request may not change the conversions of
     * $userId's account, the account whose campaign or click it names, by
     * the saved postback its URL names or the account's setting
     * (Prosper202\Conversion\PostbackAuth\PostbackAuthGate), or null when
     * it may. Asked before anything is written. A refusal is logged, and
     * noted in the inbound log when there is one. A failed read refuses
     * (500; gpx.php has sent its image by then and only logs it), never
     * passes, except while the 1.9.80 upgrade has not run:
     * the table is not there yet, and the install works as 1.9.79 did, as
     * the upgrade leaves every account it finds.
     *
     * @param array<array-key, mixed> $read the request as the endpoint read it, when that is more than its query (gpb.php)
     * @return array{0: int, 1: string}|null the status and the sentence to answer
     */
    function p202PostbackAuthRefusal(mysqli $db, mixed $userId, string $endpoint, array $read = []): ?array
    {
        $account = is_int($userId) ? $userId
            : (is_string($userId) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $userId) === 1 ? (int) $userId : 0);
        try {
            $refusal = \Prosper202\Conversion\PostbackAuth\PostbackAuthGate::forConnection(new \Prosper202\Database\Connection($db))
                ->check($account, $endpoint, (string) ($_SERVER['QUERY_STRING'] ?? ''), time(), $read);
        } catch (\Throwable $authError) {
            // Not a database an early build stamped: an account on one can require a token already.
            if (\Prosper202\Database\SchemaVersion::pendingUpgrade($db, \Prosper202\Conversion\PostbackAuth\PostbackAuthGate::SINCE, false) !== null) {
                error_log($endpoint . ': postback authentication is not in force until the 1.9.80 upgrade runs ('
                    . $authError->getMessage() . ')');
                return null;
            }
            error_log($endpoint . ': postback authentication could not be checked for account ' . $account . ': ' . $authError->getMessage());
            $answer = [500, 'Failed to check postback authentication'];
            p202PostbackAuthNoteRefusal($account, 'failed', $answer[1], $answer[0]);
            return $answer;
        }
        if ($refusal === null) {
            return null;
        }
        error_log($endpoint . ': refused unauthenticated request for account ' . $account . ' (' . $refusal->reason . ')');
        p202PostbackAuthNoteRefusal($account, 'unauthenticated', $refusal->message, $refusal::STATUS);
        return [$refusal::STATUS, $refusal->message];
    }

    /**
     * p202PostbackAuthRefusal() for an endpoint that answers in JSON: a refusal ends the request with it.
     *
     * @param array<array-key, mixed> $read
     */
    function p202RequirePostbackAuth(mysqli $db, mixed $userId, string $endpoint, array $read = []): void
    {
        $refusal = p202PostbackAuthRefusal($db, $userId, $endpoint, $read);
        if ($refusal !== null) {
            p202RespondJsonError($refusal[0], $refusal[1]);
        }
    }

    /**
     * The refusal in the inbound log (Prosper202\InboundLog\RequestLog, PR
     * #379), when this install has it: looked up by name, so this file works
     * with and without it.
     */
    function p202PostbackAuthNoteRefusal(int $account, string $outcome, string $message, int $status): void
    {
        $logClass = 'Prosper202\\InboundLog\\RequestLog';
        $log = class_exists($logClass) && is_callable([$logClass, 'current']) ? call_user_func([$logClass, 'current']) : null;
        if (is_object($log) && method_exists($log, 'account') && method_exists($log, 'refuse')) {
            $log->account($account);
            $log->refuse($outcome, $message, $status);
        }
    }
}

// Request names read as one value, first non-blank wins; p202PostbackRequest() merges each as a unit.
const P202_ORDER_NUMBER_NAMES = ['txid', 'transaction_id', 'transactionid', 'order_id', 'orderid', 'oid', 't202txid'];
const P202_CUSTOMER_NAMES = ['cust', 'customer_ref'];
const P202_CUSTOMER_TYPE_NAMES = ['cust_type', 'customer_ref_type'];

if (!function_exists('p202ApplyConversionClickSide')) {
    /**
     * The click-side part of a conversion that is not its value: a CPA
     * campaign's cost moves onto the click (click_cpc = the tracker's CPA),
     * and a converting click is never left filtered.
     *
     * This used to set click_lead and click_payout as well. Those are now
     * derived from the click's ledger rows by MysqlConversionLedger::recompute(),
     * which runs in the same transaction right after this; writing them here
     * too would let the cache disagree with its rows (ClickValueWritersTest).
     *
     * @return bool Whether the 202_clicks update ran. The 202_clicks_spy copy
     *         is best-effort (its row may already have aged out), so its
     *         failure is logged, not returned.
     */
    function p202ApplyConversionClickSide(mysqli $db, int $clickId, string $clickCpa): bool
    {
        $cpa = trim($clickCpa);
        $setCost = $cpa !== '' && is_numeric($cpa);
        $conn = new \Prosper202\Database\Connection($db);

        $ok = true;
        if ($setCost) {
            // The report rollup sums click_cpc by the click's hour; mark it in
            // this same transaction (AttributionRollup rule 2). A failure
            // here is the caller's to roll back, not a best-effort skip: an
            // unmarked cost change would be read from a stale hour for good.
            \Prosper202\Report\RollupDirty::clickCost($conn, $clickId);
        }
        // The flag goes so reports count the conversion; what the filter decided stays (BotHold).
        (new \Prosper202\Click\MysqlClickRepository($conn))->keepUnrecordedVerdict($clickId);
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            $sql = $table === '202_clicks'
                ? ($setCost
                    ? 'UPDATE 202_clicks SET click_cpc = ?, click_filtered = 0 WHERE click_id = ?'
                    : 'UPDATE 202_clicks SET click_filtered = 0 WHERE click_id = ?')
                : ($setCost
                    ? 'UPDATE 202_clicks_spy SET click_cpc = ?, click_filtered = 0 WHERE click_id = ?'
                    : 'UPDATE 202_clicks_spy SET click_filtered = 0 WHERE click_id = ?');
            try {
                $stmt = $conn->prepareWrite($sql);
                if ($setCost) {
                    $conn->bind($stmt, 'si', [$cpa, $clickId]);
                } else {
                    $conn->bind($stmt, 'i', [$clickId]);
                }
                $conn->executeUpdate($stmt);
            } catch (\Prosper202\Database\Exceptions\QueryException $e) {
                if (\Prosper202\Database\Connection::isRunAgainError($e)) {
                    throw $e; // the conversion goes with it: the writer runs it again
                }
                error_log('p202ApplyConversionClickSide: the ' . $table . ' update failed: ' . $e->getMessage());
                if ($table === '202_clicks') {
                    $ok = false;
                }
            }
        }

        return $ok;
    }
}

if (!function_exists('p202ExtractReversal')) {
    /**
     * Whether a postback reverses an earlier conversion, and the network's
     * reference for the reversal.
     *
     * `status=reversed` marks one, as does JVZoo's `status=RFND`
     * (ReversalStatus); the transaction id names the conversion it reverses.
     * A negative `amount` with a transaction id already on file is a reversal
     * too, decided by the writer, which is the one place that can see whether
     * the id is on file. `reversal_id` is the network's own id
     * for the reversal; without one, a sale can be reversed once.
     *
     * @param array<string,mixed> $source Typically $_GET.
     * @return array{reversal: bool, reversal_ref: string}
     */
    function p202ExtractReversal(array $source): array
    {
        $ref = isset($source['reversal_id']) && is_scalar($source['reversal_id']) ? trim((string) $source['reversal_id']) : '';

        return ['reversal' => \Prosper202\Conversion\Ledger\ReversalStatus::reverses($source['status'] ?? null), 'reversal_ref' => $ref];
    }
}

if (!function_exists('p202FireTrafficSourcePixels')) {
    /**
     * Tell the click's traffic source about a conversion: the one sender for
     * every 202_ppc_account_pixels pixel, used by gpb.php and upx.php and by
     * the goal notifier (Prosper202\Goals\TrafficSourceNotifier). The rules
     * live in Prosper202\Conversion\TrafficSourcePixels::fire(), which this
     * delegates to so the paths that never load this file send the same.
     *
     * @param array<string, scalar> $tokens replaceTokens() tokens; the caller
     *        fills `transactionid` with the conversion's transaction id, or
     *        its dedupe key when the network sent none
     * @param (callable(string): (bool|\Prosper202\Notifications\PostbackResult))|null $fetch
     *        Performs a type-4 GET and says whether it succeeded; injected by tests.
     * @param (\Closure(): bool)|null $visitorMayBeTracked whether a Meta
     *        Purchase (type 6) may fire (p202ConversionMayTrack()); held back without it
     * @param \Prosper202\Conversion\AdPlatformConsent|null $consent the
     *        conversion's (AdPlatformConsent::ofConversion()); without one that
     *        allows it no pixel fires
     * @return array{markup: string, types: list<int>, server_calls: int, server_failures: int, browser_skipped: int, server_skipped: int, withheld: string|null}
     */
    function p202FireTrafficSourcePixels(
        mysqli $db,
        int $ppcAccountId,
        array $tokens,
        ?callable $fetch = null,
        bool $server = true,
        ?\Closure $visitorMayBeTracked = null,
        ?\Prosper202\Conversion\AdPlatformConsent $consent = null
    ): array {
        // $server false: the type-4 postbacks were queued with the
        // conversion (notify_traffic_source) and go out after the answer
        // (p202SendQueuedPostbacksAfterAnswer()) or from the worker.
        $conn = new \Prosper202\Database\Connection($db);

        return \Prosper202\Conversion\TrafficSourcePixels::fire($conn, $ppcAccountId, $tokens, $fetch, true, $server, $visitorMayBeTracked, $consent);
    }
}

if (!function_exists('p202ConversionPixelTokens')) {
    /**
     * The replaceTokens() tokens gpb.php and upx.php hand the click's traffic
     * source pixels: the click's values as stored. replaceTokens() URL-encodes
     * each, so a value SQL-escaped first reached the network altered
     * (O'Brien as O%5C%27Brien, HRR9). The referer is URL-encoded once
     * before that, as TrafficSourcePixels::clickTokens() gives it to the
     * queued postbacks.
     *
     * @param array<string, mixed> $click p202PostbackClickSql()'s row
     * @param array<string, string> $adClickIds AdClickIdColumns::of()
     * @return array<string, scalar>
     */
    function p202ConversionPixelTokens(
        int $clickId,
        array $click,
        array $adClickIds,
        string $cpc,
        string $payout
    ): array {
        $text = static fn (string $column): string => (string) ($click[$column] ?? '');

        return [
            'subid' => (string) $clickId,
            't202kw' => $text('keyword'),
            'c1' => $text('c1'),
            'c2' => $text('c2'),
            'c3' => $text('c3'),
            'c4' => $text('c4'),
            'gclid' => $text('gclid'),
            'gbraid' => $adClickIds['gbraid'],
            'wbraid' => $adClickIds['wbraid'],
            'ttclid' => $adClickIds['ttclid'],
            'msclkid' => $adClickIds['msclkid'],
            'fbclid' => $adClickIds['fbclid'],
            'oppref' => $adClickIds['oppref'],
            'utm_source' => $text('utm_source'),
            'utm_medium' => $text('utm_medium'),
            'utm_campaign' => $text('utm_campaign'),
            'utm_term' => $text('utm_term'),
            'utm_content' => $text('utm_content'),
            'cpc' => round((float) $cpc, 2),
            'cpc2' => $cpc,
            'timestamp' => time(),
            'payout' => $payout,
            'random' => mt_rand(1000000, 9999999),
            'referer' => urlencode($text('site_url_address')),
        ];
    }
}

if (!function_exists('p202ConversionMayTrack')) {
    /**
     * Whether this conversion request's visitor may be sent the click's
     * Meta Purchase: the privacy switches in force and the visitor's own
     * opt-out (p202MayRecogniseVisitor(), after p202ApplyOwnerPrivacy()), p202_consent and the click's campaign
     * (TrafficSourcePixels::visitorMayBeTracked()).
     *
     * @param array<string, mixed> $get
     */
    function p202ConversionMayTrack(mysqli $db, int $clickId, array $get): bool
    {
        return function_exists('p202MayRecogniseVisitor')
            && \Prosper202\Conversion\TrafficSourcePixels::visitorMayBeTracked(
                new \Prosper202\Database\Connection($db),
                $clickId,
                p202MayRecogniseVisitor($get, true),
                $get
            );
    }
}

if (!function_exists('p202ReleaseSender')) {
    /** Send the answer and go on without the sender (PHP-FPM, LiteSpeed); false where the server cannot. */
    function p202ReleaseSender(): bool
    {
        if (function_exists('fastcgi_finish_request')) {
            $released = fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            $released = litespeed_finish_request();
        } else {
            return false;
        }
        if ($released !== true) {
            return false;
        }
        ignore_user_abort(true);

        return true;
    }
}

if (!function_exists('p202AcceptPostback')) {
    /**
     * Keep a verified postback to record after its answer, when its account asks
     * for that (Prosper202\Conversion\PostbackQueue\FastPostbacks) and its answer
     * does not depend on what the writer finds. The receipt is committed when this
     * answers its id. Null: record it now, as ever; a failure to keep it is that too.
     *
     * @param list<mixed> $recording p202RecordConversion()'s arguments, $log to $items
     * @param array<array-key, mixed> $request
     * @param (\Closure(): bool)|null $answerIsKnown whether the endpoint can write its answer without the conversion
     */
    function p202AcceptPostback(mysqli $db, string $endpoint, array $recording, array $request, ?\Closure $answerIsKnown = null): ?int
    {
        try {
            $receipt = \Prosper202\Conversion\PostbackQueue\Receipt::of(...[...$recording, $request]);
            $conn = new \Prosper202\Database\Connection($db);
            if ($receipt === null || !\Prosper202\Conversion\PostbackQueue\FastPostbacks::enabledFor($conn, $receipt->userId())
                || ($answerIsKnown !== null && !$answerIsKnown())) {
                return null;
            }
            $receiptId = (new \Prosper202\Conversion\PostbackQueue\PostbackQueue($conn))->accept($endpoint, $receipt);
            if ($receiptId !== null) {
                \Prosper202\InboundLog\RequestLog::current()?->queued($receipt->clickId(), $receipt->transactionId);
            }

            return $receiptId;
        } catch (\Throwable $e) {
            error_log($endpoint . ': the postback could not be kept to record later, so it is recorded now: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<int> the kinds of pixel the traffic source account has, each once */
    function p202TrafficSourcePixelTypes(mysqli $db, int $ppcAccountId): array
    {
        if ($ppcAccountId <= 0) {
            return [];
        }
        $conn = new \Prosper202\Database\Connection($db);
        $stmt = $conn->prepareRead('SELECT DISTINCT pixel_type_id FROM 202_ppc_account_pixels WHERE ppc_account_id = ? ORDER BY pixel_type_id');
        $conn->bind($stmt, 'i', [$ppcAccountId]);

        return array_map('intval', array_column($conn->fetchAll($stmt), 'pixel_type_id'));
    }

    /** gpb.php's answer for a new conversion on a traffic source told by a server postback. */
    function p202AnswerPostbackSuccessful(): void
    {
        header('HTTP/1.1 202 Accepted', true, 202);
        header('Content-Type: application/json');
        echo json_encode(['error' => false, 'code' => 202, 'msg' => 'Postback successful']);
    }

    /**
     * After an accepted postback's answer is written: log the request, and where
     * the sender can be let go first, record what is due. Elsewhere the cron job does.
     */
    function p202WorkPostbacksAfterAnswer(mysqli $db, int $userId, int $receiptId): void
    {
        $released = p202ReleaseSender();
        $conn = new \Prosper202\Database\Connection($db);
        try {
            $inboundId = \Prosper202\InboundLog\RequestLog::current()?->write();
            if ($inboundId !== null) {
                (new \Prosper202\Conversion\PostbackQueue\PostbackWorker($conn))->logged($userId, $receiptId, $inboundId);
            }
        } catch (\Throwable $e) {
            error_log('Inbound log: receipt ' . $receiptId . ' could not be tied to its request: ' . $e->getMessage());
        }
        if (!$released) {
            return;
        }
        try {
            $recorded = (new \Prosper202\Conversion\PostbackQueue\PostbackWorker($conn))->drainInASlot(20);
            if ($recorded !== []) {
                (new \Prosper202\Notifications\NotificationOutbox($conn))->sendDue(20, $recorded, 20);
            }
        } catch (\Throwable $e) {
            error_log('p202 postback queue: receipt ' . $receiptId . ' was left to the cron job: ' . $e->getMessage());
        }
    }
}

if (!function_exists('p202SendQueuedPostbacksAfterAnswer')) {
    /**
     * Send a conversion's queued postbacks once the answer has gone to the
     * network (PHP-FPM, LiteSpeed). Where the client cannot be released first
     * the worker sends them, so the network never waits on a traffic source.
     */
    function p202SendQueuedPostbacksAfterAnswer(mysqli $db, int $convId): void
    {
        if ($convId <= 0) {
            return;
        }
        if (!p202ReleaseSender()) {
            return;
        }
        try {
            (new \Prosper202\Notifications\NotificationOutbox(new \Prosper202\Database\Connection($db)))
                ->sendDue(20, [$convId], 20);
        } catch (\Throwable $e) {
            error_log('conversion ' . $convId . ': its queued postbacks were left to the worker: ' . $e->getMessage());
        }
    }
}

if (!function_exists('p202ExtractTransactionId')) {
    /**
     * Pull a network-supplied transaction/order id from a request array so a
     * conversion can be recorded idempotently. Returns '' when none is present,
     * which means "no idempotency key available" (the conversion is still
     * recorded, it just cannot be de-duplicated on retry).
     *
     * `t202txid` is the name paid 1.9.56 pixels and postbacks send; it is read
     * last so it never outranks a modern name.
     *
     * @param array<string,mixed> $source Typically $_GET.
     */
    function p202ExtractTransactionId(array $source): string
    {
        foreach (P202_ORDER_NUMBER_NAMES as $key) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                $value = trim((string) $source[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }
}

if (!function_exists('p202ExtractCustomer')) {
    /**
     * Pull the LTV customer reference from a request array so the conversion
     * can be attributed to a persistent customer. Networks/carts pass their
     * stable id (merchant customer id, ESP hash, hashed email) as `cust`
     * (alias: customer_ref) with an optional `cust_type`. `customer_id` is
     * deliberately not accepted — see the note in the implementation.
     *
     * Returns [] when absent; otherwise keys customer_ref / customer_ref_type
     * ready to merge into the MysqlConversionRepository::record() payload.
     *
     * @param array<string,mixed> $source Typically $_GET.
     * @return array{customer_ref?: string, customer_ref_type?: string}
     */
    function p202ExtractCustomer(array $source): array
    {
        $ref = '';
        // Deliberately NOT 'customer_id': on public pixels that name would be
        // ambiguous with the authenticated API's internal numeric id (which
        // carries tenant-ownership checks). External references only here.
        foreach (P202_CUSTOMER_NAMES as $key) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                $value = trim((string) $source[$key]);
                if ($value !== '') {
                    $ref = $value;
                    break;
                }
            }
        }
        if ($ref === '') {
            return [];
        }

        $out = ['customer_ref' => $ref];
        foreach (P202_CUSTOMER_TYPE_NAMES as $key) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                $type = trim((string) $source[$key]);
                if ($type !== '') {
                    $out['customer_ref_type'] = $type;
                    break;
                }
            }
        }

        return $out;
    }
}

if (!function_exists('p202ExtractItems')) {
    /**
     * Pull a single product line item from pixel/postback query params
     * (`sku` and/or `product_id`, optional `product_name`, `qty`,
     * `unit_price`). Pixels carry at most one product; multi-line orders go
     * through the authenticated V3 API. Returns [] when no product params
     * are present.
     *
     * @param array<string,mixed> $source Typically $_GET.
     * @return list<array<string,mixed>>
     */
    function p202ExtractItems(array $source): array
    {
        $sku = isset($source['sku']) && is_scalar($source['sku']) ? trim((string) $source['sku']) : '';
        $productId = isset($source['product_id']) && is_scalar($source['product_id']) ? trim((string) $source['product_id']) : '';
        if ($sku === '' && $productId === '') {
            return [];
        }

        $item = [];
        if ($productId !== '') {
            $item['external_product_id'] = $productId;
        }
        if ($sku !== '') {
            $item['sku'] = $sku;
        }
        if (isset($source['product_name']) && is_scalar($source['product_name']) && trim((string) $source['product_name']) !== '') {
            $item['name'] = trim((string) $source['product_name']);
        }
        if (isset($source['qty']) && is_numeric($source['qty'])) {
            $quantity = (float) $source['qty'];
            // A non-positive quantity is malformed and would make
            // insertLineItems() throw INSIDE the conversion transaction, so
            // the static endpoints would lose the CORE conversion just because
            // optional product metadata was bad. Drop the line item instead —
            // the conversion still records. Coercing qty to 1 would invent data
            // the caller never sent (CLAUDE.md #4), so we discard the item.
            if ($quantity <= 0) {
                return [];
            }
            $item['quantity'] = $quantity;
        }
        if (isset($source['unit_price']) && is_numeric($source['unit_price'])) {
            $item['unit_price'] = (float) $source['unit_price'];
        }

        return [$item];
    }
}

if (!function_exists('p202MintPersonalizationCookieJs')) {
    /**
     * LTV landing-page personalization: mint a token for a visitor who
     * resolves to a known customer through an EXPLICIT signal (a cust/c-param
     * alias from the beacon params that carries a valid cust_sig, or a prior
     * click already stamped with a customer — never IP guessing; see
     * resolveVisitorCustomer()) and return the JS statement that stores
     * it as a FIRST-PARTY cookie on the landing page's own domain (the same
     * createCookie() delivery record_simple/record_adv already use for the
     * subid — the tracker and the LP are usually different domains, so a
     * Set-Cookie header here would be invisible to the LP's JS).
     *
     * Returns '' when the request refuses consent (p202_consent, Global
     * Privacy Control), personalization is disabled, the visitor is unknown,
     * or anything fails — the beacon response must never break.
     *
     * @param array<string,mixed> $get The beacon's $_GET (carries c1-c4/cust).
     * @param bool $cookiesAllowed false for a visitor the privacy setting
     *        or their own refusal holds back (p202MayRecogniseVisitor()): the engagement is still stamped,
     *        and no token is minted, since no cookie may carry it. It was
     *        minted and set under every setting.
     */
    function p202MintPersonalizationCookieJs(
        mysqli $db,
        int $userId,
        array $get,
        int $clickId,
        bool $cookiesAllowed = true
    ): string {
        // A visitor who refused is linked to no customer: no stamp, no token.
        if (\Prosper202\Identity\RequestSignals::refused($_SERVER, $get)) {
            return '';
        }
        try {
            $conn = new \Prosper202\Database\Connection($db);
            $repo = new \Prosper202\Ltv\MysqlPersonalizationRepository($conn);

            // The beacon request hits the tracking domain, so the request
            // cookies are the tracker's own: the prior click's subid.
            $cookieSubid = \Prosper202\Http\ClickCookie::value($_COOKIE, 'tracking202subid');
            $cookieClickId = is_numeric($cookieSubid) ? (int) $cookieSubid : 0;

            // Engagement (ABM): whenever the visitor resolves to a known
            // customer — through any explicit signal — stamp this pageview's
            // click so browsing behavior becomes per-customer queryable, and
            // touch the customer's activity recency. Stamping is independent
            // of whether a new token gets minted below.
            $engagementCustomerId = $repo->resolveVisitorCustomer($userId, $get, $cookieClickId, true);
            if ($engagementCustomerId !== null && $clickId > 0) {
                $customers = new \Prosper202\Ltv\MysqlCustomerRepository($conn);
                $customers->stampClickCustomer($clickId, $engagementCustomerId);
                $touch = $conn->prepareWrite(
                    'UPDATE 202_customers SET last_activity_time = GREATEST(last_activity_time, ?), updated_at = ?
                     WHERE customer_id = ? AND user_id = ?'
                );
                $now = time();
                $conn->bind($touch, 'iiii', [$now, $now, $engagementCustomerId, $userId]);
                $conn->executeUpdate($touch);
            }

            // An empty allowlist only turns PERSONALIZATION off — the ABM
            // stamping above must still run, so this gate sits between them.
            // So does privacy: a visitor held back gets no cookie to carry a
            // token in.
            if (!$cookiesAllowed || $repo->allowedFields($userId) === []) {
                return '';
            }

            // The LP reports its token cookie via the beacon (the cookie
            // lives on the LP domain, invisible to this request). While the
            // page holds a USABLE token, only a fresh EXPLICIT identity
            // signal justifies re-minting — repeat pageviews within a visit
            // reuse one token. A dead token (expired before first use, or
            // past its replay window) must NOT suppress reminting, or a
            // cookie-recognized visitor loses personalization until the
            // 30-day LP cookie drains.
            //
            // Wire values (the beacon URL is a GET, so it must never carry
            // the bearer token itself — server/proxy/CDN logs capture query
            // strings): current snippets send 'h:' + sha256(token) from the
            // companion hash cookie; '1' is the legacy bare presence flag
            // (unknown state — treated as usable, the conservative
            // pre-validation behavior); anything else is a raw token from a
            // cached pre-digest snippet, still validated directly. ':' is
            // outside the token's base64url charset, so the digest form can
            // never be mistaken for a raw token.
            $pageToken = isset($get['p13n_have']) ? trim((string) $get['p13n_have']) : '';
            $pageHasToken = $pageToken !== '' && $pageToken !== '0';
            if ($pageHasToken && $pageToken !== '1') {
                $pageHasToken = str_starts_with($pageToken, 'h:')
                    ? $repo->tokenHashIsUsable(substr($pageToken, 2), time())
                    : $repo->tokenIsUsable($pageToken, time());
            }

            $customerId = $pageHasToken
                ? $repo->resolveVisitorCustomer($userId, $get, $cookieClickId, false)
                : $engagementCustomerId;
            if ($customerId === null) {
                return '';
            }

            $token = $repo->mint($userId, $customerId, $clickId, time());

            // Two 30-day LP-domain cookies: the bearer token itself (read by
            // the LP's POST-only p13n/redeem and event calls) and its 'h:'
            // sha256 digest, which is what the beacon reports back in the
            // record.php GET URL — the bearer must never appear in a query
            // string that request logs capture. Token is base64url, digest
            // is hex, so json_encode yields clean JS string literals.
            return 'createCookie(\'tracking202p13n\',' . json_encode($token) . ',30);'
                . 'createCookie(\'tracking202p13nh\',' . json_encode('h:' . hash('sha256', $token)) . ',30);';
        } catch (\Throwable $e) {
            error_log('p202MintPersonalizationCookieJs failed: ' . $e->getMessage());
            return '';
        }
    }
}

if (!function_exists('p202PostbackConfirmedBy')) {
    /** What this gpb.php or pb.php request proved for the account, asked once per request, before it records anything. */
    function p202PostbackConfirmedBy(mysqli $db, mixed $userId, string $endpoint): \Prosper202\Conversion\Ledger\ConfirmedBy
    {
        return \Prosper202\Conversion\Ledger\ConfirmedBy::ofPostbackRequest(
            new \Prosper202\Database\Connection($db),
            (int) $userId,
            $endpoint,
            (string) ($_SERVER['QUERY_STRING'] ?? ''),
            time()
        );
    }
}

if (!function_exists('p202RefuseAmount')) {
    /**
     * A postback or pixel whose amount cannot be read (SentAmount::$refusal)
     * records no conversion: the Inbound Log says so. The visitor's refusal
     * of consent on the same request is stored all the same, as the writer
     * stores it for an amount it refuses.
     *
     * @param array<string, mixed> $request
     */
    function p202RefuseAmount(mysqli $db, int $clickId, int $userId, array $request, string $refusal): void
    {
        \Prosper202\InboundLog\RequestLog::current()?->refuse('invalid_amount', $refusal, 422);
        if (!\Prosper202\Identity\RequestSignals::consentGiven($request)) {
            \Prosper202\Identity\ConsentRefusal::recordOnItsOwn(
                new \Prosper202\Database\Connection($db),
                $clickId,
                $userId,
                time()
            );
        }
    }
}

if (!function_exists('p202RecordConversion')) {
    /**
     * Record a conversion atomically and idempotently for the legacy static
     * postback/pixel endpoints (gpx/gpb/upx).
     *
     * Thin adapter over the canonical writer MysqlConversionRepository::record():
     * the click is locked (SELECT ... FOR UPDATE), the conversion is de-duplicated
     * on its dedupe key (idempotent replay), and the ledger row, the click-side
     * update (CPA cost, filtered flag) and the recompute of the click's value
     * from its rows commit or roll back together. The dirty-hour cache write
     * happens after commit, only for a newly recorded conversion.
     *
     * @param array<string,int|float|string|bool> $log Conversion_logs column values.
     *        Required keys: click_id, user_id, conv_time, ip, pixel_type,
     *        user_agent, and once_per_click (bool); the campaign, click time
     *        and time_difference are the credited visit's, read under the
     *        writer's lock. Optional: source (a ConversionSource value; defaults
     *        from pixel_type), reversal and reversal_ref (see
     *        p202ExtractReversal), consent_withheld (bool: the request
     *        withheld consent, !RequestSignals::consentGiven(); absent is
     *        given), confirmed_by (a ConfirmedBy: what the request proved;
     *        absent is not recorded), once_per_click_strict (bool: with once_per_click, the
     *        click converts once whatever keyed its earlier rows, the gate
     *        px, pb and gpx apply before the writer; given for a request
     *        that refuses consent, which passes that gate to have its
     *        refusal stored, so it records no more than a consenting one
     *        would). click_payout is read only when
     *        $usePixelPayout: without an explicit amount the writer applies
     *        the campaign's default.
     *        once_per_click has no default on purpose: without an id a
     *        retry cannot be told from a repeat, so an endpoint that forgot
     *        it double-recorded every id-less retry (gpb.php and upx.php
     *        did). Every caller now says which it wants, and one that says
     *        nothing is refused before any database work.
     * @param \Prosper202\Conversion\Ledger\MatchMethod $matchedBy how the
     *        endpoint found the click: its parameter, a cookie, or the
     *        visitor's address (stored as match_method).
     * @param array{customer_ref?: string, customer_ref_type?: string} $customer
     *        LTV customer identity (see p202ExtractCustomer); [] = unlinked.
     * @param list<array<string,mixed>> $items Product line items for the
     *        revenue ledger event (see p202ExtractItems); [] = none.
     * @param string|null $purLinkSubid verified again under the route transaction when supplied
     * @param string|null $purLinkKey installation signing key for that SubID
     * @param (\Closure(list<mixed>): ?int)|null $accept keeps the conversion to record later
     *        (p202AcceptPostback()): the receipt's id, or null to record it now. Not asked for
     *        a signed SubID, whose offer decides.
     * @return array{conv_id:int, duplicate:bool, transaction_id:string, dedupe_key:string, payout:string, currency:string, reverses_conv_id:int, receipt_id?:int}
     *         receipt_id only when $accept kept it: nothing is recorded yet.
     *         conv_id is 0 when the source click no longer exists (no orphan
     *         row is written) or an id-less hit found the click already
     *         converted (duplicate). dedupe_key is the row's ledger key, which
     *         the traffic-source pixel sends in place of a transaction id the
     *         network never gave. reverses_conv_id is the sale a reversal row
     *         nets against, 0 for every other row: a reversal is not a new
     *         conversion, so the caller must not announce it as one.
     */
    function p202RecordConversion(
        mysqli $db,
        array $log,
        \Prosper202\Conversion\Ledger\MatchMethod $matchedBy,
        string $clickCpa,
        bool $usePixelPayout,
        string $clickPayout,
        string $transactionId = '',
        array $customer = [],
        array $items = [],
        ?string $purLinkSubid = null,
        ?string $purLinkKey = null,
        ?\Closure $accept = null,
    ): array {
        $clickId = (int) ($log['click_id'] ?? 0);
        if ($clickId <= 0) {
            throw new \InvalidArgumentException('p202RecordConversion: click_id must be a positive integer');
        }
        if (!array_key_exists('once_per_click', $log) || !is_bool($log['once_per_click'])) {
            throw new \InvalidArgumentException(
                'p202RecordConversion: once_per_click must be given as a bool (true for an id-less hit that must convert a click once)'
            );
        }
        if (array_key_exists('once_per_click_strict', $log) && !is_bool($log['once_per_click_strict'])) {
            throw new \InvalidArgumentException('p202RecordConversion: once_per_click_strict must be a bool');
        }
        if ($accept !== null && $purLinkSubid === null && $purLinkKey === null) {
            $receiptId = $accept([$log, $matchedBy, $clickCpa, $usePixelPayout, $clickPayout, $transactionId, $customer, $items]);
            if ($receiptId !== null) {
                return ['conv_id' => 0, 'duplicate' => false, 'transaction_id' => trim($transactionId), 'dedupe_key' => '',
                    'payout' => '', 'currency' => '', 'reverses_conv_id' => 0, 'receipt_id' => $receiptId];
            }
        }

        // Delegate the transactional lock + idempotency + insert to the single
        // canonical conversion writer (MysqlConversionRepository). The legacy
        // click-side update (lead flag, cpa, spy table) runs inside that same
        // transaction via the callback, so the click flag and the audit row commit
        // or roll back together. Dirty-hour cache invalidation is deferred to after
        // commit so the click-row lock is not held across memcache I/O.
        $conn = new \Prosper202\Database\Connection($db);
        $repo = new \Prosper202\Conversion\MysqlConversionRepository($conn);

        // The campaign and click time are the visit the writer's click lock
        // reads, and time_difference is taken from it: a caller's read of the
        // click came before the lock, and a re-click committed in between
        // would name the visit before the one the conversion credits.
        $data = [
            'click_id'        => $clickId,
            'transaction_id'  => trim($transactionId),
            'conv_time'       => (int) ($log['conv_time'] ?? time()),
            'legacy_time_difference' => true,
            'ip'              => (string) ($log['ip'] ?? ''),
            'pixel_type'      => (int) ($log['pixel_type'] ?? 0),
            'user_agent'      => (string) ($log['user_agent'] ?? ''),
        ];
        if (isset($log['expected_campaign_id'])) {
            $data['expected_campaign_id'] = (int) $log['expected_campaign_id'];
        }
        if ($usePixelPayout) {
            // An explicit amount. Without one the writer applies the campaign's
            // default — the click's current value in replace mode, the
            // campaign payout in accumulate mode — rather than trusting a
            // cached click_payout that may be a running total.
            $data['payout'] = $clickPayout !== '' ? $clickPayout : (string) ($log['click_payout'] ?? '0');
        }
        $data['source'] = isset($log['source']) && $log['source'] !== ''
            ? (string) $log['source']
            : match ((int) ($log['pixel_type'] ?? 0)) {
                1 => \Prosper202\Conversion\Ledger\ConversionSource::PIXEL->value,
                2 => \Prosper202\Conversion\Ledger\ConversionSource::POSTBACK->value,
                3 => \Prosper202\Conversion\Ledger\ConversionSource::UNIVERSAL_PIXEL->value,
                default => \Prosper202\Conversion\Ledger\ConversionSource::API->value,
            };
        if (($log['provider_receipt'] ?? null) instanceof \Prosper202\PaymentNotification\ProviderReceipt) {
            $data['provider_receipt'] = $log['provider_receipt'];
            $data['shopify_order_refunded'] = ($log['shopify_order_refunded'] ?? false) === true;
        }
        if (isset($log['currency']) && (string) $log['currency'] !== '') {
            // The currency a payment provider states its amount in, when it
            // is not the account's: the row records the amount in it.
            $data['currency'] = (string) $log['currency'];
        }
        if (!empty($log['reversal'])) {
            $data['reversal'] = true;
        }
        if (isset($log['reversal_ref']) && (string) $log['reversal_ref'] !== '') {
            $data['reversal_ref'] = (string) $log['reversal_ref'];
        }
        if (!empty($log['reversal']) && isset($log['expected_reversal_target'])) {
            $data['expected_reversal_target'] = $log['expected_reversal_target'];
        }
        if (!empty($log['reversal']) && isset($log['reversal_replacement_fingerprint'])) {
            $data['reversal_replacement_fingerprint'] = (string) $log['reversal_replacement_fingerprint'];
        }
        if (!empty($log['reversal']) && !empty($log['reverses_carried_value'])) {
            // With no sale under its id, the reversal nets against the value
            // the click carried from before the ledger (its legacy baseline).
            $data['reverses_carried_value'] = true;
        }
        if (!empty($log['reversal']) && !empty($log['cap_at_sale'])) {
            // A reversal stating more than its sale takes back the whole sale,
            // capped by the writer under the click lock (R4CE).
            $data['cap_at_sale'] = true;
        }
        if (!empty($log['reversal']) && !empty($log['reverses_partially'])) {
            // Another partial refund of a sale, capped at what is left of it
            // under the click lock (T4PZ).
            $data['reverses_partially'] = true;
        }
        if (!empty($log['notify_traffic_source'])) {
            // Queue the click's traffic-source server postbacks with the row
            // (NotificationOutbox), in its transaction; they are sent after
            // the answer or by the worker.
            $data['notify_traffic_source'] = true;
        }
        if (isset($log['event_name']) && (string) $log['event_name'] !== '') {
            // The `event=` of a hit on a campaign without goals: kept on the
            // row for the breakdown, and nothing else (p202RecordWebEvent).
            $data['event_name'] = (string) $log['event_name'];
        }
        if (array_key_exists('consent_withheld', $log)) {
            // The request's own refusal (RequestSignals::consentGiven()),
            // stored with the row: no destination is sent it.
            $data['consent_withheld'] = $log['consent_withheld'];
        }
        if (array_key_exists('confirmed_by', $log)) {
            // What this request proved (ConfirmedBy), stored with the row.
            $data['confirmed_by'] = $log['confirmed_by'];
        }
        if ($log['once_per_click']) {
            // The one-conversion-per-click rule for id-less hits, enforced by
            // the writer under its click lock (see MysqlConversionRepository::record).
            // Unkeyed: an accumulate campaign's id-less row is already its
            // one plain conversion by its ledger key, owed once even on a
            // click that is a lead through keyed sales; a replace-mode one is
            // keyed by its own row, so the click's lead flag is the guard.
            $data['once_per_click_unkeyed'] = true;
            if (($log['once_per_click_strict'] ?? false) === true) {
                // The endpoint's own gate: a click that is a lead converts no more.
                $data['once_per_click'] = true;
            }
        }

        // LTV: customer identity + product line items ride the same
        // transactional write (customer upsert, ledger event, line items and
        // rollup bump commit together with the conversion).
        if (!empty($customer['customer_id'])) {
            $data['customer_id'] = (int) $customer['customer_id'];
        }
        if (!empty($customer['customer_ref'])) {
            $data['customer_ref'] = (string) $customer['customer_ref'];
            if (!empty($customer['customer_ref_type'])) {
                $data['customer_ref_type'] = (string) $customer['customer_ref_type'];
            }
        }
        if (!empty($customer['customer_crm']) && is_array($customer['customer_crm'])) {
            // CRM fields (name/email/company/...) are applied on customer
            // CREATE by the writer; dropping them here would silently lose
            // caller-supplied identity data.
            $data['customer_crm'] = $customer['customer_crm'];
        }
        if ($items !== []) {
            $data['items'] = $items;
        }

        $clickSideUpdate = function (int $lockedClickId, float $payout) use ($db, $clickCpa): void {
            if (!p202ApplyConversionClickSide($db, $lockedClickId, $clickCpa)) {
                throw new \RuntimeException('p202RecordConversion: click update failed for click ' . $lockedClickId);
            }
        };
        if ($purLinkSubid !== null) {
            if ($purLinkKey === null) {
                throw new \InvalidArgumentException('A signed PurLink requires an installation key');
            }
            $result = (new \Prosper202\Click\PurLinkExit($conn))->recordConversion(
                $purLinkSubid, $purLinkKey, $data, $matchedBy, $clickSideUpdate
            );
            if ($result === null) {
                throw new \Prosper202\Conversion\PurLinkCampaignChanged('PurLink no longer matches its click and campaign');
            }
        } else {
            $result = $repo->record((int) ($log['user_id'] ?? 0), $data, $matchedBy, $clickSideUpdate);
        }

        // The report row (202_dataengine) is re-rolled by the repository's
        // record() after its commit, for this path and every other writer
        // alike, as the conversion.recorded bridge event is.

        // A pixel's product (sku=, product_id=, …) is stored on the
        // customer's revenue event, and a hit that links to no customer (no
        // cust=, a click linked to none, no customer c-param) has none. The
        // API refuses such a body; a pixel has nobody to answer and refusing
        // would lose the conversion too, so the conversion stands and the
        // log says what was not stored, findable by click and field.
        if (!empty($result['ltvDropped'])) {
            error_log(sprintf(
                'p202 conversion %d on click %d: %s not stored, no LTV customer is linked to the click'
                . ' (send cust= on the pixel or postback, or set the account\'s customer c-param)',
                (int) $result['convId'],
                $clickId,
                implode(' and ', $result['ltvDropped'])
            ));
        }

        \Prosper202\InboundLog\RequestLog::current()?->conversionWritten(
            $clickId,
            (int) $result['convId'],
            (bool) $result['duplicate'],
            trim($transactionId),
            (bool) ($result['clickFound'] ?? true)
        );

        return [
            'conv_id' => $result['convId'],
            'duplicate' => $result['duplicate'],
            'transaction_id' => trim($transactionId),
            'dedupe_key' => (string) ($result['dedupeKey'] ?? ''),
            'payout' => isset($result['payout']) ? (string) $result['payout'] : '',
            // The currency the row recorded the payout in ('' when none was).
            'currency' => (string) ($result['currency'] ?? ''),
            'reverses_conv_id' => (int) ($result['reversesConvId'] ?? 0),
        ];
    }
}

if (!function_exists('p202PostbackRequest')) {
    /**
     * A server postback's parameters: the query string's, with a form-encoded
     * body's for any name the query leaves out or blank (paid 1.9.56 gpb.php
     * read a POST body, and its URLs carry blank `amount=&subid=`).
     * Aliases of one value (subid/sid, the order-number names, ...) are one
     * group: a query naming any member keeps all of the body's out, since the
     * readers pick by alias rank. A value that trims to '' is blank, as the
     * readers see it. p202_consent is a switch: present in the query, even
     * blank, it keeps the body's out. Body names are lowercased, as
     * connect2.php does $_GET's.
     *
     * @param array<array-key,mixed> $query $_GET
     * @param array<array-key,mixed> $body  $_POST (empty unless a form-encoded POST)
     * @return array<array-key,mixed>
     */
    function p202PostbackRequest(array $query, array $body): array
    {
        $blank = static fn (mixed $value): bool => $value === null || (is_string($value) && trim($value) === '');
        $body = array_change_key_case($body, CASE_LOWER);
        $consent = \Prosper202\Identity\RequestSignals::CONSENT_PARAM;
        if (array_key_exists($consent, $query)) {
            unset($body[$consent]);
        }
        // cust_sig signs cust: both come from one source.
        $groups = [
            ['subid', 'sid'],
            P202_ORDER_NUMBER_NAMES,
            [...P202_CUSTOMER_NAMES, 'cust_sig'],
            P202_CUSTOMER_TYPE_NAMES,
            ['sku', 'product_id'],
        ];
        foreach ($groups as $group) {
            foreach ($group as $name) {
                if (!$blank($query[$name] ?? null)) {
                    foreach ($group as $alias) {
                        unset($body[$alias]);
                    }
                    break;
                }
            }
        }
        $request = $query;
        foreach ($body as $name => $value) {
            if (!array_key_exists($name, $request) || ($blank($request[$name]) && !$blank($value))) {
                $request[$name] = $value;
            }
        }

        return $request;
    }
}

if (!function_exists('p202ParseClickId')) {
    /**
     * A click id from untrusted input (a cookie, a query parameter, a
     * network's tracking code), or null when the value is not exactly one.
     *
     * Digits only, no sign, no leading zero, within bigint. `is_numeric()`
     * followed by an int cast accepted "123.9", "1e3" and " 42" and silently
     * turned each into a DIFFERENT click, so a corrupted cookie could credit a
     * conversion to a real click nobody meant (the same shape as CLAUDE.md
     * error pattern #18). The round trip pins the value: what is returned
     * prints back as exactly what was given.
     */
    function p202ParseClickId(mixed $value): ?int
    {
        return \Prosper202\Click\ClickId::parse($value);
    }
}

if (!function_exists('p202ParseSubid')) {
    /** The click a returned subid names: its bare id, or this install's referral token. */
    function p202ParseSubid(mixed $value): ?int
    {
        return \Prosper202\Click\ClickRef::plain($value);
    }
}

if (!function_exists('p202ClickByAdClickId')) {
    /**
     * The click a server postback means when it names none: the one click
     * carrying an ad click id it sends back (Prosper202\Click\ClickByAdClickId),
     * under the id's own name (gclid, ...) or in a parameter an account
     * lists (ClickIdParameters). Asked only where the SubID is missing:
     * subid and sid each absent, blank or the network's unfilled macro
     * (UnfilledPlaceholder). A SubID that is present and names no click is
     * refused by the caller as before, and never reaches this.
     *
     * Null when the SubID is not missing or the request sends no ad click
     * id: the caller answers as it always has. Otherwise the click, or the
     * request ends here with p202FindClickByAdClickId()'s refusal.
     *
     * An id under its own name may find any account's click; one in a listed
     * parameter only a click of the account listing it (`owners`, which the
     * caller holds the click's owner to). Either way the caller holds the
     * request to the owner's postback authentication before anything is
     * written, as it does for a click a SubID names.
     *
     * @param array<array-key, mixed> $request p202PostbackRequest()'s
     * @return array{click_id: int, owners: list<int>|null}|null
     */
    function p202ClickByAdClickId(mysqli $db, array $request, string $endpoint): ?array
    {
        $found = p202FindClickByAdClickId($db, $request, $endpoint);
        if ($found === null || !isset($found['refused'])) {
            return $found;
        }
        if ($found['refused']['retry_after'] !== null) {
            header('Retry-After: ' . $found['refused']['retry_after']);
        }
        p202RespondJsonError($found['refused']['status'], $found['refused']['message']);
    }

    /**
     * p202ClickByAdClickId()'s lookup, answering instead of responding, for
     * a caller that cannot end the request with it (a pixel, whose visitor
     * is owed the same answer whatever the lookup found).
     *
     * Null when the SubID is not missing or the request sends no ad click
     * id. Otherwise the click, or `refused`: the answer p202ClickByAdClickId()
     * ends the request with. No click carries the id (404), the clicks
     * carrying it do not say which one converted (409, the reason only in
     * the inbound log of the account every one of them is of, or
     * unattributed when they span accounts: the request is not authenticated
     * yet), the 1.9.80 upgrade has not run, so the lookup is missing or not
     * yet filled (503, retried after `retry_after` seconds), or the lookup
     * failed (500, so a sender that retries failures does). The ids' values
     * go to no log.
     *
     * @param array<array-key, mixed> $request
     * @return array{click_id: int, owners: list<int>|null}
     *         |array{refused: array{status: int, message: string, retry_after: int|null}}
     *         |null
     */
    function p202FindClickByAdClickId(mysqli $db, array $request, string $endpoint): ?array
    {
        foreach (['subid', 'sid'] as $name) {
            if (!\Prosper202\Conversion\UnfilledPlaceholder::isMissing($request[$name] ?? null)) {
                return null;
            }
        }
        $refused = static fn (int $status, string $message): array
            => ['refused' => ['status' => $status, 'message' => $message, 'retry_after' => null]];
        $conn = \Prosper202\Repository\LookupRepositoryFactory::connection($db);
        $sent = \Prosper202\Click\ClickByAdClickId::sent($request);
        $unreadable = $sent['unreadable'];
        $names = array_keys($sent['ids']);
        $ownIds = [];
        $found = null;
        try {
            foreach (\Prosper202\Conversion\ClickIdParameters::ofEveryAccount($conn) as $userId => $listed) {
                $own = \Prosper202\Click\ClickByAdClickId::sent($request, $listed);
                $unreadable ??= $own['unreadable'];
                if ($own['ids'] !== []) {
                    $ownIds[$userId] = $own['ids'];
                    $names = [...$names, ...array_keys($own['ids'])];
                }
            }
            if ($names !== []) {
                // What a retry of this sale is known by, so it lands where the sale already is.
                $transactionId = p202ExtractTransactionId($request);
                $eventId = null;
                if (array_key_exists('event', $request)) {
                    try {
                        $event = \Prosper202\Goals\WebEvents::fromQuery($request, $transactionId, time(), false);
                        $eventId = $event->eventId;
                    } catch (\Prosper202\Goals\InvalidGoalDefinition) {
                        $eventId = null; // refused by name where the event is recorded
                    }
                }
                $found = \Prosper202\Click\ClickByAdClickId::find(
                    $conn,
                    $sent['ids'],
                    $ownIds,
                    time() - \Prosper202\Click\ClickByAdClickId::LOOKBACK,
                    $transactionId,
                    $eventId
                );
            }
        } catch (\Throwable $lookupError) {
            $pending = p202AdClickIdLookupPendingRefusal($db, $endpoint, $lookupError->getMessage());
            if ($pending !== null) {
                return $pending;
            }
            error_log($endpoint . ': the click could not be looked up by the ad click id sent: '
                . $lookupError->getMessage());

            return $refused(500, 'Failed to look the click up by the ad click id sent');
        }
        $status = $found['status'] ?? \Prosper202\Click\ClickByAdClickId::NONE;
        if ($status === \Prosper202\Click\ClickByAdClickId::AMBIGUOUS) {
            // Which clicks carry an id is not told to a request no account has authenticated. The reason
            // goes to the log of the one account the clicks are all of, which can settle it; across
            // accounts, to no account's.
            $log = \Prosper202\InboundLog\RequestLog::current();
            $log?->clickFoundBy($found['why'] ?? '');
            if (($found['account'] ?? null) !== null) {
                $log?->account($found['account']);
            }

            return $refused(409, 'SubID not found, and the ad click id sent does not name one click.'
                . ' No conversion was recorded. Fill in the SubID in the postback URL.');
        }
        if ($status === \Prosper202\Click\ClickByAdClickId::ONE && $found !== null && $found['click_id'] !== null) {
            // An unreadable value beside an id that found its click (another account may list its name) is not asked.
            \Prosper202\InboundLog\RequestLog::current()?->clickFoundBy(
                'The SubID was not filled in; the click was found by the ' . implode(', ', $found['matched']) . ' sent.'
                . ($found['of'] > 1 ? ' ' . $found['of'] . ' clicks of one campaign carry it (one visitor, recorded'
                    . ' more than once): this is the one the sale was already on, or else the latest.' : '')
            );

            return ['click_id' => $found['click_id'], 'owners' => $found['owners']];
        }
        if ($names === [] && $unreadable === null) {
            return null;
        }
        // No click: until the upgrade has filled the lookup, that is not known yet.
        $pending = p202AdClickIdLookupPendingRefusal($db, $endpoint, 'no click was found');
        if ($pending !== null) {
            return $pending;
        }
        if ($unreadable !== null) {
            return $refused(404, 'SubID not found, and ' . $unreadable . ' is not a click id');
        }

        return $refused(404, 'SubID not found, and no click of the last 30 days carries the '
            . implode(', ', array_unique($names)) . ' sent');
    }

    /**
     * While the 1.9.80 upgrade has not run, the lookup by ad click id is
     * missing or not yet filled: the answer is a 503 naming the upgrade,
     * which a sender retries, rather than an answer about the click. Null
     * when the upgrade has run.
     *
     * @return array{refused: array{status: int, message: string, retry_after: int}}|null
     */
    function p202AdClickIdLookupPendingRefusal(mysqli $db, string $endpoint, string $what): ?array
    {
        $pending = \Prosper202\Database\SchemaVersion::pendingUpgrade($db, \Prosper202\Click\AdClickIdIndex::SINCE);
        if ($pending === null) {
            return null;
        }
        error_log($endpoint . ': a click cannot be found by its ad click id until the upgrade runs (' . $what
            . '); ' . $pending);

        return ['refused' => [
            'status' => 503,
            'message' => 'SubID not found, and this Prosper202 cannot find a click by its ad click id'
                . ' until its database upgrade has run. Retry later.',
            'retry_after' => 600,
        ]];
    }
}

if (!function_exists('p202PixelClickByAdClickId')) {
    /**
     * The click a pixel request means when neither a SubID nor a cookie
     * names one: p202FindClickByAdClickId()'s, as gpb.php finds it. A pixel
     * answers its visitor the same whatever the lookup found, so a refusal
     * does not end the request: it is logged (the inbound log's reason says
     * why the ad click id did not settle the click) and null is returned,
     * so the caller goes on to the same-IP fallback as it did before the
     * lookup was asked.
     *
     * @param array<array-key, mixed> $get
     * @return array{click_id: int, owners: list<int>|null}|null
     */
    function p202PixelClickByAdClickId(mysqli $db, array $get, string $endpoint): ?array
    {
        $found = p202FindClickByAdClickId($db, $get, $endpoint);
        if ($found === null || !isset($found['refused'])) {
            return $found;
        }
        error_log($endpoint . ': no click by the ad click id sent (' . $found['refused']['status'] . ')');
        if ($found['refused']['status'] !== 409) {
            // A 409 already gave the log its reason: which clicks carry the id, where that may be told.
            \Prosper202\InboundLog\RequestLog::current()?->clickFoundBy(
                'The SubID was not filled in, and the ad click id sent did not find the click: '
                . $found['refused']['message'] . '.'
            );
        }

        return null;
    }
}

if (!function_exists('p202LinkConversionIdentity')) {
    /**
     * Link the converting click to the signed customer id the conversion
     * request carries (cust + cust_sig, plan §6.2): the join that makes a
     * purchase on a phone and an earlier click on a laptop one journey.
     *
     * Runs after the conversion is recorded, in its own transaction, and
     * never fails the request: identity is an enrichment, and a sender that
     * got a 500 here would retry a conversion that was already stored. An
     * unsigned or wrongly signed id links nothing (ClickIdentity logs only
     * real failures). Returns the click's visitor key, or null.
     *
     * @param array<string, mixed> $get
     */
    function p202LinkConversionIdentity(mysqli $db, int $clickId, array $get): ?int
    {
        $identity = \Prosper202\Identity\ClickIdentity::customerOnly($get);
        if ($identity->isEmpty() || $clickId <= 0) {
            return null;
        }

        return $identity->attachToStoredClick(\Prosper202\Repository\LookupRepositoryFactory::connection($db), $clickId);
    }
}

if (!function_exists('p202ClickIdFromRequest')) {
    /**
     * Which click a pixel request names, from the places gpx.php and upx.php
     * look, in their order: the subid (or sid) parameter, the campaign's own
     * cookie (tracking202subid_a_<cid>), the general cookie.
     *
     * Each value is untrusted and must be an exact positive integer
     * (p202ParseClickId): "123.9" is not click 123. An empty value is absent
     * and the next place is tried, and so is a parameter that is blank or the
     * network's unfilled macro (UnfilledPlaceholder: [[subid]], {aff_sub}),
     * as gpb.php reads one. A value that is PRESENT and not a click id
     * is refused outright: the caller must not fall back to the IP lookup,
     * which behind a NAT would credit whichever click last came from that
     * address to a request whose own identity was garbage (the rule px.php
     * already applies, CLAUDE.md error pattern #5).
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $cookies
     * @return array{click_id: int|null, malformed: string|null, method: \Prosper202\Conversion\Ledger\MatchMethod|null, purlink: string|null}
     *         click_id null with malformed null: nothing named a click, the
     *         IP fallback may run. malformed set: the name of the value that
     *         was present and unreadable; record nothing. method is how the
     *         click was found (a parameter or a cookie), null when none was.
     *         purlink: a signed PurLink SubID parameter, not yet verified
     *         (p202PurLinkFromRequest()).
     */
    function p202ClickIdFromRequest(array $get, array $cookies, int $campaignId): array
    {
        $parameter = \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID;
        $cookie = \Prosper202\Conversion\Ledger\MatchMethod::COOKIE;
        $places = [
            ['subid', $get['subid'] ?? null, $parameter],
            ['sid', $get['sid'] ?? null, $parameter],
        ];
        if ($campaignId > 0) {
            $campaignCookie = 'tracking202subid_a_' . $campaignId;
            $places[] = [$campaignCookie, \Prosper202\Http\ClickCookie::value($cookies, $campaignCookie), $cookie];
        }
        $places[] = ['tracking202subid', \Prosper202\Http\ClickCookie::value($cookies, 'tracking202subid'), $cookie];

        foreach ($places as [$name, $value, $method]) {
            // A parameter the network left as its macro ([[subid]], {aff_sub}) names nothing, as an empty one.
            $missing = $method === $parameter
                ? \Prosper202\Conversion\UnfilledPlaceholder::isMissing($value)
                : $value === null || $value === '';
            if ($missing) {
                continue;
            }
            $value = is_string($value) ? $value : (is_int($value) ? $value : null);
            // A parameter may be a signed PurLink SubID; a cookie only ever holds a click id.
            $ref = $method === $parameter ? \Prosper202\Click\ClickRef::parse($value) : null;
            $clickId = $ref?->clickId ?? p202ParseClickId($value);
            if ($clickId === null) {
                return ['click_id' => null, 'malformed' => $name, 'method' => null, 'purlink' => null];
            }

            return ['click_id' => $clickId, 'malformed' => null, 'method' => $method, 'purlink' => $ref?->purLinkSubid];
        }

        return ['click_id' => null, 'malformed' => null, 'method' => null, 'purlink' => null];
    }
}

if (!function_exists('p202PurLinkFromRequest')) {
    /**
     * The verified claims and key of the signed PurLink SubID a pixel request
     * named (p202ClickIdFromRequest()'s purlink); null when it named none,
     * false (logged) when it does not verify.
     *
     * @throws \RuntimeException when it cannot be checked now (the key or the
     *         click could not be read): the caller answers 5xx, not "forged".
     *
     * @param array{purlink?: string|null} $requested
     * @return array{claims: array{click_id: int, landing_page_id: int, user_id: int, campaign_public_id: int}, key: string}|false|null
     */
    function p202PurLinkFromRequest(mysqli $db, array $requested, string $endpoint): array|false|null
    {
        $subid = $requested['purlink'] ?? null;
        if ($subid === null) {
            return null;
        }
        try {
            $verified = \Prosper202\Click\ClickRef::verify(new \Prosper202\Database\Connection($db), $subid);
        } catch (\Throwable $error) {
            throw new \RuntimeException($endpoint . ': signed PurLink verification unavailable: ' . $error->getMessage(), 0, $error);
        }
        if ($verified === null) {
            error_log($endpoint . ': refusing a signed PurLink SubID that does not match its click');
            return false;
        }

        return $verified;
    }
}

if (!function_exists('p202VisitorCookieClick')) {
    /**
     * The click a pixel credits when its request names none and the browser
     * sent the visitor cookie, before the same-IP fallback is tried: the
     * latest click in $account of that visitor in the last 30 days
     * (Prosper202\Click\LastClickOfVisitor), recorded as
     * MatchMethod::VISITOR_COOKIE. Null when nothing says whose pixel this
     * is, when the visitor may not be recognised (p202MayRecogniseVisitor(),
     * as for the cookie itself), or when the read fails, which is logged:
     * the pixel then goes on as one with no visitor cookie.
     *
     * @param array{user_id: int, campaign_allows: bool}|null $account as p202SameIpFallbackClick()'s
     * @param array<string, mixed> $get
     * @param array<string, mixed> $cookies
     * @param int|null $campaignId the campaign the pixel names: only its clicks are credited
     */
    function p202VisitorCookieClick(mysqli $db, ?array $account, array $get, array $cookies, ?int $campaignId): ?int
    {
        $visitorId = \Prosper202\Identity\RequestSignals::visitorCookie($cookies);
        if ($account === null || $visitorId === null) {
            return null;
        }
        p202ApplyOwnerPrivacy($account['user_id']);
        if (!p202MayRecogniseVisitor(p202WithConsentCookies($get), $account['campaign_allows'])) {
            return null;
        }
        try {
            return \Prosper202\Click\LastClickOfVisitor::find(
                new \Prosper202\Database\Connection($db),
                $visitorId,
                $account['user_id'],
                time() - \Prosper202\Click\LastClickOfVisitor::LOOKBACK,
                $campaignId
            );
        } catch (\Throwable $e) {
            error_log('p202 visitor cookie match: the visitor\'s clicks could not be read (' . $e->getMessage()
                . '); no click is matched by the visitor cookie');

            return null;
        }
    }
}

if (!function_exists('p202SameIpFallbackClick')) {
    /**
     * The click a pixel credits when its request names none: $account's
     * latest click, of $campaignId when the pixel names a campaign, from
     * the visitor's address in the last 30 days
     * (Prosper202\Conversion\SameIpFallback), recorded as
     * MatchMethod::SAME_IP. Null when nothing says whose pixel this is,
     * when the account has the fallback off, and when the visitor may not
     * be recognised (p202MayRecogniseVisitor(), the decision that withholds
     * the p202vid cookie: held back by the privacy setting, consent
     * withheld, the campaign's identity capture off), and when a visitor of
     * the account's from this address refused in those 30 days: the refusal
     * took their click cookie, so this pixel may be theirs
     * (LastClickFromAddress).
     *
     * Puts the account's privacy setting in force first: the address is
     * looked up as its clicks were stored.
     *
     * @param array{user_id: int, campaign_allows: bool}|null $account the
     *        pixel's (SameIpFallback::pixelAccount(), ::ofCampaign())
     * @param array<string, mixed> $get
     * @param int|null $campaignId the campaign the pixel names: only its clicks are credited
     * @return array{click_id: int, ppc_account_id: int, click_id_public: string, keyword_id: int}|null
     */
    function p202SameIpFallbackClick(mysqli $db, ?array $account, array $get, ?int $campaignId): ?array
    {
        if ($account === null) {
            return null;
        }
        p202ApplyOwnerPrivacy($account['user_id']);
        if (!p202MayRecogniseVisitor(p202WithConsentCookies($get), $account['campaign_allows'])) {
            return null;
        }
        $conn = new \Prosper202\Database\Connection($db);
        if (!\Prosper202\Conversion\SameIpFallback::enabledFor($conn, $account['user_id'])) {
            return null;
        }

        return \Prosper202\Click\LastClickFromAddress::find(
            $conn,
            p202StoredVisitorIp(),
            $account['user_id'],
            time() - \Prosper202\Conversion\SameIpFallback::LOOKBACK,
            p202AddressMasked(),
            $campaignId
        );
    }
}

if (!function_exists('p202CountRefusedSale')) {
    /**
     * A pixel whose request refuses tracking and names no click itself: its
     * sale is credited to no click, not to one a cookie names either, and is
     * added to the campaign's and day's count of such sales
     * (Prosper202\Conversion\RefusedSales). The inbound log's line says
     * whether it was. The caller has put the account's privacy setting in
     * force, as its consent cookies can be what refuses.
     *
     * @param array{user_id: int, campaign_allows: bool}|null $account the
     *        pixel's (SameIpFallback::pixelAccount(), ::ofCampaign())
     * @param int|null $campaignId the campaign the pixel names
     * @param array<string, mixed> $get
     * @param \Prosper202\Conversion\SentAmount|null $amount null for a pixel that takes none
     * @return array{0: int, 1: string}|null null when it was counted; else the status and why not
     */
    function p202CountRefusedSale(
        mysqli $db,
        string $endpoint,
        ?array $account,
        ?int $campaignId,
        array $get,
        ?\Prosper202\Conversion\SentAmount $amount,
        \Prosper202\Conversion\Ledger\ConversionSource $source
    ): ?array {
        $log = \Prosper202\InboundLog\RequestLog::current();
        $log?->withoutVisitor();
        $not = static function (string $outcome, int $status, string $reason) use ($log): array {
            $log?->refuse($outcome, $reason, $status);

            return [$status, $reason];
        };
        $refused = 'The visitor refused tracking and the request names no click, so the sale is credited to none';
        if ($account === null) {
            return $not('no_click', 404, $refused . ', and not counted: the pixel names no campaign (cid), so nothing says whose it is.');
        }
        $log?->account($account['user_id']);
        $unauthenticated = p202PostbackAuthRefusal($db, $account['user_id'], $endpoint);
        if ($unauthenticated !== null) {
            return $unauthenticated;
        }
        if ($amount?->refusal !== null) {
            return $not('invalid_amount', 422, $amount->refusal);
        }
        $campaign = $campaignId ?? \Prosper202\Conversion\RefusedSales::NO_CAMPAIGN;
        $now = time();
        try {
            $counts = new \Prosper202\Conversion\RefusedSales(new \Prosper202\Database\Connection($db));
            $sales = $counts->reported($account['user_id'], $campaign, $get, $amount?->value, p202ExtractTransactionId($get), $source, $now);
            foreach ($sales as $sale) {
                $counts->add($account['user_id'], $campaign, $sale['units'], $sale['currency'], $now);
            }
        } catch (\Prosper202\Conversion\Ledger\AmountOutOfRange $amountError) {
            return $not('amount_out_of_range', 422, $amountError->getMessage());
        } catch (\Prosper202\Goals\InvalidGoalDefinition $eventError) {
            return $not('event_invalid', 422, $eventError->getMessage());
        } catch (\Throwable $countError) {
            error_log($endpoint . ': the sale of a visitor who refused could not be counted: ' . $countError->getMessage());

            return $not('failed', 500, $refused . '. It could not be counted just now.');
        }
        if ($sales === []) {
            return $not('no_click', 404, $refused . ', and not counted: it is a refund, or an event that reaches no goal the campaign pays for by itself.');
        }
        $log?->converted('counted', null, null, $refused . '. It was added to the count of sales from visitors who refused.');

        return null;
    }
}

if (!function_exists('p202LegacyConversionGate')) {
    /**
     * Whether a hit on a legacy endpoint (px.php, pb.php, cb202.php) records a
     * conversion row. Returns null to record, or the reason not to.
     *
     * Without a transaction id a retry cannot be told apart from a repeat
     * purchase, so a click that is already a lead records nothing more — the
     * same one-conversion-per-click gate gpx.php applies (gpx.php:94). A
     * transaction id lifts the gate: a new id is a repeat purchase, and a
     * replayed one is de-duplicated by the writer.
     */
    function p202LegacyConversionGate(bool $clickLead, string $transactionId): ?string
    {
        if ($clickLead && trim($transactionId) === '') {
            return 'already_lead';
        }
        return null;
    }
}

if (!function_exists('p202TimeDifference')) {
    /**
     * The click-to-conversion gap in the wording the legacy endpoints store
     * in 202_conversion_logs.time_difference ("N days, H hours, M min and S
     * sec"); the V3 API stores the gap in seconds instead.
     */
    function p202TimeDifference(int $clickTime, int $convTime): string
    {
        return \Prosper202\Conversion\MysqlConversionRepository::legacyTimeDifference($clickTime, $convTime);
    }
}

if (!function_exists('p202PostbackClickSql')) {
    /**
     * The read gpb.php and upx.php make of the click a conversion names:
     * the latest visit's owner, campaign, payout and time, which the
     * conversion credits (LatestVisit), whether any visit is a lead, and the
     * click's c1-c4, keyword, Google and UTM values, tracker CPA and
     * referrer. One row, or none for an unknown click or one with no
     * tracking row. With no id named it takes the click id twice
     * (p202PreparedRow()).
     */
    function p202PostbackClickSql(?int $clickId = null): string
    {
        return 'SELECT
            2cid.click_id, 2c.user_id, 2c.aff_campaign_id, 2c.click_payout,
            ' . \Prosper202\Click\LatestVisit::anyVisitIsLead('2c') . ' AS click_lead, 2c.click_time,
            2c1.c1, 2c2.c2, 2c3.c3, 2c4.c4, 2kw.keyword, 2g.gclid,
            2us.utm_source, 2um.utm_medium, 2uca.utm_campaign, 2ut.utm_term, 2uco.utm_content,
            2trc.click_cpa, 2su.site_url_address
            FROM ' . \Prosper202\Click\LatestVisit::of((string) ($clickId ?? '?')) . ' AS 2c
            LEFT JOIN `202_clicks_tracking` AS 2cid USING (`click_id`)
            LEFT JOIN `202_clicks_advance` AS 2ca USING (`click_id`)
            ' . \Prosper202\Click\AdClickIdColumns::rowJoin('2g', '2c.click_id') . '
            LEFT JOIN `202_tracking_c1` AS 2c1 ON (2c1.`c1_id` = 2cid.`c1_id`)
            LEFT JOIN `202_tracking_c2` AS 2c2 ON (2c2.`c2_id` = 2cid.`c2_id`)
            LEFT JOIN `202_tracking_c3` AS 2c3 ON (2c3.`c3_id` = 2cid.`c3_id`)
            LEFT JOIN `202_tracking_c4` AS 2c4 ON (2c4.`c4_id` = 2cid.`c4_id`)
            LEFT JOIN `202_utm_source` AS 2us ON (2us.`utm_source_id` = 2g.`utm_source_id`)
            LEFT JOIN `202_utm_medium` AS 2um ON (2um.`utm_medium_id` = 2g.`utm_medium_id`)
            LEFT JOIN `202_utm_campaign` AS 2uca ON (2uca.`utm_campaign_id` = 2g.`utm_campaign_id`)
            LEFT JOIN `202_utm_term` AS 2ut ON (2ut.`utm_term_id` = 2g.`utm_term_id`)
            LEFT JOIN `202_utm_content` AS 2uco ON (2uco.`utm_content_id` = 2g.`utm_content_id`)
            LEFT JOIN `202_keywords` AS 2kw ON (2ca.`keyword_id` = 2kw.`keyword_id`)
            LEFT JOIN `202_cpa_trackers` AS 2cpa ON (2cpa.`click_id` = 2c.`click_id`)
            LEFT JOIN `202_trackers` AS 2trc
                ON (2cpa.`tracker_id_public` = 2trc.`tracker_id_public` AND 2trc.`user_id` = 2c.`user_id`)
            LEFT JOIN `202_clicks_site` AS 2cs ON (2c.click_id = 2cs.click_id)
            LEFT JOIN `202_site_urls` AS 2su ON (2cs.click_referer_site_url_id = 2su.site_url_id)
            WHERE 2cid.`click_id` = ' . ($clickId ?? '?') . '
            LIMIT 1';
    }
}

if (!function_exists('p202ClickSourceSql')) {
    /**
     * The click's traffic source and cost, whose pixels gpb.php and upx.php
     * fire with that cost as [[cpc]]: the first visit's (FirstVisit), the
     * source the visitor came from. $userId is the click's owner as its
     * latest visit names it (p202PostbackClickSql()), the account the
     * conversion is recorded for; with neither named it takes both, in that
     * order (p202PreparedRow()). A first visit of another account reads as
     * none, and a traffic source account of another account as no source
     * (a NULL ppc_account_id), whose pixels are not fired.
     */
    function p202ClickSourceSql(?int $clickId = null, ?int $userId = null): string
    {
        return 'SELECT pa.ppc_account_id, fv.click_cpc FROM '
            . \Prosper202\Click\FirstVisit::of((string) ($clickId ?? '?')) . ' AS fv'
            . ' LEFT JOIN 202_ppc_accounts AS pa ON (pa.ppc_account_id = fv.ppc_account_id AND pa.user_id = fv.user_id)'
            . ' WHERE fv.user_id = ' . ($userId ?? '?');
    }
}

if (!function_exists('p202PixelClickSql')) {
    /**
     * The read gpx.php makes of the click a pixel names: the latest visit's
     * owner, campaign and time (LatestVisit), whether any visit is a lead,
     * and its tracker's CPA. One row, or none for an unknown click. With no
     * id named it takes the click id (p202PreparedRow()).
     */
    function p202PixelClickSql(?int $clickId = null): string
    {
        return 'SELECT 2cpa.tracker_id_public, 2trc.click_cpa,
            2c.user_id, 2c.aff_campaign_id,
            ' . \Prosper202\Click\LatestVisit::anyVisitIsLead('2c') . ' AS click_lead, 2c.click_time
            FROM ' . \Prosper202\Click\LatestVisit::of((string) ($clickId ?? '?')) . ' AS 2c
            LEFT JOIN 202_cpa_trackers AS 2cpa ON (2cpa.click_id = 2c.click_id)
            LEFT JOIN 202_trackers AS 2trc
                ON (2trc.tracker_id_public = 2cpa.tracker_id_public AND 2trc.user_id = 2c.user_id)
            LIMIT 1';
    }
}

if (!function_exists('p202ClickVisitedCampaign')) {
    /**
     * Whether a visit of the click, among $userId's rows of it, was on
     * $campaignId, a campaign of that account: the check of a postback that
     * names its campaign (pb.php, with or without an event). A network posts
     * back for the offer the visitor bought, and a redirector re-click may
     * have sent the visitor on to another offer since; what it records still
     * credits the click's latest visit, at that visit's payout when the
     * postback names no amount. Known limit: which visit a conversion credits
     * is undecided (CLAUDE.md #26). A second request in the same second
     * rewrites its visit's campaign (MysqlClickRepository::writeVisitRows()),
     * so a postback naming the first request's campaign finds no visit on it
     * and is refused as campaign_mismatch.
     */
    function p202ClickVisitedCampaign(
        \Prosper202\Database\Connection $conn,
        int $clickId,
        int $userId,
        int $campaignId
    ): bool {
        $stmt = $conn->prepareRead(
            'SELECT 1 AS visited FROM 202_clicks AS v'
            . ' INNER JOIN 202_aff_campaigns AS ac'
            . ' ON (ac.aff_campaign_id = v.aff_campaign_id AND ac.user_id = v.user_id)'
            . ' WHERE v.click_id = ? AND v.user_id = ? AND v.aff_campaign_id = ? LIMIT 1'
        );
        $conn->bind($stmt, 'iii', [$clickId, $userId, $campaignId]);

        return $conn->fetchOne($stmt) !== null;
    }
}

if (!function_exists('p202RecordLegacyConversion')) {
    /**
     * Record a conversion for one of the legacy endpoints — the per-campaign
     * pixel (px.php), the per-campaign postback (pb.php) and the ClickBank
     * INS receiver (cb202.php).
     *
     * Until now these three only flagged the click (click_lead, cpa, payout)
     * and wrote no 202_conversion_logs row, so a payout they produced could
     * not be listed, broken down, attributed or reversed. They now go through
     * the same writer as gpx/gpb/upx and the V3 API: the click is locked, the
     * row and the click flag commit together, and a transaction id
     * de-duplicates a replay.
     *
     * The click is loaded here, once, with everything the writer needs, and
     * the two ownership checks a caller may ask for are applied before any
     * write: `user_id` (px: the click must belong to the campaign's owner)
     * and `campaign_id` (pb: some visit of the click, a redirector re-click
     * being another, must be on the campaign the postback names, and the
     * campaign the click's account's). Both were implicit or absent before.
     *
     * @param array{
     *     user_id?: int, campaign_id?: int, transaction_id?: string,
     *     use_pixel_payout?: bool, payout?: string, ip?: string, user_agent?: string,
     *     source?: string, reversal?: bool, reversal_ref?: string, reverses_carried_value?: bool, cap_at_sale?: bool,
     *     reverses_partially?: bool, reversal_replacement_fingerprint?: string|null,
     *     event_name?: string|null,
     *     conv_time?: int,
     *     notify_traffic_source?: bool,
     *     items?: list<array<string, mixed>>,
     *     consent_withheld?: bool,
     *     accept?: \Closure(list<mixed>): ?int,
     *     confirmed_by?: \Prosper202\Conversion\Ledger\ConfirmedBy
     * } $opts source is the ledger source the row is recorded under
     *     (legacy_pixel for px and pb, clickbank for cb202); event_name is
     *     a campaign-without-goals hit's `event=`, kept on the row; conv_time
     *     dates the row (a Unix time; now when it is left out);
     *     notify_traffic_source queues the click's traffic-source server
     *     postbacks with the row, as gpb.php does (pb.php, px.php and the
     *     payment notifications ask for it). A reversal never announces
     *     anything. items are the
     *     product lines of a request that carried them (p202ExtractItems()).
     *     accept is p202RecordConversion()'s, asked once every check here
     *     has passed (pb.php: p202AcceptPostback()).
     *     consent_withheld: the request withheld consent
     *     (!RequestSignals::consentGiven()); no destination is sent it.
     *     confirmed_by: what the request proved, kept on the row (BotHold).
     *     $matchedBy is how the endpoint found the click (match_method).
     * @return array{recorded: bool, duplicate: bool, conv_id: int, reason: string, receipt?: array{int, int}}
     *         reason is '' when recorded; otherwise one of unknown_click,
     *         foreign_click, campaign_mismatch, already_lead, duplicate, or
     *         queued: accepted, and receipt is its account and id.
     */
    function p202RecordLegacyConversion(
        mysqli $db,
        int $clickId,
        int $pixelType,
        \Prosper202\Conversion\Ledger\MatchMethod $matchedBy,
        array $opts = []
    ): array {
        if ($clickId <= 0) {
            throw new \InvalidArgumentException('p202RecordLegacyConversion: click_id must be a positive integer');
        }

        // The checked wrapper: prepare, bind, execute and get_result are each
        // verified inside Connection (CLAUDE.md #1), and a failure throws
        // rather than reading as "no such click". The conversion credits the
        // click's latest visit, whose campaign the pb check compares.
        $conn = new \Prosper202\Database\Connection($db);
        $stmt = $conn->prepareRead(
            'SELECT c.user_id, c.aff_campaign_id, ' . \Prosper202\Click\LatestVisit::anyVisitIsLead('c') . ' AS click_lead,
                c.click_time, c.click_payout, t.click_cpa
             FROM ' . \Prosper202\Click\LatestVisit::of('?') . ' AS c
             LEFT JOIN 202_cpa_trackers AS cp ON cp.click_id = c.click_id
             LEFT JOIN 202_trackers AS t ON t.tracker_id_public = cp.tracker_id_public AND t.user_id = c.user_id
             LIMIT 1'
        );
        $conn->bind($stmt, 'i', [$clickId]);
        $click = $conn->fetchOne($stmt);

        $none = ['recorded' => false, 'duplicate' => false, 'conv_id' => 0];
        $inbound = \Prosper202\InboundLog\RequestLog::current();
        $inbound?->click($clickId);
        if (!is_array($click)) {
            $inbound?->legacyResult('unknown_click');
            return $none + ['reason' => 'unknown_click'];
        }
        if (isset($opts['user_id']) && (int) $click['user_id'] !== (int) $opts['user_id']) {
            $inbound?->legacyResult('foreign_click');
            return $none + ['reason' => 'foreign_click'];
        }
        // A signed PurLink SubID proves its offer: the writer routes the click
        // there and records together, even after another offer converted it.
        $purLinkSubid = isset($opts['purlink_subid'], $opts['purlink_key'])
            ? [(string) $opts['purlink_subid'], (string) $opts['purlink_key']] : null;
        if (
            $purLinkSubid === null && isset($opts['campaign_id'])
            && !p202ClickVisitedCampaign($conn, $clickId, (int) $click['user_id'], (int) $opts['campaign_id'])
        ) {
            $inbound?->legacyResult('campaign_mismatch');
            return $none + ['reason' => 'campaign_mismatch'];
        }

        // Fast path only: the same rule is enforced again by the writer under
        // its click lock (once_per_click below), which is what makes two
        // concurrent id-less requests record one conversion, not two. A
        // request that refuses consent goes on to the writer, which stores
        // the click's refusal under that lock before the same rule turns it
        // away: a refusal is never skipped because the click is a lead.
        $transactionId = trim((string) ($opts['transaction_id'] ?? ''));
        $refusing = ($opts['consent_withheld'] ?? false) !== false;
        // So does one that confirms the sale: the writer notes it on the click's conversion.
        $confirming = ($opts['confirmed_by'] ?? \Prosper202\Conversion\Ledger\ConfirmedBy::NOT_RECORDED)->authenticated();
        $blocked = !empty($opts['reversal']) || $refusing || $confirming
            ? null
            : p202LegacyConversionGate((int) $click['click_lead'] === 1, $transactionId);
        if ($blocked !== null) {
            $inbound?->legacyResult($blocked);
            return $none + ['reason' => $blocked];
        }

        $usePixelPayout = (bool) ($opts['use_pixel_payout'] ?? false);
        $payout = $usePixelPayout ? (string) ($opts['payout'] ?? '0') : (string) $click['click_payout'];
        $convTime = $opts['conv_time'] ?? time();
        if (!is_int($convTime) || $convTime <= 0) {
            throw new \InvalidArgumentException('p202RecordLegacyConversion: conv_time must be a positive Unix time');
        }
        $result = p202RecordConversion(
            $db,
            [
                'click_id'        => $clickId,
                'user_id'         => (int) $click['user_id'],
                'conv_time'       => $convTime,
                'ip'              => (string) ($opts['ip'] ?? ''),
                'pixel_type'      => $pixelType,
                'user_agent'      => (string) ($opts['user_agent'] ?? ''),
                'click_payout'    => $payout,
                'once_per_click'  => $transactionId === '' && empty($opts['reversal']),
                // A refusing or confirming request passed the fast-path gate above; the writer applies it under the lock.
                'once_per_click_strict' => ($refusing || $confirming) && $transactionId === '' && empty($opts['reversal']),
                'source'          => (string) ($opts['source'] ?? \Prosper202\Conversion\Ledger\ConversionSource::LEGACY_PIXEL->value),
                'reversal'        => !empty($opts['reversal']),
                'reversal_ref'    => (string) ($opts['reversal_ref'] ?? ''),
                'reversal_replacement_fingerprint' => $opts['reversal_replacement_fingerprint'] ?? null,
                'expected_reversal_target' => $opts['expected_reversal_target'] ?? null,
                'reverses_carried_value' => !empty($opts['reverses_carried_value']),
                'cap_at_sale'     => !empty($opts['cap_at_sale']),
                'reverses_partially' => !empty($opts['reverses_partially']),
                'event_name'      => (string) ($opts['event_name'] ?? ''),
                'notify_traffic_source' => !empty($opts['notify_traffic_source']),
                'provider_receipt' => $opts['provider_receipt'] ?? null,
                'shopify_order_refunded' => ($opts['shopify_order_refunded'] ?? false) === true,
                'currency'        => (string) ($opts['currency'] ?? ''),
                // Absent: a request that cannot carry p202_consent (a payment notification).
                'consent_withheld' => $opts['consent_withheld'] ?? false,
                'confirmed_by' => $opts['confirmed_by'] ?? \Prosper202\Conversion\Ledger\ConfirmedBy::NOT_RECORDED,
            ],
            $matchedBy,
            (string) ($click['click_cpa'] ?? ''),
            $usePixelPayout,
            $usePixelPayout ? $payout : '',
            $transactionId,
            [],
            is_array($opts['items'] ?? null) ? array_values($opts['items']) : [],
            $purLinkSubid[0] ?? null,
            $purLinkSubid[1] ?? null,
            $opts['accept'] ?? null,
        );
        if (isset($result['receipt_id'])) {
            return $none + ['reason' => 'queued', 'receipt' => [(int) $click['user_id'], $result['receipt_id']]];
        }

        // conv_id 0 with duplicate = the writer's under-lock gate: another
        // id-less request converted this click first. conv_id 0 without it =
        // the click vanished between the lookup and the lock.
        $recorded = $result['conv_id'] > 0 && !$result['duplicate'];

        if ($recorded) {
            $reason = '';
        } elseif ($result['duplicate']) {
            $reason = $result['conv_id'] > 0 ? 'duplicate' : 'already_lead';
        } else {
            $reason = 'unknown_click';
        }

        return [
            'recorded'  => $recorded,
            'duplicate' => $result['duplicate'],
            'conv_id'   => $result['conv_id'],
            'reason'    => $reason,
            'payout'    => $result['payout'],
        ];
    }
}

if (!function_exists('p202RecordWebEvent')) {
    /**
     * A pixel or postback that carries `event=` (plan §2.2): the event is
     * stored on the click and evaluated by the click's goals through
     * GoalEngine::ingest(), which records whatever the goals reach through
     * the conversion ledger and tells the traffic source about each payable
     * goal the campaign notifies for.
     *
     * Returns null when the request carries no event — the endpoint then
     * does exactly what it did before events existed. Otherwise one of:
     *
     *   status no_goals   the click's campaign evaluates no goals: the
     *                     endpoint records its plain conversion as it always
     *                     has, with `event_name` (the event's name when it is
     *                     a valid one, else null) kept on the row. Goals are
     *                     opt-in per campaign, so an existing postback that
     *                     happens to carry `event=` changes nothing.
     *   status recorded   the event was stored (or was a duplicate): `result`
     *                     is the engine's answer, `markup` the browser pixels
     *                     to echo on a browser path.
     *   status invalid    the event was malformed (`errors` by parameter);
     *                     nothing was written. HTTP 422.
     *   status refused    the engine refused it (`code` 409 for an event id
     *                     reused with other content, 422 for a subject at its
     *                     event cap or an event that is also a reversal).
     *   status not_found  no such click, or not the click the endpoint's
     *                     scope allows (`reason`). HTTP 404.
     *
     * A database failure propagates: the caller answers 500 so a sender that
     * retries failures retries, and the event id makes the retry safe.
     *
     * @param array<string, mixed> $get the request's query
     * @param \Prosper202\Conversion\Ledger\MatchMethod $matchedBy how the
     *        endpoint found the click, which the event and the ledger rows it
     *        reaches carry (GoalEngine::ingest())
     * @param array{user_id?: int, campaign_id?: int, expected_campaign_id?: int, browser?: bool, trusted?: bool, at?: int,
     *     confirmed_by?: \Prosper202\Conversion\Ledger\ConfirmedBy} $opts
     *        user_id: the click must belong to that owner (px scope);
     *        campaign_id: some visit of it must be on that campaign (pb
     *        scope, p202ClickVisitedCampaign()). browser: a browser renders the
     *        response, so image, iframe and script pixels are returned for
     *        it to load. trusted: whether `amount` may set a paid value, as it
     *        does for this endpoint's plain conversions (default true).
     *        at: when the request arrived (a Unix time; now when it is left
     *        out), which dates the event and what its goals record: an event
     *        recorded later from the inbound log counts when it happened.
     *        confirmed_by: what the request proved, kept on the event and
     *        the rows its goals write (BotHold).
     * @return array<string, mixed>|null
     */
    function p202RecordWebEvent(
        mysqli $db,
        int $clickId,
        array $get,
        \Prosper202\Conversion\Ledger\MatchMethod $matchedBy,
        array $opts = []
    ): ?array {
        if (!\Prosper202\Goals\WebEvents::requested($get)) {
            return null;
        }
        $conn = new \Prosper202\Database\Connection($db);
        $events = new \Prosper202\Goals\WebEvents($conn);
        $click = $events->click($clickId);
        if ($click === null) {
            return ['status' => 'not_found', 'reason' => 'unknown_click'];
        }
        if (isset($opts['user_id']) && $click['user_id'] !== (int) $opts['user_id']) {
            return ['status' => 'not_found', 'reason' => 'foreign_click'];
        }
        if (
            isset($opts['campaign_id'])
            && !p202ClickVisitedCampaign($conn, $clickId, $click['user_id'], (int) $opts['campaign_id'])
        ) {
            return ['status' => 'not_found', 'reason' => 'campaign_mismatch'];
        }
        // The goals and the conversion are the latest visit's campaign's.
        $now = $opts['at'] ?? time();
        if (!is_int($now) || $now <= 0) {
            throw new \InvalidArgumentException('p202RecordWebEvent: at must be a positive Unix time');
        }
        if (!$events->campaignEvaluatesEvent($click['user_id'], $click['campaign_id'], $now, $get)) {
            return ['status' => 'no_goals', 'event_name' => \Prosper202\Goals\WebEvents::nameFrom($get)];
        }
        if (p202ExtractReversal($get)['reversal']) {
            return ['status' => 'refused', 'code' => 422, 'message' => 'An event cannot also be a reversal: send status=reversed '
                . 'with the transaction id of the conversion it reverses, and no event.'];
        }

        try {
            $event = \Prosper202\Goals\WebEvents::fromQuery($get, p202ExtractTransactionId($get), $now, (bool) ($opts['trusted'] ?? true))
                ->confirmedBy($opts['confirmed_by'] ?? \Prosper202\Conversion\Ledger\ConfirmedBy::NOT_RECORDED);
        } catch (\Prosper202\Goals\InvalidGoalDefinition $e) {
            return ['status' => 'invalid', 'errors' => $e->errors(), 'message' => $e->getMessage()];
        }

        $notifier = new \Prosper202\Goals\TrafficSourceNotifier(
            $conn,
            (bool) ($opts['browser'] ?? false),
            static fn (int $click): bool => p202ConversionMayTrack($db, $click, $get),
            !\Prosper202\Identity\RequestSignals::consentGiven($get)
        );
        $engine = new \Prosper202\Goals\GoalEngine($conn, null, null, null, $notifier);
        try {
            $subject = $engine->clickSubject($click['user_id'], $clickId);
            $result = $engine->ingest(
                $click['user_id'],
                $subject,
                [$event],
                $matchedBy,
                expectedCampaignId: $opts['expected_campaign_id'] ?? null,
            );
        } catch (\Prosper202\Goals\GoalEngineException $e) {
            if ($e->reason === \Prosper202\Goals\GoalEngineException::EVENT_CONFLICT) {
                return ['status' => 'refused', 'code' => 409, 'message' => $e->getMessage()];
            }
            if ($e->reason === \Prosper202\Goals\GoalEngineException::EVENT_CAP) {
                return ['status' => 'refused', 'code' => 422, 'message' => $e->getMessage()];
            }
            if ($e->reason === \Prosper202\Goals\GoalEngineException::NOT_FOUND) {
                return ['status' => 'not_found', 'reason' => 'unknown_click'];
            }
            throw $e;
        }
        if ($events->takenEventLeftNoOutcome($click['user_id'], $subject, $now, $event, $result)) {
            return ['status' => 'no_goals', 'event_name' => \Prosper202\Goals\WebEvents::nameFrom($get)];
        }
        if ($result['accepted'] !== []) {
            p202LinkConversionIdentity($db, $clickId, $get);
        }

        return ['status' => 'recorded', 'event_id' => $event->eventId, 'result' => $result, 'markup' => $notifier->markup()];
    }
}

if (!function_exists('p202VerifyPurLinkSubid')) {
    /**
     * A signed PurLink SubID (`click-offer-mac`) checked against its click.
     * Null when the value does not have that shape. Answers and exits with
     * 503 when the installation key is unavailable, 404 when it is forged.
     *
     * @return array{claims: array{click_id: int, landing_page_id: int, user_id: int, campaign_public_id: int}, key: string}|null
     */
    function p202VerifyPurLinkSubid(mysqli $db, mixed $raw, string $endpoint): ?array
    {
        $ref = \Prosper202\Click\ClickRef::parse($raw);
        if ($ref === null || $ref->purLinkSubid === null) {
            return null;
        }
        try {
            $verified = \Prosper202\Click\ClickRef::verify(new \Prosper202\Database\Connection($db), $ref->purLinkSubid);
        } catch (\Throwable $error) {
            error_log($endpoint . ': signed PurLink verification unavailable: ' . $error->getMessage());
            p202RespondJsonError(503, 'Service unavailable');
        }
        if ($verified === null) {
            p202RespondJsonError(404, 'SubID not found');
        }

        return $verified;
    }
}

if (!function_exists('p202RecordPurLinkWebEvent')) {
    /**
     * A signed PurLink goal event: resolve its offer and write its isolated
     * subject, event and outcomes in the same click transaction. A campaign
     * without goals rolls that route back so the normal signed conversion
     * writer can record its plain conversion atomically instead.
     *
     * @param array<string, mixed> $get
     * @return array<string, mixed>|null
     */
    function p202RecordPurLinkWebEvent(
        mysqli $db,
        string $subid,
        string $key,
        array $get,
        \Prosper202\Conversion\Ledger\ConfirmedBy $confirmedBy = \Prosper202\Conversion\Ledger\ConfirmedBy::NOT_RECORDED,
    ): ?array
    {
        if (!\Prosper202\Goals\WebEvents::requested($get)) {
            return null;
        }
        $now = time();
        $conn = new \Prosper202\Database\Connection($db);
        $claims = (new \Prosper202\Click\PurLinkExit($conn))->claims($subid, $key);
        if ($claims === null) {
            return ['status' => 'not_found', 'reason' => 'unknown_click'];
        }
        $events = new \Prosper202\Goals\WebEvents($conn);
        $notifier = new \Prosper202\Goals\TrafficSourceNotifier($conn, false, null, !\Prosper202\Identity\RequestSignals::consentGiven($get));
        $engine = new \Prosper202\Goals\GoalEngine($conn, null, null, null, $notifier);
        $event = null;
        $leftNoOutcome = false;
        try {
            $done = (new \Prosper202\Click\PurLinkExit($conn))->convert(
                $subid,
                $key,
                function (int $user, int $click, int $campaign, string $payout) use ($conn, $events, $engine, $claims, $get, $now, $confirmedBy, &$event, &$leftNoOutcome): array {
                    if (!$events->campaignEvaluatesEvent($user, $campaign, $now, $get)) {
                        throw new \Prosper202\Goals\PurLinkNoGoals();
                    }
                    if (p202ExtractReversal($get)['reversal']) {
                        throw new \Prosper202\Goals\PurLinkEventReversal();
                    }
                    $event = \Prosper202\Goals\WebEvents::fromQuery($get, p202ExtractTransactionId($get), $now, true)->confirmedBy($confirmedBy);
                    $subject = (new \Prosper202\Goals\PurLinkGoalSubjects($conn))->forRouteInTransaction(
                        $user, $click, $claims['landing_page_id'], $campaign
                    );
                    if ($subject === null) {
                        throw new \Prosper202\Goals\GoalEngineException('PurLink subject not found', \Prosper202\Goals\GoalEngineException::NOT_FOUND);
                    }
                    $done = $engine->ingestPurLinkInTransaction($user, $subject, [$event], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
                    $leftNoOutcome = $events->takenEventLeftNoOutcome($user, $subject, $now, $event, $done['result']);

                    return $done;
                }
            );
        } catch (\Prosper202\Goals\PurLinkNoGoals) {
            return ['status' => 'no_goals', 'event_name' => \Prosper202\Goals\WebEvents::nameFrom($get)];
        } catch (\Prosper202\Goals\PurLinkEventReversal) {
            return ['status' => 'refused', 'code' => 422, 'message' => 'An event cannot also be a reversal: send status=reversed with the transaction id of the conversion it reverses, and no event.'];
        } catch (\Prosper202\Goals\InvalidGoalDefinition $error) {
            return ['status' => 'invalid', 'errors' => $error->errors(), 'message' => $error->getMessage()];
        } catch (\Prosper202\Goals\GoalEngineException $error) {
            if ($error->reason === \Prosper202\Goals\GoalEngineException::EVENT_CONFLICT) {
                return ['status' => 'refused', 'code' => 409, 'message' => $error->getMessage()];
            }
            if ($error->reason === \Prosper202\Goals\GoalEngineException::EVENT_CAP) {
                return ['status' => 'refused', 'code' => 422, 'message' => $error->getMessage()];
            }
            if ($error->reason === \Prosper202\Goals\GoalEngineException::NOT_FOUND) {
                return ['status' => 'not_found', 'reason' => 'unknown_click'];
            }
            throw $error;
        }
        if ($done === null || $event === null) {
            return ['status' => 'not_found', 'reason' => 'unknown_click'];
        }
        $result = $engine->finishPurLinkIngest($claims['user_id'], $done);
        if ($leftNoOutcome) {
            // The goal event is kept (its progress counts); the plain conversion is written by the caller.
            return ['status' => 'no_goals', 'event_name' => \Prosper202\Goals\WebEvents::nameFrom($get)];
        }
        if ($result['accepted'] !== []) {
            p202LinkConversionIdentity($db, $claims['click_id'], $get);
        }
        return ['status' => 'recorded', 'event_id' => $event->eventId, 'result' => $result, 'markup' => $notifier->markup()];
    }
}

if (!function_exists('p202RespondWebEvent')) {
    /**
     * Answer a server-to-server event hit (gpb, pb, upx) and stop: 200 with
     * what happened, or the refusal's status with its reason. A browser path
     * that returned an image before it knew (gpx, px) logs instead.
     *
     * @param array<string, mixed> $outcome p202RecordWebEvent()'s answer
     */
    function p202RespondWebEvent(array $outcome, string $endpoint, bool $echoMarkup = false): void
    {
        switch ($outcome['status']) {
            case 'invalid':
                \Prosper202\InboundLog\RequestLog::current()?->refuse('invalid_event', (string) $outcome['message'], 422);
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode(['error' => true, 'code' => 422, 'msg' => (string) $outcome['message'], 'field_errors' => $outcome['errors']]);
                die();
            case 'refused':
                p202RespondJsonError((int) $outcome['code'], (string) $outcome['message']);
                return;
            case 'not_found':
                p202RespondJsonError(404, 'Unknown subid' . ($outcome['reason'] === 'campaign_mismatch' ? ' for this campaign' : ''));
                return;
            case 'recorded':
                $result = $outcome['result'];
                \Prosper202\InboundLog\RequestLog::current()?->converted(
                    $result['accepted'] !== [] ? 'event_recorded' : 'duplicate',
                    null,
                    null,
                    $result['accepted'] !== [] ? 'The event was recorded.' : 'The event was on file already.'
                );
                if ($echoMarkup && $outcome['markup'] !== '') {
                    echo $outcome['markup'];
                    die();
                }
                header('Content-Type: application/json');
                echo json_encode([
                    'error' => false,
                    'code' => 200,
                    'msg' => $result['accepted'] !== [] ? 'Event recorded' : 'Event already recorded',
                    'event_id' => $outcome['event_id'],
                    'duplicate' => $result['accepted'] === [],
                    'outcomes' => array_map(static fn (array $o): array => [
                        'goal_id' => $o['goal_id'], 'n' => $o['n'], 'payable' => $o['payable'], 'amount' => $o['amount'], 'conversion_id' => $o['conversion_id'],
                    ], $result['outcomes']),
                    'notifications' => $result['notifications'],
                ]);
                die();
        }
        error_log($endpoint . ': unexpected web event status ' . (string) $outcome['status']);
    }
}
