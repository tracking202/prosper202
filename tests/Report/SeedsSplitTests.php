<?php

declare(strict_types=1);

namespace Tests\Report;

/**
 * Split tests with enough clicks to be called, written as the rollup leaves
 * them (202_dataengine) with the sales they made in the ledger. The class
 * using it also uses ScratchReportDatabase and owns the account's rows.
 */
trait SeedsSplitTests
{
    private static int $nextClick = 0;

    /**
     * $visitors clicks over the 20 days to yesterday, the first $sales of
     * them each with one sale of $payout.
     *
     * @param array<string, int> $on the columns that say which version the clicks reached
     * @param float $cost each click's; 0 is a click nobody gave a cost to
     */
    private static function arm(int $user, array $on, int $visitors, int $sales, float $payout, float $cost, string $currency = 'USD'): void
    {
        self::q("SET SESSION sql_mode=''");
        $start = time() - 21 * 86400;
        $clicks = [];
        $logs = [];
        for ($n = 0; $n < $visitors; $n++) {
            $id = ++self::$nextClick;
            // Sales are spread over the days, as the visitors are.
            $sold = $sales > 0 && intdiv($n * $sales, $visitors) !== intdiv(($n + 1) * $sales, $visitors);
            $at = $start + intdiv($n * 20 * 86400, max(1, $visitors));
            $income = $sold ? $payout : 0.0;
            $clicks[] = "($id, $user, $at, " . implode(', ', $on) . ', 1, ' . ($sold ? 1 : 0) . ", $income, $cost)";
            if ($sold) {
                $logs[] = "($id, 0, $income, $user, $at, $at, '', 0, '', 'swf-$id', " . self::str($currency) . ')';
            }
        }
        foreach (array_chunk($clicks, 1000) as $rows) {
            self::q('INSERT INTO 202_dataengine (click_id, user_id, click_time, ' . implode(', ', array_keys($on))
                . ', clicks, leads, income, cost) VALUES ' . implode(', ', $rows));
        }
        foreach (array_chunk($logs, 1000) as $rows) {
            self::q('INSERT INTO 202_conversion_logs (click_id, campaign_id, click_payout, user_id, click_time, conv_time,'
                . ' time_difference, pixel_type, user_agent, dedupe_key, currency) VALUES ' . implode(', ', $rows));
        }
        self::q(self::$strict);
    }

    /**
     * A redirector with one rule that every visitor matches, sent to URLs by weight.
     * Its split was set 30 days ago, before arm()'s clicks; null for a rule
     * from before that was recorded.
     *
     * @param array<string, int|string> $weights weight by URL
     * @return array{rotator: int, rule: int, to: array<string, int>} the destinations' ids by URL
     */
    private static function splitRule(int $user, array $weights, int $status = 1, ?int $setDaysAgo = 30): array
    {
        $rotator = self::insert("INSERT INTO 202_rotators SET public_id = 0, user_id = $user, name = 'swf redirector', default_url = 'https://default.example/'");
        self::q("UPDATE 202_rotators SET public_id = 700000 + id WHERE id = $rotator");
        $rule = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = $rotator, rule_name = 'swf split', status = $status, splittest = 1, position = 1, split_set_at = "
            . ($setDaysAgo === null ? 'NULL' : (string) (time() - $setDaysAgo * 86400)));
        self::row('202_rotator_rules_criteria', ['rotator_id' => $rotator, 'rule_id' => $rule, 'type' => 'country', 'statement' => 'is', 'value' => 'ALL']);
        $to = [];
        foreach ($weights as $url => $weight) {
            $to[$url] = self::insert("INSERT INTO 202_rotator_rules_redirects SET rule_id = $rule, redirect_url = " . self::str($url)
                . ', weight = ' . self::str((string) $weight) . ', name = ' . self::str((string) parse_url($url, PHP_URL_HOST)));
        }

        return ['rotator' => $rotator, 'rule' => $rule, 'to' => $to];
    }

    /** @return array<int, string> weight by destination id, as stored */
    private static function weights(int $rule): array
    {
        $out = [];
        foreach (self::$db->query("SELECT id, weight FROM 202_rotator_rules_redirects WHERE rule_id = $rule ORDER BY id") as $row) {
            $out[(int) $row['id']] = (string) $row['weight'];
        }

        return $out;
    }

    private static function removeSplitTests(int $user): void
    {
        self::q("DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules ru ON ru.id = rr.rule_id JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $user");
        self::q("DELETE rc FROM 202_rotator_rules_criteria rc JOIN 202_rotators ro ON ro.id = rc.rotator_id WHERE ro.user_id = $user");
        self::q("DELETE ru FROM 202_rotator_rules ru JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $user");
        foreach (['202_rotators', '202_landing_page_split_tests', '202_landing_pages', '202_aff_campaigns', '202_dataengine',
            '202_conversion_logs', '202_currency_changes', '202_spend_ledger', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = $user");
        }
    }
}
