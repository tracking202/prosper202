<?php

declare(strict_types=1);

namespace Prosper202\Identity;

use Prosper202\Click\LatestVisit;
use Prosper202\Consent\ConsentState;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;

/**
 * What one tracking request says about who is clicking, captured before the
 * redirect and linked into the identity graph after the click is stored.
 *
 * Capture (fromRequest) is pure apart from minting a browser id: it reads
 * the tracking domain's p202vid cookie (minting one when the browser has
 * none), the landing page's p202lpid, and the raw customer-id parameters,
 * whose signature can only be checked against the account's linking key and
 * so is checked at attach time. With consent withheld — `p202_consent=0`, or
 * a campaign whose identity capture is off — it captures nothing and sets no
 * cookie.
 *
 * Attach (attach / attachCustomer) runs in its own transaction, after the
 * click's transaction has committed. Identity is an enrichment: a failure to
 * link must never cost the click or the conversion it rides on, so it is
 * retried on a lock error or a concurrent link's race to create the same
 * signal (IdentityRaceException), and otherwise logged with the click id,
 * and the click stays a one-touch journey.
 */
final class ClickIdentity
{
    public const CUSTOMER_KEYS = ['cust', 'customer_ref', 'cust_type', 'customer_ref_type', 'cust_sig'];
    /** A race or a deadlock costs one attempt, and many new visitors at once cost several. */
    private const ATTEMPTS = 6;
    /** The clicks' locks also hold back new clicks beside them, so a batch is short. */
    private const ATTACH_BATCH = 50;

    /**
     * @param list<IdentitySignal> $signals
     * @param array<string, string> $customerParams
     */
    private function __construct(
        public readonly array $signals,
        public readonly array $customerParams,
        #[\SensitiveParameter] public readonly ?string $cookieValue,
        /** The request refused consent (p202_consent=0) or its campaign's capture is off. */
        public readonly bool $withheld = false,
        /**
         * The visitor refused (p202_consent other than 1), whatever the
         * campaign says: what ConsentRefusal stores. A campaign's capture
         * switched off withholds the visitor's data, not the conversion.
         */
        public readonly bool $refused = false,
        private readonly int $cookieDays = VisitorCookieLifetime::DEFAULT_DAYS,
        /** What the request adds to its click's ConsentState: granted, pending, or null for nothing. */
        public readonly ?string $consentState = null,
        /** The p202vid the browser holds and is to lose: its visitor refused, now or before. */
        #[\SensitiveParameter] private readonly ?string $lostCookie = null,
    ) {
    }

    public static function none(): self
    {
        return new self([], [], null);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $cookies
     * @param bool $mayMint Whether a browser without the cookie gets one. A
     *        landing page's script request to a tracker on another site is
     *        a cross-site subresource: the browser neither sends a Lax
     *        cookie on it nor, usually, keeps one set from it, so minting
     *        there would add a fresh one-click "visitor" on every pageview.
     *        Those requests link by the page's own p202lpid instead.
     * @param bool $askFirst The privacy setting holds this visitor back: only
     *        a yes (p202_consent=1) links anything. With no answer the
     *        request is withheld but not refused.
     * @param string|null $held The p202vid the browser sent, whether or not
     *        it may be read as a signal: a refusal takes it back.
     */
    public static function fromRequest(
        array $get,
        array $cookies,
        bool $campaignAllows,
        bool $mayMint = true,
        bool $askFirst = false,
        int $cookieDays = VisitorCookieLifetime::DEFAULT_DAYS,
        #[\SensitiveParameter] ?string $held = null
    ): self {
        $refused = !RequestSignals::consentGiven($get);
        $saidYes = !$refused && RequestSignals::consentSaidYes($get);
        $state = match (true) {
            $refused => null, // ConsentRefusal's to keep
            $saidYes => ConsentState::GRANTED,
            $askFirst => ConsentState::PENDING,
            default => null,
        };
        if ($refused || !$campaignAllows || ($askFirst && !$saidYes)) {
            return new self([], [], null, true, $refused, consentState: $state, lostCookie: $refused ? $held : null);
        }
        $vid = RequestSignals::visitorCookie($cookies) ?? ($mayMint ? RequestSignals::mintVisitorId() : null);
        $signals = $vid !== null ? [new IdentitySignal(SignalType::VISITOR_COOKIE, $vid)] : [];
        $lpid = RequestSignals::landingPageId($get);
        if ($lpid !== null) {
            $signals[] = new IdentitySignal(SignalType::LANDING_PAGE, $lpid);
        }

        return new self($signals, self::customerParams($get), $vid, cookieDays: $cookieDays, consentState: $state);
    }

    /**
     * Only the customer id a conversion request carries: a postback or pixel
     * has no browser of ours behind it, so it contributes no cookie.
     *
     * @param array<string, mixed> $get
     */
    public static function customerOnly(array $get): self
    {
        if (!RequestSignals::consentGiven($get)) {
            return self::none();
        }

        return new self([], self::customerParams($get), null);
    }

    /**
     * A customer id from a caller that has already proved it is the
     * operator — an authenticated API request — so it needs no signature.
     */
    public static function trustedCustomer(string $id, ?string $type = null): self
    {
        $canonical = CustomerId::canonical($id, $type);
        if ($canonical === null) {
            return self::none();
        }

        return new self([new IdentitySignal(SignalType::CUSTOMER, $canonical)], [], null);
    }

    /** Whether the request brought a browser signal: the visitor cookie or the landing page id. */
    public function bringsBrowserSignal(): bool
    {
        foreach ($this->signals as $signal) {
            if ($signal->type === SignalType::VISITOR_COOKIE || $signal->type === SignalType::LANDING_PAGE) {
                return true;
            }
        }

        return false;
    }

    /**
     * A later request of a click that is already stored (a landing page's,
     * for the click its tracking template made, whose visit is the one at
     * $visitTime) and that withheld consent takes back the browser marks the
     * click's earlier requests left (IdentityGraph::withdrawBrowserSignals()),
     * and, when the visitor refused, holds that for the click
     * (ConsentRefusal). The caller has shown the click is the account's.
     *
     * Unlike attach(), a failure is the caller's: a link that is not made
     * identifies no one, but a refusal not stored would send the address of
     * a visitor who refused (CLAUDE.md #11). The refusal is stored first
     * and on its own, so it stands when the marks, held by another request,
     * cannot be taken back. Each is tried again on a lock error, then
     * thrown.
     */
    public function withdrawIfWithheld(Connection $conn, int $userId, int $clickId, int $visitTime): void
    {
        if (!$this->withheld || $userId <= 0 || $clickId <= 0) {
            return;
        }
        $ledger = new MysqlConversionLedger($conn);
        if ($this->refused) {
            self::writeOwnedClickAgain(
                $ledger,
                $clickId,
                $userId,
                static fn () => ConsentRefusal::record($conn, $clickId, $visitTime)
            );
        }
        self::writeOwnedClickAgain(
            $ledger,
            $clickId,
            $userId,
            static fn () => IdentityGraph::withdrawBrowserSignals($conn, $clickId)
        );
        $this->withdrawVisitor($conn, $userId, $clickId, $visitTime);
    }

    /** @param \Closure(): void $write A refusal or withdrawal written independently under the click lock. */
    private static function writeOwnedClickAgain(MysqlConversionLedger $ledger, int $clickId, int $userId, \Closure $write): void
    {
        for ($attempt = 1; true; $attempt++) {
            try {
                $ledger->clickTransaction($clickId, $userId, static function (?array $click) use ($write): void {
                    if ($click !== null) {
                        $write();
                    }
                });

                return;
            } catch (\Throwable $e) {
                if ($attempt < self::ATTEMPTS && Connection::isRetryableLockError($e)) {
                    continue;
                }
                throw $e;
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->signals === [] && !isset($this->customerParams['cust_sig']);
    }

    /**
     * Send (or refresh — the lifetime slides with each visit) the visitor
     * cookie. Must run before the response's headers are sent.
     *
     * @param array<string, mixed> $server
     */
    public function sendCookie(array $server): void
    {
        if ($this->cookieValue !== null) {
            RequestSignals::setVisitorCookie(
                $this->cookieValue,
                RequestSignals::requestIsHttps($server),
                $this->cookieDays
            );
        } elseif ($this->lostCookie !== null) {
            RequestSignals::expireVisitorCookie(RequestSignals::requestIsHttps($server));
        }
    }

    /**
     * This request with the browser's p202vid taken back and nothing linked:
     * its visitor withdrew earlier (VisitorWithdrawal), and has not said yes since.
     */
    public function withoutWithdrawnVisitor(#[\SensitiveParameter] string $held): self
    {
        $signals = array_values(array_filter(
            $this->signals,
            static fn (IdentitySignal $signal): bool => $signal->type !== SignalType::VISITOR_COOKIE
        ));

        return new self($signals, $this->customerParams, null, $this->withheld, $this->refused, $this->cookieDays,
            $this->consentState, $held);
    }

    /**
     * After the click is stored: a refusal takes the click out of the
     * account's identity graph and, when the browser sent its own p202vid,
     * the visitor's earlier rows (VisitorWithdrawal). The refusal itself is
     * already kept with the click, so a failure is logged; the hourly cron
     * finishes the click, and a visitor whose cookie is marked.
     */
    public function withdrawVisitor(Connection $conn, int $userId, int $clickId, int $at): void
    {
        if (!$this->refused || $userId <= 0 || $clickId <= 0) {
            return;
        }
        try {
            (new VisitorWithdrawal($conn))->ofClick($userId, $clickId, $this->lostCookie, $at);
        } catch (\Throwable $e) {
            error_log('identity: click ' . $clickId . ' refused, and could not be taken out of the identity graph now; the cron tries the'
                . ' click again: ' . $e->getMessage());
        }
    }

    /**
     * Link a stored click. Returns its canonical visitor key, or null when
     * there was nothing to link or linking failed (logged).
     */
    public function attach(Connection $conn, int $userId, int $clickId, int $clickTime): ?int
    {
        if ($this->isEmpty() || $userId <= 0 || $clickId <= 0) {
            return null;
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return (new MysqlConversionLedger($conn))->clickTransaction(
                    $clickId,
                    $userId,
                    fn (?array $click): ?int => $click === null
                        ? null
                        : $this->link($conn, new IdentityKeys($conn), $userId, $clickId, $clickTime)
                );
            } catch (\Throwable $e) {
                // A lock wait timeout has already kept the visitor waiting: once more at most.
                $again = $e instanceof IdentityRaceException || Connection::isMysqlError($e, 1213, 'Deadlock found')
                    || ($attempt === 1 && Connection::isRetryableLockError($e));
                if ($attempt < self::ATTEMPTS && $again) {
                    usleep(random_int(1_000, 8_000) * $attempt);
                    continue;
                }
                error_log('identity: click ' . $clickId . ' was stored but not linked: ' . $e->getMessage());

                return null;
            }
        }
    }

    /**
     * attach() for many stored clicks at once: a transaction for each
     * ATTACH_BATCH of them, and, when one fails, one a click, so a click that
     * cannot be linked leaves the others linked. Never throws, as attach()
     * does not.
     *
     * @param list<\Prosper202\Click\ClickRecord> $clicks
     */
    public static function attachAll(Connection $conn, array $clicks): void
    {
        $clicks = array_filter($clicks, static fn (\Prosper202\Click\ClickRecord $c): bool
            => $c->identity !== null && !$c->identity->isEmpty());
        foreach (array_chunk($clicks, self::ATTACH_BATCH) as $some) {
            self::attachBatch($conn, $some);
        }
    }

    /** @param non-empty-list<\Prosper202\Click\ClickRecord> $clicks each with something to link */
    private static function attachBatch(Connection $conn, array $clicks): void
    {
        try {
            $conn->transaction(static function () use ($conn, $clicks): void {
                $stored = (new MysqlConversionLedger($conn))->lockStoredVisits($clicks);
                $keys = new IdentityKeys($conn);
                foreach ($clicks as $click) {
                    if (!isset($stored[$click->clickId])) {
                        continue;
                    }
                    $click->identity?->link($conn, $keys, $click->userId, $click->clickId, $click->clickTime);
                }
            });
        } catch (\Throwable) {
            foreach ($clicks as $click) {
                $click->identity?->attach($conn, $click->userId, $click->clickId, $click->clickTime);
            }
        }
    }

    /** In the caller's transaction. */
    private function link(Connection $conn, IdentityKeys $keys, int $userId, int $clickId, int $clickTime): ?int
    {
        $signals = $this->signals;
        if (isset($this->customerParams['cust_sig'])) {
            $customer = RequestSignals::signedCustomer($this->customerParams, $keys->forUser($userId)['link']);
            if ($customer !== null) {
                $signals[] = $customer;
            }
        }

        return (new IdentityGraph($conn, $keys))->attachClick($userId, $clickId, $clickTime, $signals);
    }

    /**
     * Link a click that is converting now to the signed customer id the
     * conversion carries: the cross-device join (plan §6.2). The click's
     * owner, time and campaign setting come from its latest visit, the one
     * the conversion credits — the setting only from a campaign of the
     * click's own account: a tracker could name another account's campaign
     * before the API checked linked ids (229df10), and that account's
     * setting does not govern this one's clicks (such a click reads as
     * having no campaign, which links).
     */
    public function attachToStoredClick(Connection $conn, int $clickId): ?int
    {
        if ($this->isEmpty() || $clickId <= 0) {
            return null;
        }
        try {
            $stmt = $conn->prepareRead(
                'SELECT c.user_id, c.click_time, ac.identity_signals
                 FROM ' . LatestVisit::of('?') . ' AS c
                 LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id'
            );
            $conn->bind($stmt, 'i', [$clickId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            error_log('identity: could not read click ' . $clickId . ' to link its customer: ' . $e->getMessage());

            return null;
        }
        // A campaign with identity capture off links nothing, on the
        // conversion as on the click.
        if ($row === null || (isset($row['identity_signals']) && (int) $row['identity_signals'] === 0)) {
            return null;
        }

        return $this->attach($conn, (int) $row['user_id'], $clickId, (int) $row['click_time']);
    }

    /**
     * @param array<string, mixed> $get
     * @return array<string, string>
     */
    private static function customerParams(array $get): array
    {
        $out = [];
        foreach (self::CUSTOMER_KEYS as $key) {
            if (isset($get[$key]) && is_string($get[$key]) && $get[$key] !== '') {
                $out[$key] = $get[$key];
            }
        }

        return $out;
    }
}
