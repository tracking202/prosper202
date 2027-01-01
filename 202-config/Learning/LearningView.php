<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use DateTimeImmutable;
use DateTimeZone;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * What the account uses for every registered setting and subject, and why,
 * for GET /learning and the account page: the value in force (learned or
 * the expert default) with its describe() line, the default beside it, the
 * evidence and the backtest's verdict, and one line in plain words.
 *
 * A stored row that cannot be read is shown on its own entry with `error`
 * and the expert default, so one bad row does not hide the rest; resolve()
 * still refuses it (#24).
 */
final class LearningView
{
    public const string UNCHECKED = 'unchecked';

    /** Seconds past its time that an hourly check is late, not next. */
    private const int LATE_SECONDS = 2 * 3600;

    public function __construct(
        private readonly Connection $conn,
        private readonly Registry $registry,
        private readonly LearnedSettingStore $store,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(int $userId, int $now, ?string $onlyKey = null, ?Subject $onlySubject = null): array
    {
        $zone = new DateTimeZone(AccountZone::read($this->conn, $userId));
        $ctx = new LearningContext($this->conn, $userId, $zone, (new DateTimeImmutable('@' . $now))->setTimezone($zone),
            microtime(true) + LearningRefresh::REQUEST_BUDGET_SECONDS);
        $rows = [];
        foreach ($this->store->rawRows($userId) as $raw) {
            $rows[$raw['setting_key'] . "\0" . $raw['subject_kind'] . "\0" . $raw['subject_id']] = $raw;
        }
        $listed = [];
        $out = [];
        foreach ($this->registry->all() as $setting) {
            if ($onlyKey !== null && $setting->key() !== $onlyKey) {
                continue;
            }
            try {
                $subjects = LearningRefresh::listedSubjects($setting, $ctx);
            } catch (\Throwable $e) {
                $out[] = ['key' => $setting->key(), 'label' => $setting->label(), 'subject' => null,
                    'error' => 'Its subjects could not be listed: ' . $e->getMessage()];
                continue;
            }
            foreach ($subjects as $subject) {
                if ($onlySubject !== null && !$subject->equals($onlySubject)) {
                    continue;
                }
                $listed[] = [$setting, $subject];
            }
        }
        $names = $this->names($userId, array_map(static fn (array $p): Subject => $p[1], $listed));
        foreach ($listed as [$setting, $subject]) {
            $raw = $rows[$setting->key() . "\0" . $subject->kind . "\0" . $subject->id] ?? null;
            $out[] = $this->entry($setting, $subject, $names[$subject->kind . ':' . $subject->id] ?? null, $raw, $now);
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $raw
     * @return array<string, mixed>
     */
    private function entry(LearnedSetting $setting, Subject $subject, ?string $name, ?array $raw, int $now): array
    {
        $default = $setting->expertDefault($subject);
        $entry = [
            'key' => $setting->key(),
            'label' => $setting->label(),
            'version' => $setting->version(),
            'subject' => ['kind' => $subject->kind, 'id' => $subject->id, 'name' => $name],
        ];
        $row = null;
        $error = null;
        if ($raw !== null) {
            try {
                $row = LearnedRow::fromDb($raw);
                Resolution::verdict($row->verdict);
            } catch (\UnexpectedValueException $e) {
                $row = null;
                $error = $e->getMessage();
            }
        }
        $resolved = $row === null ? new Resolved($default, Resolved::DEFAULT) : Resolution::of($row, $setting, $subject, $now);
        $status = $row?->status ?? (is_string($raw['status'] ?? null) && $error !== null ? (string) $raw['status'] : self::UNCHECKED);

        return $entry + [
            'source' => $resolved->source,
            'status' => $status,
            'held' => $row?->isHeld() ?? ($status === LearnedStatus::HELD_DEFAULT),
            'value' => $resolved->value,
            'describe' => $setting->describe($resolved->value),
            'expert_default' => $default,
            'expert_default_describe' => $setting->describe($default),
            'evidence' => $row?->evidence,
            'verdict' => $row?->verdict,
            'summary' => $error !== null
                ? 'Expert default: what was stored for this could not be read, so it is learned again at the next check.'
                : self::summary($row, $resolved, $setting->version()),
            'failures' => $row?->failures ?? 0,
            'failure_reason' => $row?->failureReason,
            'checked_at' => $row?->checkedAt,
            'fitted_at' => $row?->fittedAt,
            'next_check_at' => $row?->nextCheckAt,
            // Checks do not finish: they fail, or the one that was due did not come.
            'stale_until' => $row !== null && $resolved->isLearned()
                && ($row->failures > 0 || ($row->nextCheckAt !== null && $row->nextCheckAt < $now - self::LATE_SECONDS))
                ? Resolution::usedUntil($row) : null,
        ] + ($error !== null ? ['error' => $error] : []);
    }

    /** One line in plain words: what is used, and why. */
    public static function summary(?LearnedRow $row, Resolved $resolved, int $version): string
    {
        if ($row === null) {
            return 'Expert default: not checked against your data yet.';
        }
        if ($row->isHeld()) {
            return 'Expert default, kept by your choice: Prosper202 leaves it until you choose Use learned.';
        }
        if ($row->learnerVersion !== $version) {
            return 'Expert default: what was learned came from an older version of this setting, so it is learned again at the next check.';
        }
        $evidence = self::evidenceText($row->evidence);
        $test = self::backtestText($row->verdict);
        $outOfTime = $row->failures > 0 && $row->status !== LearnedStatus::FAILED
            ? ' The last check ran out of time and is tried again later.' : '';

        return match ($row->status) {
            LearnedStatus::LEARNED => $resolved->isLearned()
                ? 'Learned from your data' . ($evidence !== '' ? ' (' . $evidence . ')' : '') . ($test !== '' ? '; ' . $test : '') . '.'
                : 'Expert default: the value learned from your data was not checked again within ' . Resolution::LEARNED_DAYS
                    . ' days of being learned, so it is no longer used until a check finishes.',
            LearnedStatus::DEFAULT => $row->verdict === null && $row->failures > 0
                ? 'Expert default: no check has finished yet.'
                : 'Expert default: a value learned from your data' . ($evidence !== '' ? ' (' . $evidence . ')' : '')
                    . ' was not reliably better on past data (' . self::reason($row->verdict) . ').',
            LearnedStatus::THIN => 'Expert default: there is not enough data in your account yet to learn this. It is checked again every '
                . LearningRun::REFRESH_DAYS . ' days.',
            LearnedStatus::FAILED => $resolved->isLearned()
                ? 'Learned from your data' . ($evidence !== '' ? ' (' . $evidence . ')' : '') . '; the last check failed, so this value is kept for up to '
                    . Resolution::STALE_DAYS . ' days after it was learned while the check is tried again.'
                : 'Expert default: the last check failed and is tried again later.',
            default => 'Expert default.',
        } . $outOfTime;
    }

    /** @param array<string, mixed>|null $evidence */
    public static function evidenceText(?array $evidence): string
    {
        if ($evidence === null) {
            return '';
        }
        if (is_string($evidence['summary'] ?? null) && trim($evidence['summary']) !== '') {
            return trim($evidence['summary']);
        }
        if (is_int($evidence['count'] ?? null)) {
            return 'from ' . number_format($evidence['count']) . ' ' . ($evidence['count'] === 1 ? 'record' : 'records');
        }

        return '';
    }

    /** @param array<string, mixed>|null $verdict */
    public static function backtestText(?array $verdict): string
    {
        if ($verdict === null || !is_int($verdict['units'] ?? null) || $verdict['units'] < 1) {
            return '';
        }
        $units = $verdict['units'];
        $unit = is_string($verdict['unit'] ?? null) && $verdict['unit'] !== '' ? $verdict['unit'] : 'unit';
        $plural = $units === 1 || str_ends_with($unit, 's') ? $unit : $unit . 's';
        $text = 'on ' . number_format($units) . ' past ' . $plural;
        $lossDefault = $verdict['loss_default'] ?? null;
        $gain = $verdict['mean_gain'] ?? null;
        if ((is_int($lossDefault) || is_float($lossDefault)) && $lossDefault > 0 && (is_int($gain) || is_float($gain))) {
            $metric = is_string($verdict['metric'] ?? null) && $verdict['metric'] !== '' ? $verdict['metric'] : 'error';
            $pct = (int) round(100 * $gain / $lossDefault);

            return $text . ' its ' . $metric . ' was ' . $pct . '% lower than the expert default\'s';
        }

        return $text . ' it did better than the expert default';
    }

    /** @param array<string, mixed>|null $verdict */
    private static function reason(?array $verdict): string
    {
        return is_string($verdict['reason'] ?? null) ? $verdict['reason'] : 'no backtest';
    }

    /**
     * The account's own name for each subject (#27: each lookup carries the
     * account), null where the record is gone or is another account's.
     *
     * @param list<Subject> $subjects
     * @return array<string, ?string> by "kind:id"
     */
    private function names(int $userId, array $subjects): array
    {
        $sql = [
            'ppc_network' => 'SELECT ppc_network_id AS id, ppc_network_name AS name FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_id IN',
            'ppc_account' => 'SELECT ppc_account_id AS id, ppc_account_name AS name FROM 202_ppc_accounts WHERE user_id = ? AND ppc_account_id IN',
            'aff_campaign' => 'SELECT aff_campaign_id AS id, aff_campaign_name AS name FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_id IN',
            'landing_page' => 'SELECT landing_page_id AS id, landing_page_nickname AS name FROM 202_landing_pages WHERE user_id = ? AND landing_page_id IN',
        ];
        $ids = [];
        $names = [];
        foreach ($subjects as $s) {
            if ($s->kind === 'account') {
                $names['account:0'] = 'This account';
                continue;
            }
            $ids[$s->kind][$s->id] = $s->id;
        }
        foreach ($ids as $kind => $list) {
            if (!isset($sql[$kind])) {
                continue;
            }
            foreach (array_chunk(array_values($list), 500) as $chunk) {
                $stmt = $this->conn->prepareRead($sql[$kind] . ' (' . implode(', ', array_fill(0, count($chunk), '?')) . ')');
                $this->conn->bind($stmt, 'i' . str_repeat('i', count($chunk)), [$userId, ...$chunk]);
                foreach ($this->conn->fetchAll($stmt) as $r) {
                    $names[$kind . ':' . (int) $r['id']] = (string) $r['name'];
                }
            }
        }

        return $names;
    }
}
