<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Ltv\DeliverySender;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\PaymentNotification\Processor;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\Security\UnreadableSecret;

/**
 * Walks a sample through a connection and says how each step went. What a
 * provider would send is made here, signed with the account's own stored
 * secret, and read as its URL reads one; it is never posted, logged or
 * recorded. What this install sends goes out marked as a test, once.
 */
final class ConnectionTest
{
    private readonly Connection $conn;

    /** @param WebhookSender|null $sender a test's own */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?WebhookSender $sender = null,
        private readonly ?int $now = null,
    ) {
        $this->conn = new Connection($db);
    }

    public function integration(Manifest $manifest): TestReport
    {
        $report = new TestReport();
        $account = new AccountSecret($this->conn, $this->userId, $manifest->secret);
        try {
            $secret = $account->open($this->prefs($manifest));
        } catch (UnreadableSecret $e) {
            error_log('integrations: ' . $e->getMessage());

            return $report->add('Read the saved secret', false, 'It cannot be read on this server. Save it again.');
        }
        if ($secret === null || !$manifest->secret->usable($secret)) {
            return $report->add('Read the saved secret', false, 'No ' . $manifest->secret->label . ' this can work with is saved.');
        }
        if ($manifest->inbound === null) {
            return $manifest->outbound?->test($this->conn, $secret, $this->sender) ?? $report;
        }
        foreach ($manifest->inbound->endpoints as $endpoint) {
            $this->notification($manifest->inbound, $endpoint, $report, count($manifest->inbound->endpoints) > 1 ? $endpoint->label . ': ' : '');
        }

        return $report;
    }

    private function notification(Inbound $inbound, Endpoint $endpoint, TestReport $report, string $prefix): void
    {
        $adapter = $inbound->adapter($this->db, $endpoint->key);
        $verify = $prefix . 'Verify a sample';
        $read = $prefix . 'Read it as a sale';
        $credit = $prefix . 'Find its click';
        $clickId = $this->newestClick();
        $verification = null;
        try {
            $secrets = $adapter->storedSecrets($this->conn);
            $mine = $secrets[$this->userId][0] ?? null;
            if ($mine === null) {
                $report->add($verify, false, 'The saved secret was not found where the ' . $endpoint->label . ' looks for it. Save it again.');

                return;
            }
            $request = $adapter->sample($mine, $clickId ?? 1, $this->now());
            $verification = $adapter->verify($request, $secrets);
            if ($verification === null || !$verification->verifies($this->userId)) {
                $report->add($verify, false, 'A sample signed with your saved secret did not verify.');

                return;
            }
            $report->add($verify, true, 'A sample ' . $inbound->noun . ' made with your saved secret was accepted.');
            $sale = $adapter->parse($request);
        } catch (Refusal $e) {
            $report->add($verification === null ? $verify : $read, false, $e->getMessage());

            return;
        }
        $report->add($read, $sale->amount !== null && $sale->transactionId !== null, 'It reads as a sale of ' . $sale->amount
            . ' under transaction id ' . $sale->transactionId . '. Nothing was recorded.');
        if ($clickId === null) {
            $report->add($credit, null, 'You have no clicks yet, so there was none to put it on.');

            return;
        }
        $found = $sale->clickId === $clickId
            && (new Processor($this->db))->creditedAccount($sale, $verification) === $this->userId;
        $report->add($credit, $found, $found ? 'It would be recorded on click ' . $clickId . ', your newest.'
            : 'It named click ' . $clickId . ', your newest, and that click was not found.');
    }

    public function postbacks(): TestReport
    {
        $report = new TestReport();
        $store = new PostbackAuthStore($this->conn);
        $now = $this->now();
        try {
            $settings = $store->settings($this->userId, null, $now);
        } catch (\RuntimeException $e) {
            error_log('integrations: the postback credentials of account ' . $this->userId . ' could not be read: ' . $e->getMessage());

            return $report->add('Read the postback token', false, 'It cannot be read on this server. Open Postback authentication to make a new one.');
        }
        $signed = $settings->mode === PostbackAuthMode::SIGNED;
        if (($signed ? $settings->secret : $settings->token) === null) {
            return $report->add('Read the postback token', false, 'There is none yet. Setup › Postback / Pixel makes it when you open it.');
        }
        $clickId = $this->newestClick();
        $query = ['subid' => (string) ($clickId ?? 1), 'amount' => '1.00', 'txid' => 'P202TEST' . $now];
        $query = $signed ? PostbackSignature::signedQuery('gpb', $query, (string) $settings->secret, $now)
            : http_build_query($query + ['p202_token' => (string) $settings->token], '', '&', PHP_QUERY_RFC3986);
        $gate = PostbackAuthGate::forConnection($this->conn);
        $refusal = $gate->check($this->userId, 'gpb', $query, $now);
        $presented = $gate->presented($this->userId, 'gpb', $query, $now);
        $ok = $refusal === null && $presented === ($signed ? 'signed' : 'token');
        $report->add('Check a sample postback', $ok, match (true) {
            $refusal !== null => $refusal->message,
            !$ok => 'Its ' . ($signed ? 'signature' : 'token') . ' was not recognised.',
            $settings->mode === PostbackAuthMode::OFF => 'Its token is right. A postback without one is accepted too, as you chose.',
            default => 'Its ' . ($signed ? 'signature' : 'token') . ' was accepted. Nothing was recorded.',
        });
        $report->add('Find its click', $clickId === null ? null : true, $clickId === null
            ? 'You have no clicks yet, so there was none to put it on.'
            : 'It would be recorded on click ' . $clickId . ', your newest.');

        return $report;
    }

    /** One webhook.test event, signed as every event is; not queued, not logged. Null when the account has no such webhook. */
    public function webhook(int $webhookId): ?TestReport
    {
        $sent = (new MysqlWebhookRepository($this->conn))->sendTest($this->userId, $webhookId, new DeliverySender($this->sender), $this->now());
        if ($sent === null) {
            return null;
        }
        [$ok, $status, $answer] = $sent;

        return (new TestReport())->add('Send a test event', $ok, $ok ? 'Its address answered HTTP ' . $status . '.'
            : ($status === null ? 'It was not delivered: ' : 'Its address answered HTTP ' . $status . ': ')
                . mb_strimwidth(DeliveryLog::shown($answer), 0, 300, '…', 'UTF-8'));
    }

    private function newestClick(): ?int
    {
        $stmt = $this->conn->prepareRead('SELECT c.click_id FROM 202_clicks AS c FORCE INDEX (user_click_time) WHERE c.user_id = ? AND '
            . LatestVisit::isLatest('c') . ' ORDER BY c.click_time DESC LIMIT 1');
        $this->conn->bind($stmt, 'i', [$this->userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['click_id'];
    }

    /** @return array<string, mixed> */
    private function prefs(Manifest $manifest): array
    {
        if ($manifest->secret->isSealed()) {
            return [];
        }
        $stmt = $this->conn->prepareRead('SELECT `' . $manifest->secret->name . '` FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$this->userId]);

        return $this->conn->fetchOne($stmt) ?? [];
    }

    private function now(): int
    {
        return $this->now ?? time();
    }
}
