<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterSettings;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * What a person sees is all that approving does: each write is proposed,
 * reviewed and applied over HTTP, the whole database is compared before and
 * after, and every difference has to be a value the review showed or one of
 * the effects it said in words. A write that would be refused says so, and
 * changes nothing.
 *
 * @group integration
 */
final class StagedChangeEffectsServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const USER = 3971;
    private const OTHER = 3972;

    /** Moved by any request or made for the record itself: no part of what is approved. */
    private const BOOKKEEPING = '/^(202_api_keys|202_api_key_activity|202_product_events|202_api_usage|202_users_log|202_attribution_audit|202_exchange_rates|202_deployment_secrets|202_audit_log)#'
        . '|^~\S+\.(updated_at|live_name|model_slug|current_version|recompute_requested_at|user_session_generation)$/';

    /** A row's columns the record makes for itself. */
    private const MADE = '/^(user_id|.*_time|.*_at|.*_id_public|public_id|model_slug|live_name|current_version|app_token|position|version|revision|metadata|ppc_variable_id|pixel_id)$/';

    /** Effect outside the record named (table#row or ~table#row.column) => the words that say it. */
    private const SAID = [
        '/^\+202_dirty_hours#/' => '/past clicks under the new|removed|left_pointing|payout is also converted/',
        '/^-202_notification_correction_urls#/' => '/correction_url|correction url/i',
        '/^~202_attribution_models#\d+\.is_default$/' => '/stops being it/',
        '/^~202_app_postbacks#/' => '/postbacks already received|app postbacks/',
        '/^\+202_goals#|^\+202_goal_versions#/' => '/a goal that counts its installs/',
        '/^~202_app_registrations#\d+\.app_token$/' => '/token in use now stops working/',
        '/^[+~]202_identity_keys#/' => '/key in use now stops working/',
        '/^-202_auth_keys#/' => '/signed out everywhere|soft delete/',
        '/^~202_aff_campaigns#\d+\.aff_campaign_(payout|currency|foreign_payout)$/' => '/payout is also converted/',
        '/^\+202_attribution_exports#/' => '/the model that is the default.*period is counted/',
        '/^~202_goals#\d+\.every_campaign_since$/' => '/counts on every campaign from the moment|counts from now on only/',
        '/^\+202_charts#/' => '/chart_time_range/',
        '/^~202_weekly_briefs#\d+\.next_at$/' => '/the first one on the next Monday morning/',
        '/^~202_rotator_rules#\d+\.split_set_at$/' => '/starts? (its split test )?over/',
        '/^~202_(customers|customer_aliases|subscriptions)#/' => '/Everything the customer merged in has/',
        '/^[+~]202_destination_deliveries#/' => '/destinations that are on|destination that (has|holds) the sale/',
        '/^[+~](202_conversion|202_click|202_dataengine|202_customer|202_revenue|202_goal_|202_ltv|202_notification|202_postback|202_app_event|202_attribution_pending)/' => '/added to its click|Goals the events reach|sale named is taken back/',
    ];

    public static function setUpBeforeClass(): void
    {
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServing();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        foreach ([
            ['202_goal_versions', 'goal_id', '202_goals', 'goal_id'],
            ['202_ppc_network_variables', 'ppc_network_id', '202_ppc_networks', 'ppc_network_id'],
            ['202_ppc_account_pixels', 'ppc_account_id', '202_ppc_accounts', 'ppc_account_id'],
            ['202_rotator_rules_criteria', 'rotator_id', '202_rotators', 'id'],
            ['202_rotator_rules', 'rotator_id', '202_rotators', 'id'],
        ] as [$part, $by, $whole, $id]) {
            self::q("DELETE p FROM $part p INNER JOIN $whole w ON w.$id = p.$by WHERE w.user_id IN ($users)");
        }
        self::q("DELETE FROM 202_app_postbacks WHERE app_id = 777777");
        $tables = self::requireScratch()->query("SELECT c.TABLE_NAME FROM information_schema.COLUMNS c INNER JOIN information_schema.TABLES t"
            . " ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'"
            . " WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'user_id'"
            . " ORDER BY c.TABLE_NAME = '202_users'");
        self::assertInstanceOf(\mysqli_result::class, $tables);
        foreach ($tables->fetch_all() as [$table]) {
            self::q("DELETE FROM `$table` WHERE user_id IN ($users)");
        }
    }

    /** @return array<string, array<string, array<string, ?string>>> every table's rows by primary key */
    private static function everything(): array
    {
        $db = self::requireScratch();
        $all = [];
        static $keys = [];
        if ($keys === []) {
            foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetch_all() as [$table]) {
                $keys[$table] = array_column($db->query("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'")->fetch_all(MYSQLI_ASSOC), 'Column_name');
            }
        }
        foreach ($keys as $table => $key) {
            $rows = $db->query("SELECT * FROM `$table`");
            while ($row = $rows->fetch_assoc()) {
                $id = $key === [] ? (string) ($row['click_id'] ?? md5(serialize($row))) : implode('/', array_map(static fn (string $c): string => (string) $row[$c], $key));
                $all[$table][$id] = $row;
            }
        }

        return $all;
    }

    /**
     * What approving did that the review did not show.
     *
     * @param array<string, mixed> $review
     * @return list<string>
     */
    private static function unsaid(array $before, array $after, array $review): array
    {
        $rows = array_column($review['changes'], null, 'field');
        $words = json_encode([$review['note'], $review['also'], $review['removed'], array_keys($rows)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $said = static function (string $effect) use ($words): bool {
            foreach (self::SAID as $what => $how) {
                if (preg_match($what, $effect) === 1 && preg_match($how, $words) === 1) {
                    return true;
                }
            }

            return preg_match(self::BOOKKEEPING, ltrim($effect, '+-~')) === 1 || preg_match(self::BOOKKEEPING, $effect) === 1;
        };
        $deletes = $review['removed'] !== [] || $review['also'] !== [];
        $unsaid = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $table) {
            foreach (($before[$table] ?? []) + ($after[$table] ?? []) as $id => $any) {
                $was = $before[$table][$id] ?? null;
                $is = $after[$table][$id] ?? null;
                if ($was === $is) {
                    continue;
                }
                if ($is === null) {
                    if (!$deletes && !self::partShown($table, $rows) && !$said("-$table#$id")) {
                        $unsaid[] = "removed $table#$id";
                    }
                    continue;
                }
                if ($was === null && $said("+$table#$id")) {
                    continue;
                }
                foreach ($is as $column => $value) {
                    if ($was !== null && $was[$column] === $value) {
                        continue;
                    }
                    if ($was === null && (in_array($value, [null, '', '0', '0.00', '0.00000', '{}', self::default($table, $column)], true) || preg_match(self::MADE, $column) === 1
                        || ($column === self::autoColumn($table)) || in_array($column, ['rotator_id', 'rule_id', 'goal_id', 'campaign_id', 'ppc_network_id', 'ppc_account_id'], true))) {
                        continue;
                    }
                    if (self::shown($rows, $column, $value) || self::partShown($table, $rows) || ($deletes && $was !== null) || $said("~$table#$id.$column")) {
                        continue;
                    }
                    $unsaid[] = "$table#$id.$column: " . var_export($was[$column] ?? null, true) . ' -> ' . var_export($value, true);
                }
            }
        }

        return $unsaid;
    }

    /** @param array<string, array<string, mixed>> $rows */
    private static function shown(array $rows, string $column, ?string $value): bool
    {
        $row = $rows[$column] ?? null;
        if ($column === 'name' && isset($rows['definition'])) {
            return str_contains((string) $rows['definition']['new'], (string) $value);
        }
        if (in_array($column, ['address', 'range_start', 'range_end', 'range_low', 'range_high', 'prefix_length', 'family'], true)) {
            return isset($rows['address']);
        }
        if ($column === 'repeat_window') {
            return ($row['new'] ?? null) === array_search((int) $value, ClickFilterSettings::WINDOWS, true);
        }
        if ($row === null) {
            return false;
        }
        $shown = $row['new'];
        if ($shown === null || $shown === '') {
            return in_array($value, [null, ''], true);
        }
        if (preg_match('/^.* \(#(\d+)\)$/Ds', $shown, $named) === 1) {
            $shown = $named[1];
        }
        if (in_array($shown, ['yes', 'no'], true)) {
            return $value === ($shown === 'yes' ? '1' : '0') || ($shown === 'no' && $value === null);
        }
        if (is_numeric($shown) && is_numeric($value)) {
            return abs((float) $shown - (float) $value) < 0.0000001;
        }
        if (in_array($shown[0], ['{', '['], true)) {
            return str_replace(['{}', '[]'], '', (string) json_encode(json_decode($shown))) === str_replace(['{}', '[]'], '', (string) json_encode(json_decode((string) $value)));
        }

        return $shown === $value;
    }

    /** A redirector's rules are shown whole, their rows in three tables. */
    private static function partShown(string $table, array $rows): bool
    {
        return match ($table) {
            '202_rotator_rules_criteria' => isset($rows['rules']) || isset($rows['criteria']),
            '202_rotator_rules_redirects' => isset($rows['rules']) || isset($rows['redirects']),
            '202_rotator_rules' => isset($rows['rules']),
            default => false,
        };
    }

    /** @return array<string, array<string, string|null>> */
    private static function columns(string $table): array
    {
        static $known = [];

        return $known[$table] ??= array_column(self::requireScratch()->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC), null, 'Field');
    }

    private static function default(string $table, string $column): ?string
    {
        return self::columns($table)[$column]['Default'];
    }

    private static function autoColumn(string $table): ?string
    {
        return array_key_first(array_filter(self::columns($table), static fn (array $column): bool => $column['Extra'] === 'auto_increment'));
    }

    private static function made(string $path, array $body, string $key, string $id): mixed
    {
        [$status, $answer, $raw] = self::api('POST', $path, $key, $body);
        self::assertContains($status, [200, 201], $path . ' ' . $raw . self::serverLog());

        return $answer['data'][$id];
    }

    public function testApprovingDoesOnlyWhatTheReviewSaid(): void
    {
        self::requireServed();
        self::cleanUp();
        $u = self::USER;
        $u2 = self::OTHER;
        self::served($u, 1);
        self::served($u2, 3);
        $k = self::key($u, null, 'all');
        $cat = self::made('/aff-networks', ['aff_network_name' => 'Sweeps'], $k, 'aff_network_id');
        $cat2 = self::made('/aff-networks', ['aff_network_name' => 'Finance'], $k, 'aff_network_id');
        $c = self::made('/campaigns', ['aff_campaign_name' => 'Spring', 'aff_campaign_url' => 'https://o.example/', 'aff_campaign_payout' => '9.5', 'aff_network_id' => $cat], $k, 'aff_campaign_id');
        $c2 = self::made('/campaigns', ['aff_campaign_name' => 'Autumn', 'aff_campaign_url' => 'https://a.example/', 'aff_campaign_payout' => '2', 'aff_network_id' => $cat], $k, 'aff_campaign_id');
        $src = self::made('/ppc-networks', ['ppc_network_name' => 'Search'], $k, 'ppc_network_id');
        $src2 = self::made('/ppc-networks', ['ppc_network_name' => 'Social'], $k, 'ppc_network_id');
        $acc = self::made('/ppc-accounts', ['ppc_account_name' => 'Main', 'ppc_network_id' => $src, 'ppc_account_default' => 1], $k, 'ppc_account_id');
        $acc2 = self::made('/ppc-accounts', ['ppc_account_name' => 'Second', 'ppc_network_id' => $src], $k, 'ppc_account_id');
        $var = self::made("/ppc-networks/$src/variables", ['name' => 'Placement', 'parameter' => 'placement', 'placeholder' => '{p}'], $k, 'ppc_variable_id');
        $pix = self::made("/ppc-accounts/$acc/pixels", ['pixel_type_id' => 4, 'pixel_code' => 'https://pixel.example/?c=[[c1]]', 'correction_url' => 'https://pixel.example/fix?tx=[[transaction_id]]&id=[[c1]]'], $k, 'pixel_id');
        $lp = self::made('/landing-pages', ['landing_page_nickname' => 'Page', 'landing_page_url' => 'https://lp.example/', 'aff_campaign_id' => $c], $k, 'landing_page_id');
        $lpA = self::made('/landing-pages', ['landing_page_nickname' => 'Adv', 'landing_page_url' => 'https://alp.example/', 'aff_campaign_id' => 0, 'landing_page_type' => 1], $k, 'landing_page_id');
        $ad = self::made('/text-ads', ['text_ad_name' => 'Ad', 'text_ad_headline' => 'H', 'text_ad_description' => 'D', 'text_ad_display_url' => 'x.example', 'aff_campaign_id' => $c], $k, 'text_ad_id');
        $trk = self::made('/trackers', ['aff_campaign_id' => $c, 'ppc_account_id' => $acc, 'click_cpc' => '0.5'], $k, 'tracker_id');
        $trk2 = self::made('/trackers', ['aff_campaign_id' => $c, 'ppc_account_id' => $acc, 'click_cpa' => '3'], $k, 'tracker_id');
        $fe = self::made('/forecast-events', ['event_name' => 'BF', 'event_date' => '2026-11-27'], $k, 'event_id');
        $rule = ['rule_name' => 'US', 'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'US']], 'redirects' => [['redirect_url' => 'https://us.example/', 'weight' => 100]]];
        $rot = self::made('/rotators', ['name' => 'Geo', 'default_url' => 'https://d.example/'], $k, 'id');
        $rules = self::made("/rotators/$rot/rules", $rule, $k, 'rules'); $rid = $rules[0]['id'];
        $rotB = self::made('/rotators', ['name' => 'B', 'default_url' => 'https://b.example/'], $k, 'id');
        self::made("/rotators/$rotB/rules", $rule, $k, 'rules');
        self::q("UPDATE 202_rotators SET default_url=NULL, auto_monetizer='true' WHERE id=$rotB");
        $def = ['name' => 'Signup', 'trigger' => ['event' => 'signup']];
        $goal = self::made('/goals', ['scope' => 'account', 'definition' => $def], $k, 'goal_id');
        $cg = self::made('/goals', ['scope' => 'campaign', 'scope_id' => $c, 'definition' => ['name' => 'Lead']+$def, 'payout' => '3'], $k, 'goal_id');
        $m1 = self::made('/attribution/models', ['model_name' => 'First', 'model_type' => 'first_touch', 'is_default' => true], $k, 'model_id');
        $td = self::made('/attribution/models', ['model_name' => 'Decay', 'model_type' => 'time_decay'], $k, 'model_id');
        $ios = self::made('/apps', ['platform' => 'ios', 'app_key' => '3961396139', 'app_name' => 'Fit'], $k, 'registration_id');
        $and = self::made('/apps', ['platform' => 'android', 'app_key' => 'com.example.fit', 'app_name' => 'FitA'], $k, 'registration_id');
        self::made("/rotators/$rot/rules", ['rule_name' => 'To records', 'criteria' => $rule['criteria'],
            'redirects' => [['redirect_campaign' => $c, 'weight' => 50], ['redirect_lp' => $lp, 'weight' => 50]]], $k, 'rules');
        self::q("SET SESSION sql_mode=''"); self::q("INSERT INTO 202_app_postbacks SET user_id=0, app_id=777777, registration_id=NULL, signature_state='development'") ;
        $ent = self::made("/users/$u/click-filter/entries", ['address' => '10.0.0.0/8', 'action' => 'filter', 'note' => 'office'], $k, 'entry_id');
        self::q("INSERT INTO 202_auth_keys SET user_id=$u2, auth_key='x'".", expires=".(time()+9999));
        $iosGoal = self::made('/goals', ['scope' => 'registration', 'scope_id' => $ios, 'definition' => ['name' => 'Trial', 'trigger' => ['event' => 'trial']]], $k, 'goal_id');
        $click = 39710001;
        self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = $u, aff_campaign_id = $c, ppc_account_id = $acc, click_cpc = 0, click_time = " . (time() - 60));
        self::q("INSERT INTO 202_destinations SET user_id = $u, type = 'google_ads', name = 'Search ads', enabled = 1, settings = '{}', credentials = '', created_at = 1, updated_at = 1");
        self::q("INSERT INTO 202_clicks SET click_id = $click + 1, user_id = $u, aff_campaign_id = $c, ppc_account_id = $acc, click_cpc = 0, click_time = " . (time() - 60));
        $sale = self::made('/conversions', ['click_id' => $click + 1, 'payout' => '20', 'transaction_id' => 'tx-0'], $k, 'conv_id');

        [$keep, $gone] = [self::made('/ltv/customers', ['customer_ref' => 'keep'], $k, 'customer_id'), self::made('/ltv/customers', ['customer_ref' => 'gone', 'email' => 'gone@example.com'], $k, 'customer_id')];
        [$coKeep, $coGone] = [self::made('/ltv/companies', ['name' => 'Kept Inc'], $k, 'company_id'), self::made('/ltv/companies', ['name' => 'Gone Inc'], $k, 'company_id')];
        [$status, , $raw] = self::api('PATCH', "/ltv/customers/$keep", $k, ['company' => 'Gone Inc']);
        self::assertSame(200, $status, $raw);
        self::made('/ltv/subscriptions', ['customer_id' => $gone, 'external_sub_id' => 's-1', 'amount' => '9.00', 'billing_interval' => 'month'], $k, 'subscription_id');
        $batch = self::made('/conversions/uploads', ['csv' => "subid,payout\n$click,3.5\n"], $k, 'batch_id');
        $plan = self::made('/reports/review-plans', ['name' => 'Weekly', 'target_mode' => 'cpa', 'target' => 40, 'checks' => [['check' => 'wasted_spend', 'cadence' => 'weekly']]], $k, 'id');

        $writes = [
            ['POST', '/campaigns', ['aff_campaign_name' => ' New ', 'aff_campaign_url' => 'n.example', 'aff_campaign_payout' => '1.239', 'aff_network_id' => $cat]],
            [
                'PUT',
                "/campaigns/$c",
                [
                    'aff_campaign_payout' => '7.999',
                    'aff_campaign_currency' => 'eur',
                    'aff_campaign_foreign_payout' => '7.4',
                    'aff_campaign_name' => ' X  ',
                    'aff_campaign_url' => 'plain.example',
                ],
            ],
            ['PUT', "/campaigns/$c", ['aff_network_id' => $cat2]],
            ['PUT', "/campaigns/$c", ['app_registration_id' => $and, 'attribution_model_id' => $m1]],
            ['PUT', "/campaigns/$c", ['app_registration_id' => 0, 'payout_mode' => 'accumulate', 'identity_signals' => '1', 'aff_campaign_rotate' => 1, 'aff_campaign_cloaking' => 1]],
            ['PUT', "/campaigns/$c", ['aff_campaign_payout' => '7.999', 'aff_campaign_name' => 'Same?']],
            ['POST', "/campaigns/$c/clone", []],
            ['POST', "/campaigns/$c2/clone", ['aff_campaign_name' => ' Copy ']],
            ['POST', '/aff-networks', ['aff_network_name' => 'Z']],
            ['PUT', "/aff-networks/$cat", ['aff_network_name' => 'Zed']],
            ['POST', '/ppc-networks', ['ppc_network_name' => 'Q']],
            ['PUT', "/ppc-networks/$src", ['ppc_network_platform' => 'chatgpt_ads']],
            ['PUT', "/ppc-networks/$src", ['ppc_network_platform' => 'openai']],
            ['POST', '/ppc-accounts', ['ppc_account_name' => 'Third', 'ppc_network_id' => $src, 'ppc_account_default' => 1]],
            ['PUT', "/ppc-accounts/$acc2", ['ppc_account_default' => 1]],
            ['PUT', "/ppc-accounts/$acc2", ['ppc_network_id' => $src2]],
            ['POST', "/ppc-networks/$src/variables", ['name' => ' V ', 'parameter' => 'v', 'placeholder' => '{v}']],
            ['PUT', "/ppc-networks/$src/variables/$var", ['name' => '  Site ']],
            ['POST', "/ppc-accounts/$acc/pixels", ['pixel_type_id' => 1, 'pixel_code' => ' https://p2.example/ ']],
            ['PUT', "/ppc-accounts/$acc/pixels/$pix", ['pixel_type_id' => 1]],
            ['POST', '/landing-pages', ['landing_page_nickname' => 'New', 'landing_page_url' => 'new.example/x', 'aff_campaign_id' => $c]],
            ['PUT', "/landing-pages/$lp", ['landing_page_url' => 'moved.example/', 'leave_behind_page_url' => 'lb.example']],
            ['PUT', "/landing-pages/$lp", ['landing_page_type' => 1]],
            ['PUT', "/landing-pages/$lp", ['aff_campaign_id' => $c2, 'landing_page_type' => 0]],
            ['POST', '/text-ads', ['text_ad_name' => 'N', 'text_ad_headline' => 'H', 'text_ad_description' => 'D', 'text_ad_display_url' => 'x', 'aff_campaign_id' => $c]],
            ['PUT', "/text-ads/$ad", ['text_ad_type' => 1, 'landing_page_id' => $lpA]],
            ['POST', '/trackers', ['aff_campaign_id' => $c, 'ppc_account_id' => $acc]],
            ['PUT', "/trackers/$trk", ['click_cpa' => 0]],
            ['PUT', "/trackers/$trk2", ['click_cpc' => '0']],
            ['PUT', "/trackers/$trk", ['click_cpc' => '0.123456789']],
            ['PUT', "/trackers/$trk", ['landing_page_id' => $lp, 'text_ad_id' => $ad, 'click_cloaking' => '1']],
            ['PUT', "/trackers/$trk", ['rotator_id' => $rot, 'aff_campaign_id' => 0, 'tracker_id_public' => '12345']],
            ['POST', '/forecast-events', ['event_name' => 'E', 'event_date' => '2026-12-01']],
            ['PUT', "/forecast-events/$fe", ['recurrence' => 'yearly', 'expected_impact_pct' => '12.345']],
            ['POST', '/rotators', ['name' => ' R ', 'default_url' => ' https://r.example/ ', 'rules' => [$rule], 'public_id' => 4242]],
            ['PUT', "/rotators/$rot", ['default_campaign' => $c]],
            ['PUT', "/rotators/$rot", ['default_campaign' => 0]],
            ['PUT', "/rotators/$rotB", ['default_campaign' => $c]],
            ['POST', "/rotators/$rot/rules", ['rule_name' => 'CA', 'criteria' => [['type' => 'country', 'value' => 'ca']], 'redirects' => [['redirect_campaign' => $c]]]],
            ['PUT', "/rotators/$rot/rules/$rid", ['redirects' => [['redirect_url' => 'https://a.example/'], ['redirect_url' => 'https://b.example/', 'weight' => 50]]]],
            ['PUT', "/rotators/$rot/rules/$rid", ['redirects' => [['redirect_url' => 'https://a.example/', 'weight' => 60], ['redirect_url' => 'https://b.example/', 'weight' => 40]]]],
            ['PUT', "/rotators/$rot/rules/$rid", ['splittest' => 1, 'status' => 0]],
            ['PUT', "/rotators/$rot/rules", ['rules' => [['id' => $rid, 'rule_name' => 'Kept'] + $rule]]],
            ['PUT', "/rotators/$rot/rules", ['rules' => [$rule], 'default_lp' => $lp, 'name' => 'Renamed']],
            ['POST', '/goals', ['scope' => 'campaign', 'scope_id' => $c, 'definition' => ['name' => 'Buy', 'trigger' => ['event' => 'buy']], 'payout' => '5']],
            ['POST', '/goals', ['scope' => 'account', 'definition' => ['name' => 'Buy2', 'trigger' => ['event' => 'buy']]]],
            ['PUT', "/goals/$goal", ['definition' => ['name' => 'Signup2', 'trigger' => ['event' => 'signup']]]],
            ['PUT', "/goals/$goal/campaigns/$c", ['payout' => '4']],
            ['PUT', "/goals/$goal/campaigns/$c", ['payable' => false]],
            ['PUT', "/goals/$goal/every-campaign", []],
            ['DELETE', "/goals/$goal/every-campaign", null],
            ['DELETE', "/goals/$goal/campaigns/$c", null],
            ['POST', "/goals/$goal/reevaluation", []],
            ['DELETE', "/goals/$cg", null],
            ['POST', '/attribution/models', ['model_name' => 'Lin', 'model_type' => 'linear', 'is_default' => true]],
            ['PUT', "/attribution/models/$m1", ['is_default' => true]],
            ['PUT', "/attribution/models/$td", ['model_type' => 'linear']],
            ['PUT', "/attribution/models/$td", ['model_name' => 'Other', 'lookback_days' => 7]],
            ['DELETE', "/attribution/models/$td", null],
            ['POST', '/attribution/exports', ['group_by' => 'campaign', 'period' => 'last7']],
            ['POST', '/apps', ['platform' => 'ios', 'app_key' => '777777', 'app_name' => 'Claimer', 'accept_test_signals' => 1]],
            ['POST', '/apps', ['store_link' => 'https://play.google.com/store/apps/details?id=com.example.two', 'app_name' => 'Two']],
            ['PUT', "/apps/$ios", ['accept_test_signals' => 1]],
            ['PUT', "/apps/$and", ['attribution_window_days' => 3]],
            ['POST', "/apps/$and/app-token/rotate", []],
            ['POST', '/apps/skan-encodings', ['registration_id' => $ios, 'fine_value' => 3, 'event_name' => 'x', 'postback_sequence_index' => 0, 'revenue' => '1']],
            ['DELETE', "/apps/$and", null],
            ['POST', '/users', ['user_name' => 'newuser', 'user_email' => 'n@example.com']],
            ['PUT', "/users/$u2", ['user_fname' => ' Ann ', 'user_email' => 'ann2@example.com']],
            ['PUT', "/users/$u2", ['user_active' => 0]],
            ['PUT', "/users/$u2", ['user_active' => 1, 'user_timezone' => 'America/New_York']],
            ['PUT', "/users/$u", ['user_email' => 'me2@example.com']],
            ['POST', "/users/$u2/roles", ['role_id' => 5]],
            ['POST', "/users/$u2/roles", ['role_id' => 4]],
            ['DELETE', "/users/$u2/roles/5", null],
            ['POST', "/users/$u/identity-key/rotate", []],
            ['PUT', "/users/$u/preferences", ['user_account_currency' => 'usd', 'user_pref_limit' => '25', 'chart_time_range' => 'hours']],
            ['PUT', "/users/$u/preferences", ['user_tracking_domain' => ' T.example.com ', 'user_ltv_score_weights' => 'recency:10', 'user_ltv_personalization_fields' => ' first_name , first_name']],
            ['PUT', "/users/$u/alert-settings", ['enabled' => false, 'gap_multiple' => '4.256', 'min_conversions' => '7', 'daily_cost_cap' => '12.345']],
            ['PUT', "/users/$u/alert-settings", ['notify_email' => 'maybe']],
            ['PUT', "/users/$u/weekly-brief", ['enabled' => true]],
            ['PUT', "/users/$u/click-filter", ['repeat_window' => '7d', 'repeat_visits' => 'filter']],
            ['POST', "/users/$u/click-filter/entries", ['address' => '192.168.1.77/16', 'action' => 'filter']],
            ['PUT', "/users/$u/click-filter/entries/$ent", ['address' => '10.1.2.3/8', 'action' => 'allow']],
            ['POST', '/apps/skan-encodings', ['registration_id' => $ios, 'fine_value' => 3, 'goal_id' => $iosGoal, 'revenue_override' => '1.234567']],
            ['POST', '/apps/skan-encodings', ['registration_id' => $ios, 'fine_value' => 3, 'goal_id' => $iosGoal, 'revenue_override' => '1.50']],
            ['PUT', "/users/$u/click-filter", ['repeat_window' => '7d', 'repeat_visits' => false]],
            ['PUT', "/users/$u/preferences", ['user_tracking_domain' => ' T.example.com ', 'user_ltv_personalization_fields' => ' first_name , first_name']],
            ['POST', "/users/$u2/roles", ['role_id' => 6]],
            ['POST', '/conversions', ['click_id' => $click, 'payout' => '12.345678', 'transaction_id' => 'tx-1']],
            ['POST', '/conversions', ['click_id' => $click + 1, 'payout' => '5', 'transaction_id' => 'tx-0', 'status' => 'reversed']],
            ['DELETE', "/conversions/$sale", null],
            ['POST', '/events', ['click_id' => $click, 'events' => [['event_id' => 'e-1', 'name' => 'signup']]]],
            ['DELETE', "/users/$u/click-filter/entries/$ent", null],
            ['PUT', '/ltv/offer-pools', ['revision' => 0, 'policy' => ['pools' => [['id' => 'shop', 'name' => 'Shop'], ['id' => 'club', 'name' => 'Club']], 'offers' => [['campaign' => $c]]]]],
            ['PUT', '/ltv/offer-pools', ['revision' => 1, 'policy' => ['pools' => [['id' => 'shop', 'name' => 'Shop']], 'offers' => []]]],
            ['PUT', '/ltv/offer-pools', ['revision' => 2, 'policy' => ['pools' => [], 'offers' => []]]],
            ['POST', "/ltv/customers/$keep/merge", ['source_customer_id' => $gone]],
            ['POST', "/ltv/companies/$coKeep/merge", ['source_company_id' => $coGone]],
            ['POST', "/conversions/uploads/$batch/undo", []],
            ['DELETE', "/reports/review-plans/$plan", null],
            ['DELETE', "/ppc-accounts/$acc/pixels/$pix", null],
            ['DELETE', "/ppc-networks/$src/variables/$var", null],
            ['DELETE', "/rotators/$rotB", null],
            ['DELETE', "/trackers/$trk2", null],
            ['DELETE', "/text-ads/$ad", null],
            ['DELETE', "/landing-pages/$lp", null],
            ['DELETE', "/ppc-accounts/$acc2", null],
            ['DELETE', "/ppc-networks/$src", null],
            ['DELETE', "/aff-networks/$cat", null],
            ['DELETE', "/campaigns/$c", null],
            ['DELETE', "/forecast-events/$fe", null],
            ['DELETE', "/users/$u2", null],
        ];
        $wrong = [];
        $applied = 0;
        $restarts = 0;
        foreach ($writes as [$method, $path, $body]) {
            $what = "$method $path " . json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            [$status, $answer, $raw] = self::api($method, $path . '?staged=1', $k, $body);
            self::assertSame(202, $status, "$what\n$raw" . self::serverLog());
            $id = (string) $answer['data']['change_id'];
            // Long ago, so a split test that starts over is seen however soon the write follows.
            self::q("UPDATE 202_rotator_rules SET split_set_at = 1 WHERE rotator_id IN ($rot, $rotB)");
            $before = self::everything(); // before the review is read: that writes nothing either
            [$status, $answer, $raw] = self::api('GET', "/staged-changes/$id/review", $k);
            self::assertSame(200, $status, "$what\n$raw" . self::serverLog());
            $review = $answer['data']['review'];
            [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", $k, ['shown' => $answer['data']['shown']]);
            self::assertLessThan(500, $status, "$what\n$raw" . self::serverLog());
            if (($review['refused'] !== null) !== ($status !== 200)) {
                $wrong[] = "$what: answered $status, the review said: " . $review['refused'] . ' ' . $raw;
            }
            $applied += $status === 200 ? 1 : 0;
            $after = self::everything();
            $times = static fn (array $all): array => array_column($all['202_rotator_rules'], 'split_set_at', 'id');
            $kept = array_intersect_key($times($after), $times($before));
            $restarts += array_diff_assoc($kept, $times($before)) === [] ? 0 : 1;
            foreach (self::unsaid($before, $after, $status === 200 ? $review : ['changes' => [], 'note' => '', 'also' => [], 'removed' => []]) as $effect) {
                $wrong[] = "$what: $effect";
            }
        }
        self::assertSame([], $wrong, 'approving did what the review did not say');
        self::assertGreaterThan(80, $applied);
        self::assertGreaterThanOrEqual(4, $restarts, 'writes that start a split test over');

        // Applied, this one asks the exchange rate service, which no test reaches.
        [$status, $answer, $raw] = self::api('PUT', "/users/$u/preferences?staged=1", $k, ['user_account_currency' => 'EUR']);
        self::assertSame(202, $status, $raw);
        [$status, $answer, $raw] = self::api('GET', '/staged-changes/' . $answer['data']['change_id'] . '/review', $k);
        self::assertSame(200, $status, $raw);
        self::assertStringContainsString("Every campaign's payout is also converted", (string) $answer['data']['review']['note']);
        self::assertStringContainsString('Target Bids are cleared', (string) $answer['data']['review']['note']);
    }

    /** A plan rounds as the column does, so each decimal field says its column's places. */
    public function testEveryDecimalFieldRoundsAsItsColumn(): void
    {
        self::requireServed();
        $seen = 0;
        foreach (glob(dirname(__DIR__, 3) . '/api/v3/Controllers/*.php') ?: [] as $file) {
            preg_match_all("/'(\\w+)'\\s*=> \\['type' => 'd', (?!'value')(?:'scale' => (\\d+))?/", (string) file_get_contents($file), $fields, PREG_SET_ORDER);
            foreach ($fields as $field) {
                $column = self::requireScratch()->query("SELECT DISTINCT NUMERIC_SCALE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'decimal' AND COLUMN_NAME = " . self::str($field[1]))->fetch_all();
                self::assertContains([$field[2] ?? 'none'], array_map(static fn (array $r): array => [(string) $r[0]], $column), basename($file) . ' ' . $field[1]);
                $seen++;
            }
        }
        self::assertGreaterThan(5, $seen);
    }

    /** What an approval compared is what it writes over: a second one in the account waits, then is refused. */
    public function testApprovalsTakeTurns(): void
    {
        self::requireServed();
        self::cleanUp();
        self::served(self::USER, 1);
        $key = self::key(self::USER, null, 'all');
        $id = self::made('/aff-networks', ['aff_network_name' => 'Sweeps'], $key, 'aff_network_id');
        [, $answer] = self::api('PUT', "/aff-networks/$id?staged=1", $key, ['aff_network_name' => 'Zed']);
        $change = $answer['data']['change_id'];
        [, $review] = self::api('GET', "/staged-changes/$change/review", $key);
        $shown = ['shown' => $review['data']['shown']];
        $lock = "CONCAT('p202_apply_', MD5(DATABASE()))";
        $db = self::requireScratch();
        self::assertSame('1', (string) $db->query("SELECT GET_LOCK($lock, 0)")->fetch_row()[0]);
        try {
            [$status, , $raw] = self::api('POST', "/staged-changes/$change/apply", $key, $shown);
        } finally {
            $db->query("SELECT RELEASE_LOCK($lock)");
        }
        self::assertSame(409, $status, $raw);
        self::assertStringContainsString('Nothing was applied', $raw);
        self::assertSame('Sweeps', self::api('GET', "/aff-networks/$id", $key)[1]['data']['aff_network_name']);
        [$status, , $raw] = self::api('POST', "/staged-changes/$change/apply", $key, $shown);
        self::assertSame(200, $status, 'it stayed staged: ' . $raw);
        self::assertSame('1', (string) $db->query("SELECT IS_FREE_LOCK($lock)")->fetch_row()[0]);
    }
}
