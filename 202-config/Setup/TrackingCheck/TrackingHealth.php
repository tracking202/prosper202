<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Click\LatestVisit;
use Prosper202\Click\TrackingDomain;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\InboundLog;
use Prosper202\Notifications\OutboxBacklog;

/**
 * What the account's own records say about its tracking, in one read: the
 * latest click, postback and conversion, the cron job, the postbacks waiting
 * for it, the tracking domain and the latest tracking check. It makes no
 * request and writes nothing. The test account's records are not the
 * account's, so a check never shows here as a real click.
 */
final class TrackingHealth
{
    public const OK = 'ok';
    public const WAITING = 'waiting';
    public const WARNING = 'warning';
    public const FAILED = 'failed';

    /** The whole answer, worst first. */
    public const STATUSES = ['broken', 'attention', 'working', 'not_checked'];

    /** Seconds without a scheduled cron run before it is said. */
    public const CRON_LATE = OutboxBacklog::OVERDUE_SECONDS;
    /** How far back the latest click, postback and conversion are looked for. */
    public const RECENT_DAYS = 30;

    private function __construct()
    {
    }

    /**
     * @param string $storedDomain the account's user_tracking_domain, as stored
     * @param string $base the base of the links this account is handed (TrackingBaseUrl::buildForResponse())
     * @return array{status: string, summary: string, checked_at: int, checks: list<array<string, mixed>>, last_check: array<string, mixed>|null}
     */
    public static function read(Connection $conn, int $userId, string $storedDomain, string $base, int $now): array
    {
        $last = (new CheckStore($conn))->latest($userId);
        $since = $now - self::RECENT_DAYS * 86400;
        $checks = [
            self::click($conn, $userId, $since),
            self::postback($conn, $userId, $since),
            self::conversion($conn, $userId, $since),
            self::cron(self::cronLastRun($conn), $now),
            self::queue($conn, $userId, $now),
            self::domain($storedDomain, $base, $last, $since),
            self::lastCheck($last, TrackingDomain::normalize($storedDomain), $since),
        ];
        $status = self::overall($checks);

        return [
            'status' => $status,
            'summary' => self::summary($status, $checks),
            'checked_at' => $now,
            'checks' => $checks,
            'last_check' => $last,
        ];
    }

    /** When a scheduler last ran the cron job, or null when none ever has. */
    public static function cronLastRun(Connection $conn): ?int
    {
        $row = $conn->fetchOne($conn->prepareWrite('SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1'));

        return $row === null ? null : (int) $row['last_execution_time'];
    }

    /** @param list<array<string, mixed>> $checks */
    private static function overall(array $checks): string
    {
        $statuses = array_column($checks, 'status', 'id');
        if (in_array(self::FAILED, $statuses, true)) {
            return 'broken';
        }
        if (in_array(self::WARNING, $statuses, true)) {
            return 'attention';
        }

        return $statuses['test'] === self::OK || ($statuses['click'] === self::OK && $statuses['conversion'] === self::OK)
            ? 'working' : 'not_checked';
    }

    /** @param list<array<string, mixed>> $checks */
    private static function summary(string $status, array $checks): string
    {
        foreach (['broken' => self::FAILED, 'attention' => self::WARNING] as $overall => $worst) {
            if ($status === $overall) {
                foreach ($checks as $check) {
                    if ($check['status'] === $worst) {
                        return (string) $check['message'];
                    }
                }
            }
        }

        return $status === 'working'
            ? 'Clicks and conversions are being recorded.'
            : 'Nothing has shown yet that clicks and conversions are recorded. Run a tracking check.';
    }

    /** @return array<string, mixed> */
    private static function click(Connection $conn, int $userId, int $since): array
    {
        $stmt = $conn->prepareWrite(
            'SELECT c.click_id, c.click_time FROM 202_clicks c WHERE c.user_id = ? AND c.click_time >= ?'
            . ' AND ' . LatestVisit::isLatest('c') . ' ORDER BY c.click_time DESC LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$userId, $since]);
        $row = $conn->fetchOne($stmt);

        return self::check(
            'click',
            $row === null ? self::WAITING : self::OK,
            $row === null ? 'No click in the last ' . self::RECENT_DAYS . ' days.' : 'Clicks are arriving.',
            $row === null ? null : (int) $row['click_time'],
            ['click_id' => $row === null ? null : (int) $row['click_id']]
        );
    }

    /** @return array<string, mixed> */
    private static function postback(Connection $conn, int $userId, int $since): array
    {
        $endpoints = InboundLog::POSTBACK_ENDPOINTS;
        $stmt = $conn->prepareWrite(
            'SELECT inbound_id, received_at, endpoint, outcome, reason FROM 202_inbound_log'
            . ' WHERE user_id = ? AND received_at >= ? AND endpoint IN (' . implode(', ', array_fill(0, count($endpoints), '?')) . ')'
            . ' ORDER BY inbound_id DESC LIMIT 1'
        );
        $conn->bind($stmt, 'ii' . str_repeat('s', count($endpoints)), [$userId, $since, ...$endpoints]);
        $row = $conn->fetchOne($stmt);
        $accepted = $row !== null && in_array((string) $row['outcome'], InboundLog::ACCEPTED_OUTCOMES, true);

        return self::check(
            'postback',
            $row === null ? self::WAITING : ($accepted ? self::OK : self::WARNING),
            match (true) {
                $row === null => 'No postback or pixel in the last ' . self::RECENT_DAYS . ' days.',
                $accepted => 'The latest postback or pixel was accepted.',
                default => 'The latest postback or pixel recorded nothing. ' . $row['reason'],
            },
            $row === null ? null : (int) $row['received_at'],
            ['endpoint' => $row === null ? null : (string) $row['endpoint'], 'outcome' => $row === null ? null : (string) $row['outcome']]
        );
    }

    /** @return array<string, mixed> */
    private static function conversion(Connection $conn, int $userId, int $since): array
    {
        $stmt = $conn->prepareWrite(
            'SELECT conv_id, conv_time FROM 202_conversion_logs'
            . ' WHERE user_id = ? AND conv_time >= ? AND deleted = 0 ORDER BY conv_time DESC LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$userId, $since]);
        $row = $conn->fetchOne($stmt);

        return self::check(
            'conversion',
            $row === null ? self::WAITING : self::OK,
            $row === null ? 'No conversion in the last ' . self::RECENT_DAYS . ' days.' : 'Conversions are arriving.',
            $row === null ? null : (int) $row['conv_time'],
            ['conversion_id' => $row === null ? null : (int) $row['conv_id']]
        );
    }

    /** @return array<string, mixed> */
    private static function cron(?int $lastRun, int $now): array
    {
        $late = $lastRun === null || $lastRun < $now - self::CRON_LATE;

        return self::check(
            'cron',
            $late ? self::WARNING : self::OK,
            match (true) {
                $lastRun === null => 'The cron job has never run. Set it up, or turn on AutoCron under Account › Settings.',
                $late => 'The cron job has not run for ' . intdiv($now - $lastRun, 60) . ' minutes. Reports and queued postbacks wait for it.',
                default => 'The cron job is running.',
            },
            $lastRun,
            []
        );
    }

    /** @return array<string, mixed> */
    private static function queue(Connection $conn, int $userId, int $now): array
    {
        $backlog = OutboxBacklog::read($conn, $now, $userId);

        return self::check(
            'queue',
            $backlog['stuck'] ? self::WARNING : self::OK,
            $backlog['warning'] ?? ($backlog['overdue'] > 0
                ? 'Conversions are waiting to be sent to your traffic sources, and the cron job is running.'
                : 'No conversion is late to be sent to a traffic source.'),
            $backlog['oldest_due_at'],
            ['overdue' => $backlog['overdue']]
        );
    }

    /**
     * @param array<string, mixed>|null $last the latest tracking check
     * @return array<string, mixed>
     */
    private static function domain(string $storedDomain, string $base, ?array $last, int $since): array
    {
        $domain = TrackingDomain::normalize($storedDomain);
        $https = str_starts_with($base, 'https://');
        $tried = $last !== null && $domain !== '' && ($last['domain'] ?? null) === $domain && (int) $last['finished_at'] >= $since;
        $problem = $tried ? ($last['domain_problem'] ?? null) : null;

        return self::check(
            'domain',
            match (true) {
                is_string($problem), !$https => self::WARNING,
                $domain === '', $tried => self::OK,
                default => self::WAITING,
            },
            match (true) {
                is_string($problem) => 'This server could not reach its own tracking domain ' . $domain . ': ' . $problem,
                !$https => 'Tracking links use http. Ad platforms expect https: install a certificate and save the domain with https://.',
                $domain === '' => 'No tracking domain is saved, so links use the address you open Prosper202 on.',
                $tried => 'The tracking domain ' . $domain . ' answers.',
                default => 'The tracking domain ' . $domain . ' has not been checked yet.',
            },
            $tried ? (int) $last['finished_at'] : null,
            ['domain' => $domain === '' ? null : $domain, 'base_url' => $base, 'https' => $https]
        );
    }

    /**
     * A check shows how tracking was then: one from before $since, or of
     * another tracking domain, is no answer about now.
     *
     * @param array<string, mixed>|null $last
     * @return array<string, mixed>
     */
    private static function lastCheck(?array $last, string $domain, int $since): array
    {
        $message = 'No tracking check has been run.';
        $past = $last === null ? null : match (true) {
            (int) $last['finished_at'] < $since => 'The latest tracking check is more than ' . self::RECENT_DAYS . ' days old. Run another.',
            ($last['domain'] ?? null) !== $domain => 'Your tracking domain changed after the latest tracking check. Run another.',
            default => null,
        };
        if ($past !== null) {
            $message = $past;
        } elseif ($last !== null) {
            $message = 'The latest tracking check recorded a click and its conversion.';
            foreach ($last['status'] === TrackingCheck::PASSED ? [] : $last['steps'] as $step) {
                if ($step['id'] === $last['failed_step']) {
                    $message = (string) $step['message'];
                }
            }
        }

        return self::check(
            'test',
            $last === null || $past !== null ? self::WAITING : ($last['status'] === TrackingCheck::PASSED ? self::OK : self::FAILED),
            $message,
            $last === null ? null : (int) $last['finished_at'],
            []
        );
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private static function check(string $id, string $status, string $message, ?int $at, array $facts): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message, 'at' => $at] + $facts;
    }
}
