<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthSettings;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Conversion\PostbackAuth\UnreadableCredential;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;
use Prosper202\Setup\TestAccount;

/**
 * "Is my tracking working?", answered by doing it: a click on a tracking
 * link, the SubID read out of the redirect, a server postback carrying that
 * SubID and the account's own credentials, and the conversion read back from
 * the ledger. An HTTP 200 is never the proof: each step is read from the
 * rows it should have written.
 *
 * The requests go through the install's public endpoints, so the check
 * exercises what a visitor and a network do. The records belong to the
 * operator's test account (TestAccount), which no report reads and nothing
 * is sent for.
 */
final class TrackingCheck
{
    public const AMOUNT = '1.00';
    public const EVIDENCE_FORMAT = 'p202-tracking-check/1';
    /** Seconds a record written after its answer (a click, the log row) is waited for. */
    public const WAIT = 5.0;

    public const PASSED = 'passed';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    public const STEPS = ['click', 'click_recorded', 'postback', 'conversion'];

    private readonly Connection $conn;

    /** @param (callable(int): void)|null $sleep microseconds */
    public function __construct(
        private readonly \mysqli $db,
        private readonly InstallRequests $requests,
        private readonly string $version,
        private $sleep = null,
    ) {
        $this->conn = new Connection($db);
        $this->sleep ??= static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * Run the check for operator $userId and store what it found.
     *
     * @return array<string, mixed>
     */
    public function run(int $userId): array
    {
        $startedAt = time();
        $testAccount = TestAccount::idFor($userId);
        $tracker = (new TestFixtures($this->db))->trackerPublicId($testAccount);
        $transactionId = 'p202-check-' . bin2hex(random_bytes(8));

        $steps = [];
        $clickId = null;
        $conversion = null;
        $received = null;
        $answer = $this->requests->get('tracking202/redirect/dl.php?t202id=' . $tracker);
        [$clickId, $problem] = self::subidOf($answer);
        $steps['click'] = $problem ?? 'The tracking link answered and sent the visitor to the offer with SubID ' . $clickId . '.';
        $failed = $problem !== null ? 'click' : null;

        if ($failed === null) {
            $click = $this->waitFor(fn (): ?array => $this->click((int) $clickId, $testAccount, $startedAt));
            $steps['click_recorded'] = $click === null
                ? 'The tracking link redirected, but no click with SubID ' . $clickId . ' reached this install\'s database.'
                    . ' Check the PHP error log, and that the tracking domain points to this install.'
                : 'Click ' . $clickId . ' is in the database.';
            $failed = $click === null ? 'click_recorded' : null;
        }
        $settings = null;
        if ($failed === null) {
            try {
                $settings = (new PostbackAuthStore($this->conn))->presentable($userId, time());
            } catch (UnreadableCredential $unreadable) {
                $steps['postback'] = self::unreadable($unreadable->credential);
                $failed = 'postback';
            }
        }
        if ($failed === null && $settings !== null) {
            $answer = $this->requests->get('tracking202/static/gpb.php?' . self::postbackQuery(
                ['amount' => self::AMOUNT, 'subid' => (string) $clickId, 'txid' => $transactionId],
                $settings
            ));
            $received = $this->waitFor(fn (): ?array => $this->received((int) $clickId, $testAccount));
            $problem = self::postbackProblem($answer, $received);
            $steps['postback'] = $problem ?? 'The postback URL accepted the test conversion'
                . ($settings->mode === PostbackAuthMode::OFF ? '.' : ' with your postback ' . ($settings->mode === PostbackAuthMode::SIGNED ? 'signature.' : 'token.'));
            $failed = $problem !== null ? 'postback' : null;
        }
        if ($failed === null) {
            $conversion = $this->conversion((int) $clickId, $testAccount, $transactionId);
            $click = $this->click((int) $clickId, $testAccount, $startedAt);
            $problem = self::conversionProblem($conversion, $click);
            $steps['conversion'] = $problem ?? 'Conversion ' . $conversion['conv_id'] . ' is in the ledger and counts toward the click\'s value.';
            $failed = $problem !== null ? 'conversion' : null;
        }

        $result = [
            'status' => $failed === null ? self::PASSED : self::FAILED,
            'failed_step' => $failed,
            'started_at' => $startedAt,
            'finished_at' => time(),
            'steps' => self::steps($steps, $failed),
            'domain' => $this->requests->domain(),
            // The last request's: once the domain fails, the rest go to this server.
            'reached_by' => $answer->reachedBy,
            'domain_problem' => $answer->domainProblem,
            'evidence' => $this->evidence($userId, $testAccount, $clickId, $transactionId, $conversion, $received, $settings),
        ];
        $id = (new CheckStore($this->conn))->save($userId, $result);

        return ['check_id' => $id] + $result;
    }

    /**
     * What someone outside the install needs to judge the check, taken from
     * the rows it wrote. Not signed: it is this install's own account of
     * itself, and the ids let a holder of its API or database look.
     *
     * @param array<string, mixed>|null $conversion
     * @param array<string, mixed>|null $received
     * @return array<string, mixed>
     */
    private function evidence(
        int $userId,
        int $testAccount,
        ?int $clickId,
        string $transactionId,
        ?array $conversion,
        ?array $received,
        ?PostbackAuthSettings $settings
    ): array {
        return [
            'format' => self::EVIDENCE_FORMAT,
            'signed' => false,
            'test_data' => true,
            'install_id' => InstallId::of($this->db),
            'version' => $this->version,
            'user_id' => $userId,
            'test_account_id' => $testAccount,
            'click_id' => $clickId,
            'transaction_id' => $transactionId,
            'postback_auth_mode' => $settings?->mode->value,
            'postback_presented' => $received === null ? null : (string) $received['auth'],
            'postback_log_id' => $received === null ? null : (int) $received['inbound_id'],
            'conversion_id' => $conversion === null ? null : (int) $conversion['conv_id'],
            'conversion_amount' => $conversion === null ? null : (float) $conversion['click_payout'],
            'conversion_currency' => ($conversion['currency'] ?? '') === '' ? null : (string) $conversion['currency'],
            'conversion_recorded_at' => $conversion === null ? null : (int) $conversion['conv_time'],
            'cron_last_run_at' => TrackingHealth::cronLastRun($this->conn),
        ];
    }

    /**
     * @param array<string, string> $messages
     * @return list<array{id: string, status: string, message: string}>
     */
    private static function steps(array $messages, ?string $failed): array
    {
        $steps = [];
        foreach (self::STEPS as $id) {
            $steps[] = [
                'id' => $id,
                'status' => !isset($messages[$id]) ? self::SKIPPED : ($id === $failed ? self::FAILED : self::PASSED),
                'message' => $messages[$id] ?? 'Not tried: an earlier step failed.',
            ];
        }

        return $steps;
    }

    /** @return array{0: ?int, 1: ?string} the SubID in the redirect to the test offer, or why there is none */
    public static function subidOf(InstallAnswer $answer): array
    {
        if ($answer->error !== null) {
            return [null, 'The tracking link did not answer this server: ' . $answer->error . '.'];
        }
        if ($answer->status < 300 || $answer->status > 399 || $answer->location === null) {
            return [null, 'The tracking link answered HTTP ' . $answer->status . ' instead of a redirect to the offer.'
                . (in_array($answer->status, [401, 403, 429], true) ? ' A password, firewall or CDN rule may be in front of it.' : '')];
        }
        if (!str_starts_with($answer->location, TestFixtures::OFFER)) {
            $host = parse_url($answer->location, PHP_URL_HOST);

            return [null, 'The tracking link redirected to '
                . (is_string($host) && preg_match('/\A[\x21-\x7e]+\z/', $host) === 1 ? $host : 'another address')
                . ' instead of the test offer. Check that the tracking domain points straight to this install.'];
        }
        $subid = substr($answer->location, strlen(TestFixtures::OFFER));
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $subid) !== 1) {
            return [null, 'The offer URL received no SubID, so no click was saved. Check that the database can be reached.'];
        }

        return [(int) $subid, null];
    }

    /** Networks are refused with it too, so this is a failed check and not a new credential. */
    private static function unreadable(PostbackCredential $credential): string
    {
        return 'Your ' . ($credential === PostbackCredential::TOKEN ? 'postback token' : 'postback signing secret')
            . ' is saved but cannot be read, so your networks\' postbacks are refused. If this install was moved or restored,'
            . ' restore the 202_deployment_secrets table with it. Otherwise make new credentials under'
            . ' Account › API Integrations › Postback authentication, and give your networks the new URLs.';
    }

    /** @param array<string, mixed>|null $received the request's row in the inbound log */
    private static function postbackProblem(InstallAnswer $answer, ?array $received): ?string
    {
        if ($answer->error !== null) {
            return 'The postback URL did not answer this server: ' . $answer->error . '.';
        }
        if ($answer->status >= 200 && $answer->status < 300) {
            return null;
        }

        return 'The postback URL answered HTTP ' . $answer->status . '.'
            . ($received !== null && (string) $received['reason'] !== '' ? ' ' . $received['reason'] : '');
    }

    /**
     * @param array<string, mixed>|null $conversion
     * @param array<string, mixed>|null $click
     */
    private static function conversionProblem(?array $conversion, ?array $click): ?string
    {
        if ($conversion === null) {
            return 'The postback URL answered, but no conversion was written to the ledger. Check the PHP error log.';
        }
        if (abs((float) $conversion['click_payout'] - (float) self::AMOUNT) > 0.000005) {
            return 'The conversion was recorded with the amount ' . $conversion['click_payout'] . ' instead of ' . self::AMOUNT . '.';
        }
        if ($click === null || (int) $click['click_lead'] !== 1
            || abs((float) $click['click_payout'] - (float) self::AMOUNT) > 0.000005) {
            return 'The conversion was recorded, but the click does not count it.';
        }

        return null;
    }

    /** @param array<string, string> $fields */
    private static function postbackQuery(array $fields, PostbackAuthSettings $settings): string
    {
        if ($settings->mode === PostbackAuthMode::SIGNED && $settings->secret !== null) {
            return PostbackSignature::signedQuery('gpb', $fields, $settings->secret, time());
        }

        return http_build_query($settings->token === null ? $fields : $fields + ['p202_token' => $settings->token], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed>|null */
    private function click(int $clickId, int $testAccount, int $since): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_id, c.click_time, c.click_lead, c.click_payout FROM ' . LatestVisit::of('?') . ' AS c'
            . ' WHERE c.user_id = ? AND c.click_time >= ?'
        );
        $this->conn->bind($stmt, 'iii', [$clickId, $testAccount, $since - 60]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return array<string, mixed>|null */
    private function received(int $clickId, int $testAccount): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT inbound_id, outcome, reason, auth FROM 202_inbound_log'
            . ' WHERE user_id = ? AND click_id = ? ORDER BY inbound_id DESC LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$testAccount, $clickId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return array<string, mixed>|null */
    private function conversion(int $clickId, int $testAccount, string $transactionId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, click_payout, currency, conv_time FROM 202_conversion_logs'
            . ' WHERE click_id = ? AND user_id = ? AND transaction_id = ? AND deleted = 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'iis', [$clickId, $testAccount, $transactionId]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * @param callable(): (array<string, mixed>|null) $read
     * @return array<string, mixed>|null
     */
    private function waitFor(callable $read): ?array
    {
        $until = microtime(true) + self::WAIT;
        while (($row = $read()) === null && microtime(true) < $until) {
            ($this->sleep)(100000);
        }

        return $row;
    }
}
