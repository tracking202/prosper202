<?php

declare(strict_types=1);

namespace Prosper202\Attention;

use Api\V3\Auth;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Conversion\PostbackAuth\PostbackAuthNotice;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * An account's attention list (GET /dashboard/attention): every signal the
 * caller may see, in one list, and which of them were read, so a list that
 * is empty because nothing is wrong is told from one a read failed for.
 *
 * @phpstan-type SignalState array{status: string, items: int, truncated: bool, reason: ?string}
 */
final class AttentionList
{
    public const READ = 'read';
    public const FAILED = 'failed';
    /** The read ran and could not answer: `reason` says what it needs. */
    public const NOT_JUDGED = 'not_judged';
    public const NOT_PERMITTED = 'not_permitted';

    private const LOG_AS = 'GET /dashboard/attention';

    private readonly Connection $conn;
    private readonly AttentionSignals $signals;

    /**
     * @param array<string, string> $refused signal => what the caller lacks to see it
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly array $refused = [],
    ) {
        $this->conn = new Connection($db);
        $this->signals = new AttentionSignals($this->conn, $userId);
    }

    /**
     * The signals a caller may not see, each with what it lacks: every signal
     * asks what the page that shows it asks.
     *
     * @return array<string, string>
     */
    public static function refusedTo(Auth $auth, \mysqli $db): array
    {
        $refused = [];
        if (!$auth->hasPermission($db, 'access_to_api_integrations')) {
            $refused[AttentionSignals::POSTBACK_TOKEN] = 'the access_to_api_integrations permission';
        }
        if (!$auth->hasPermission($db, 'access_to_setup_section') || !$auth->hasPermission($db, 'access_to_campaign_data')) {
            $refused[AttentionSignals::GOOGLE_FEED] = 'the access_to_setup_section and access_to_campaign_data permissions';
        }
        if (!$auth->hasPermission($db, 'access_to_campaign_data')) {
            $refused[AttentionSignals::LOSING_CAMPAIGNS] = 'the access_to_campaign_data permission';
        } elseif (!$auth->hasScope('reports:read')) {
            $refused[AttentionSignals::LOSING_CAMPAIGNS] = 'a key with the reports:read scope';
        }

        return $refused;
    }

    /**
     * What is still going on first, in AttentionSignals::SIGNALS' order, then
     * the alerts that have ended. Throws when no signal could be read.
     *
     * @return array{items: list<AttentionItem>, signals: array<string, SignalState>, complete: bool}
     */
    public function read(int $now, bool $withDismissed): array
    {
        $items = [];
        $states = [];
        $failure = null;
        foreach (AttentionSignals::SIGNALS as $signal) {
            if (isset($this->refused[$signal])) {
                $states[$signal] = self::state(self::NOT_PERMITTED, reason: 'Needs ' . $this->refused[$signal]);
                continue;
            }
            try {
                $found = $this->signal($signal, $now, $withDismissed);
            } catch (ValidationException $e) {
                $states[$signal] = self::state(self::NOT_JUDGED, reason: 'GET /reports/waste needs more to judge them. ' . self::reason($e));
                continue;
            } catch (\Throwable $e) {
                error_log(self::LOG_AS . ': ' . $signal . ' could not be read: ' . get_class($e) . ': ' . $e->getMessage());
                $failure ??= $e;
                $states[$signal] = self::state(self::FAILED, reason: 'Could not be read just now; the server\'s error log says why');
                continue;
            }
            $listed = array_slice($found, 0, AttentionSignals::LISTED);
            $states[$signal] = self::state(self::READ, count($listed), count($found) > count($listed));
            $items = [...$items, ...$listed];
        }
        $statuses = array_column($states, 'status');
        if ($failure !== null && !in_array(self::READ, $statuses, true)) {
            throw $failure;
        }

        return [
            'items' => [
                ...array_values(array_filter($items, static fn (AttentionItem $i): bool => $i->active)),
                ...array_values(array_filter($items, static fn (AttentionItem $i): bool => !$i->active)),
            ],
            'signals' => $states,
            'complete' => !in_array(self::FAILED, $statuses, true) && !in_array(self::NOT_JUDGED, $statuses, true),
        ];
    }

    /**
     * The item an id names, as it stands now, dismissed or not; null when
     * nothing by that id needs attention.
     *
     * @throws SignalNotPermitted
     */
    public function find(string $id, int $now): ?AttentionItem
    {
        if (preg_match('/\A([a-z_]{1,40})-(0|[1-9][0-9]{0,17})\z/D', $id, $m) !== 1) {
            return null;
        }
        $number = (int) $m[2];
        if ($m[1] === 'alert') {
            $alert = (new MysqlAlertStore($this->conn))->find($this->userId, $number);

            return $alert === null ? null : AttentionSignals::alertItem($alert, $now);
        }
        $signal = match ($m[1]) {
            AttentionSignals::POSTBACKS_UNSENT => AttentionSignals::POSTBACKS_UNSENT,
            PostbackAuthNotice::OFF,
            PostbackAuthNotice::SWITCHED => AttentionSignals::POSTBACK_TOKEN,
            AttentionSignals::GOOGLE_FEED => AttentionSignals::GOOGLE_FEED,
            'losing_campaign' => AttentionSignals::LOSING_CAMPAIGNS,
            default => null,
        };
        if ($signal === null) {
            return null;
        }
        if (isset($this->refused[$signal])) {
            throw new SignalNotPermitted($this->refused[$signal]);
        }
        foreach ($this->signal($signal, $now, true) as $item) {
            if ($item->id() === $id) {
                return $item;
            }
        }

        return null;
    }

    public function dismiss(AttentionItem $item, int $now): AttentionItem
    {
        return (new Dismissals($this->conn))->dismiss($item, $this->userId, $now);
    }

    public function restore(AttentionItem $item): AttentionItem
    {
        return (new Dismissals($this->conn))->restore($item, $this->userId);
    }

    /** @return list<AttentionItem> one past LISTED at least, when there are more */
    private function signal(string $signal, int $now, bool $withDismissed): array
    {
        if ($signal === AttentionSignals::ALERTS) {
            return array_map(
                static fn (array $row): AttentionItem => AttentionSignals::alertItem($row, $now),
                $this->signals->alertRows($now, $withDismissed, AttentionSignals::LISTED + 1)
            );
        }
        $found = match ($signal) {
            AttentionSignals::POSTBACKS_UNSENT => [$this->signals->postbacksUnsent($now)],
            AttentionSignals::POSTBACK_TOKEN => [$this->signals->postbackToken(
                $now,
                new \DateTimeZone(AccountZone::read($this->conn, $this->userId)),
                self::LOG_AS
            )],
            AttentionSignals::GOOGLE_FEED => [$this->signals->googleFeed($now)],
            AttentionSignals::LOSING_CAMPAIGNS => $this->signals->losingCampaigns(new ReportsController($this->db, $this->userId), $now),
            default => throw new \LogicException('Not a signal: ' . $signal),
        };
        $found = array_values(array_filter($found));
        $marked = (new Dismissals($this->conn))->mark($found, $this->userId, $now);

        return $withDismissed
            ? $marked
            : array_values(array_filter($marked, static fn (AttentionItem $i): bool => $i->dismissedAt === null));
    }

    /** @return SignalState */
    private static function state(string $status, int $items = 0, bool $truncated = false, ?string $reason = null): array
    {
        return ['status' => $status, 'items' => $items, 'truncated' => $truncated, 'reason' => $reason];
    }

    private static function reason(ValidationException $e): string
    {
        $fields = $e->getFieldErrors();

        return $e->getMessage() . ($fields === [] ? '' : ': ' . implode('; ', array_map(
            static fn (string $field, string $why): string => $field . ' ' . $why,
            array_keys($fields),
            $fields
        )));
    }
}
