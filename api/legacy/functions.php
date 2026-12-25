<?php

declare(strict_types=1);

// The report helpers GET /api/v1/reports/ and /api/v2/reports/ share, loaded
// by each version's functions.php. Declared here only: DuplicateGlobalFunctionTest.

/**
 * $a / $b times $scale, rounded; 0 when $b is zero or not a number. The
 * reports divided with @round($a / $b): since PHP 8 a zero divisor throws
 * DivisionByZeroError, which @ does not silence, so a row with no clicks
 * or no cost answered 500.
 */
function legacy_api_ratio(mixed $a, mixed $b, int $precision = 0, int|float $scale = 1): float
{
    $num = is_numeric($a) ? (float) $a : 0.0;
    $den = is_numeric($b) ? (float) $b : 0.0;

    return $den == 0.0 ? 0.0 : round($num / $den * $scale, $precision);
}

/**
 * What a lead of these clicks paid: their income a lead, the payout of every
 * other report. With no lead, what one would pay, where those answer 0: the
 * average payout of the clicks that went to a campaign ($payouts, their sum,
 * over $sent of them). To the column's five places, printed at two.
 */
function legacy_api_payout(mixed $income, mixed $leads, mixed $payouts, mixed $sent): float
{
    return (float) $leads > 0 ? legacy_api_ratio($income, $leads, 5) : legacy_api_ratio($payouts, $sent, 5);
}

/**
 * A report row that says what it earned in currencies other than the
 * account's, from ClickCurrencies' columns in $sums; $row as it is when that
 * is nothing. Its payout, EPC, net and ROI are null when it earned an amount
 * in one: nothing converts it.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $sums
 * @return array<string, mixed>
 */
function legacy_api_with_currencies(array $row, array $sums): array
{
    $others = \Prosper202\DataEngine\ClickCurrencies::others($sums);
    if ($others === []) {
        return $row;
    }
    if (\Prosper202\DataEngine\ClickCurrencies::hasMoney($others)) {
        $row = array_merge($row, ['payout' => null, 'epc' => null, 'net' => null, 'roi' => null]);
    }

    return $row + ['other_currencies' => $others];
}

/**
 * One report for a key's user. The versions answer different sets of types:
 * v1 also answers the WordPress plugin's (wtkeywords, and the landing-page
 * feed and writes, whose handlers are api/v1/functions.php's), which v2 never
 * has.
 */
function runReports($db, $vars, $user, $timezone, string $version): array
{
    // As every other reader of the column (CLAUDE.md #29): a name PHP lists,
    // else UTC. A raw value PHP refused left the server's own zone in force.
    date_default_timezone_set(\Prosper202\Report\AccountZone::normalize(is_string($timezone) ? $timezone : null));
    $c1 = null;
    $c2 = null;
    $c3 = null;
    $c4 = null;
    $cid = null;

    $report_types = match ($version) {
        'v1' => [
            'keywords', 'wtkeywords', 'text_ads', 'referers', 'ips', 'countries', 'cities', 'carriers', 'landing_pages',
            'get_data_for_wp', 'wp_create_lp', 'wp_update_lp',
        ],
        'v2' => ['keywords', 'text_ads', 'referers', 'ips', 'countries', 'cities', 'carriers', 'landing_pages'],
        default => throw new InvalidArgumentException("runReports(): no legacy API version '$version'"),
    };

    if (in_array($vars['type'], $report_types)) {
        // A list (c1[]=x) is no value to filter by: refused, not read as none.
        foreach (['c1', 'c2', 'c3', 'c4'] as $variable) {
            if (isset($vars[$variable]) && !is_scalar($vars[$variable])) {
                echo legacy_api_json(['msg' => "$variable takes one value", 'error' => true, 'status' => 400]);
                die();
            }
        }

        if (isset($vars['c1'])) {
            $c1 = $vars['c1'];
        }

        if (isset($vars['c2'])) {
            $c2 = $vars['c2'];
        }

        if (isset($vars['c3'])) {
            $c3 = $vars['c3'];
        }

        if (isset($vars['c4'])) {
            $c4 = $vars['c4'];
        }


        // No cid, an empty one or 0 is every campaign. Anything else is one
        // of the account's campaigns by its id exactly: `> 0` let -1 through
        // as every campaign, and MySQL read 12abc and 012 as campaign 12.
        $cidSent = $vars['cid'] ?? null;
        $cidText = is_scalar($cidSent) ? (string) $cidSent : null;
        if ($cidSent !== null && $cidText !== '' && $cidText !== '0') {
            if ($cidText === null || !ctype_digit($cidText) || $cidText[0] === '0') {
                echo legacy_api_json(['msg' => 'Campaign not found', 'error' => true, 'status' => 404]);
                die();
            }
            if (getCampaignID($db, $cidText, $user)) {
                $cid = $cidText;
            }
        }

        // Both dates or neither: neither is today, and one alone is refused below.
        $dateFromSent = $vars['date_from'] ?? null;
        $dateToSent = $vars['date_to'] ?? null;
        if ($dateFromSent != null || $dateToSent != null) {
            if (!validateDate($dateFromSent) || !validateDate($dateToSent)) {
                echo legacy_api_json(['msg' => 'Wrong date format', 'error' => true, 'status' => 404]);
                die();
            }

            $timestamps = getTimestamp($dateFromSent, $dateToSent);
            $date_from = $timestamps['from'];
            $date_to = $timestamps['to'];
        } else {
            $date_from = mktime(0, 0, 0, (int)date('m', time()), (int)date('d', time()), (int)date('Y', time()));
            $date_to = mktime(23, 59, 59, (int)date('m', time()), (int)date('d', time()), (int)date('Y', time()));
        }

        $window = [$user, $date_from, $date_to, $cid, $c1, $c2, $c3, $c4];
        switch ($vars['type']) {
            case 'keywords':
                return legacy_api_report($db, "keywords", "keyword_id", "keyword", ...$window);
            case 'wtkeywords':
                return legacy_api_report($db, "wtkeywords", "keyword_id", "keyword", ...$window);

            case 'text_ads':
                return legacy_api_report($db, "text_ads", "text_ad_id", "text_ad_name", ...$window);

            case 'referers':
                return legacy_api_report($db, "referers", "site_domain_id", "referer", ...$window);

            case 'ips':
                return legacy_api_report($db, "ips", "ip_id", "ip_address", ...$window);

            case 'countries':
                return legacy_api_report($db, "locations_country", "country_id", "country_name", ...$window);

            case 'cities':
                return legacy_api_report($db, "locations_city", "city_id", "city_name", ...$window);

            case 'carriers':
                return legacy_api_report($db, "locations_isp", "isp_id", "isp_name", ...$window);

            case 'landing_pages':
                return legacy_api_report($db, "landing_pages", "landing_page_id", "landing_page", ...$window);

            case 'get_data_for_wp':
                return getDataForWP($db, $user);

            case 'wp_create_lp':
                return legacy_audited_write($db, $vars, (int) $user, $version, static fn (mysqli $audited): array => wpCreateLp($audited, $user));

            case 'wp_update_lp':
                return legacy_audited_write($db, $vars, (int) $user, $version, static fn (mysqli $audited): array => wpUpdateLp($audited, $user));
            default:
                return [];
        }
    } else {
        return ['msg' => 'Not allowed report type', 'error' => true, 'status' => 404];
    }
}

/**
 * The table a report groups by, joined as `2l` on the click's id for it.
 * Each is written out: the name used to be built from the report type
 * (`202_{$type}`), so no reader could tell which tables a report reads. A
 * text ad is an account's own record, joined only within the click's account
 * (CLAUDE.md #27): a click naming another account's ad reads as naming none,
 * and is counted in the "[no text ad]" row.
 */
function reportDimensionJoin(string $type): string
{
    return match ($type) {
        'keywords', 'wtkeywords' => " LEFT OUTER JOIN 202_keywords AS 2l ON (2l.keyword_id = 2ca.keyword_id)",
        'text_ads' => " LEFT OUTER JOIN 202_text_ads AS 2l"
            . " ON (2l.text_ad_id = 2ca.text_ad_id AND 2l.user_id = 2c.user_id)",
        'ips' => " LEFT OUTER JOIN 202_ips AS 2l ON (2l.ip_id = 2ca.ip_id)",
        'locations_country' => " LEFT OUTER JOIN 202_locations_country AS 2l ON (2l.country_id = 2ca.country_id)",
        'locations_city' => " LEFT OUTER JOIN 202_locations_city AS 2l ON (2l.city_id = 2ca.city_id)",
        'locations_isp' => " LEFT OUTER JOIN 202_locations_isp AS 2l ON (2l.isp_id = 2ca.isp_id)",
        default => throw new InvalidArgumentException("reportQuery(): no report type '$type'"),
    };
}

/**
 * A write of this API, on a connection that keeps the audit log. One whose
 * line cannot be stored is undone and answered as a failed one.
 *
 * @param array<string, mixed> $vars
 * @param callable(mysqli): array<string, mixed> $write
 * @return array<string, mixed>
 */
function legacy_audited_write(mysqli $db, array $vars, int $user, string $version, callable $write): array
{
    try {
        $key = is_string($vars['apikey'] ?? null) ? $vars['apikey'] : '';

        return $write(\Prosper202\Audit\AuditTrail::watched($db, new \Prosper202\Audit\AuditContext(
            \Prosper202\Audit\AuditContext::API_KEY,
            $user,
            $user,
            $key === '' ? '' : \Prosper202\Conversion\Ledger\SourceRef::apiKey($key),
            'api_' . $version,
            '/api/' . $version . '/reports'
        )));
    } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception | \RuntimeException $e) {
        error_log('Legacy API: a write was not made: ' . $e->getMessage());

        return legacy_api_database_error($db);
    }
}

/**
 * A report statement the server refused: logged for the operator, and
 * answered as the API's error envelope rather than an HTML error page, under
 * the status the envelope names, which a client reads before the body. While
 * the database's schema is not this code's version (the files deployed, the
 * upgrade not run) the answer is a 503 naming the upgrade. $failure is what
 * a transaction threw: its rollback has cleared the handle's own error.
 *
 * @return array{msg: string, error: true, status: int}
 */
function legacy_api_database_error(mysqli $db, ?\RuntimeException $failure = null): array
{
    // Without the values the server's words repeat (the statements quote c1-c4).
    [$errno, $error] = $failure === null ? [$db->errno, $db->error] : [(int) $failure->getCode(), $failure->getMessage()];
    error_log('Legacy report API: a report query failed: ' . $errno . ' ' . p202FailedQueryMessage($errno, $error));
    require_once dirname(__DIR__, 2) . '/202-config/version.php';
    $pending = \Prosper202\Database\SchemaVersion::pendingUpgrade($db, PROSPER202_VERSION);
    $status = $pending !== null ? 503 : 500;
    if (!headers_sent()) {
        http_response_code($status);
    }

    return ['msg' => $pending ?? 'Database error', 'error' => true, 'status' => $status];
}

/** reportQuery()'s answer, every statement of it read at one moment: the currencies are read before the sums they are kept apart in. */
function legacy_api_report(mysqli $db, mixed ...$report): array
{
    try {
        return (new \Prosper202\Database\Connection($db))->atOneMoment(static fn (): array => reportQuery($db, ...$report));
    } catch (\Prosper202\Database\Exceptions\QueryException) {
        return legacy_api_database_error($db);
    }
}

function reportQuery(
    $db,
    $type,
    $id,
    $name,
    $user,
    $date_from,
    $date_to,
    $cid = null,
    $c1 = null,
    $c2 = null,
    $c3 = null,
    $c4 = null
): array {

    $date = [
            'date_from' => date('m/d/Y', $date_from),
            'date_to' => date('m/d/Y', $date_to),
            'time_zone' => date_default_timezone_get()
    ];

    $data = [];
    $total_clicks = 0;
    $total_click_throughs = 0;
    $total_ctr_ratio = 0;
    $total_cost = 0.0;
    $total_avg_cpc = 0.0;
    $total_leads = 0;
    $total_su_ratio = 0.0;
    $total_payout = 0.0;
    $total_payouts = 0.0;
    $total_sent = 0;
    $total_income = 0.0;
    $total_epc = 0.0;
    $total_net = 0.0;
    $total_roi = 0.0;

    // The timestamps are ints from mktime(), and cid and c1-c4 are null when
    // not asked for: under strict types real_escape_string() threw on each,
    // and every report request answered 500.
    $mysql['user_id'] = (int) $user;
    $select_id = $db->real_escape_string((string) $id);
    $mysql['date_from'] = (int) $date_from;
    $mysql['date_to'] = (int) $date_to;
    $mysql['aff_campaign_id'] = $db->real_escape_string(is_scalar($cid) ? (string) $cid : '');
    $mysql['c1'] = $db->real_escape_string(is_scalar($c1) ? (string) $c1 : '');
    $mysql['c2'] = $db->real_escape_string(is_scalar($c2) ? (string) $c2 : '');
    $mysql['c3'] = $db->real_escape_string(is_scalar($c3) ? (string) $c3 : '');
    $mysql['c4'] = $db->real_escape_string(is_scalar($c4) ? (string) $c4 : '');

    // The dimension's columns alone: a click's own would be any one click's of the group.
    $report_sql = "SELECT 2l.*
				FROM   	202_clicks AS 2c
				LEFT OUTER JOIN 202_clicks_advance AS 2ca ON (2ca.click_id = 2c.click_id)";

    //If referers report type
    if ($type == "referers") {
        $report_sql .= "
						LEFT OUTER JOIN 202_clicks_site AS 2cs ON (2cs.click_id = 2c.click_id)
						LEFT OUTER JOIN 202_site_urls AS 2su ON (2cs.click_referer_site_url_id = 2su.site_url_id)
						LEFT OUTER JOIN 202_site_domains AS 2l ON (2l.site_domain_id = 2su.site_domain_id)";
        //If landing pages report type
    } elseif ($type == "landing_pages") {
        $report_sql .= " LEFT OUTER JOIN 202_clicks_site AS 2cs ON (2cs.click_id = 2c.click_id)"
            . " LEFT OUTER JOIN 202_landing_pages AS 2l"
            . " ON (2l.landing_page_id = 2c.landing_page_id AND 2l.user_id = 2c.user_id)";
    } else {
        //If any other report type
        $report_sql .= reportDimensionJoin($type);
    }

    //If any of C1-C4 variables are set
    // A value is a filter even when it is "0"; only an empty one is none.
    if ($mysql['c1'] !== '' || $mysql['c2'] !== '' || $mysql['c3'] !== '' || $mysql['c4'] !== '') {
        $report_sql .= "LEFT OUTER JOIN 202_clicks_tracking AS 2cv ON (2cv.click_id = 2c.click_id)";

        if ($mysql['c1'] !== '') {
            $report_sql .= "LEFT OUTER JOIN 202_tracking_c1 AS 2c1 ON (2c1.c1_id = 2cv.c1_id)";
        }

        if ($mysql['c2'] !== '') {
            $report_sql .= "LEFT OUTER JOIN 202_tracking_c2 AS 2c2 ON (2c2.c2_id = 2cv.c2_id)";
        }

        if ($mysql['c3'] !== '') {
            $report_sql .= "LEFT OUTER JOIN 202_tracking_c3 AS 2c3 ON (2c3.c3_id = 2cv.c3_id)";
        }

        if ($mysql['c4'] !== '') {
            $report_sql .= "LEFT OUTER JOIN 202_tracking_c4 AS 2c4 ON (2c4.c4_id = 2cv.c4_id)";
        }
    }

    // A click re-clicked through the redirector is one click, its latest
    // visit's: the groups listed and the figures counted read that row.
    $latest = " AND " . \Prosper202\Click\LatestVisit::isLatest('2c');
    $report_sql .= " WHERE 2c.user_id='" . $mysql['user_id'] . "'"
        . " AND click_time >= " . $mysql['date_from'] . " AND click_time <= " . $mysql['date_to'] . $latest;

    //If C variables are set
    if ($mysql['c1'] !== '') {
        $report_sql .= " AND 2c1.c1='" . $mysql['c1'] . "'";
    }
    if ($mysql['c2'] !== '') {
        $report_sql .= " AND 2c2.c2='" . $mysql['c2'] . "'";
    }
    if ($mysql['c3'] !== '') {
        $report_sql .= " AND 2c3.c3='" . $mysql['c3'] . "'";
    }
    if ($mysql['c4'] !== '') {
        $report_sql .= " AND 2c4.c4='" . $mysql['c4'] . "'";
    }

    //If CID variable set
    if ($mysql['aff_campaign_id'] !== '') {
        $report_sql .= " AND 2c.aff_campaign_id='" . $mysql['aff_campaign_id'] . "'";
    }

    //If ISP/Carriers report type
    if ($type == "locations_isp") {
        $report_sql .= " AND 2ca.$select_id >= 1";
    }

    //WT hack for keyword report type
    if ($type == "wtkeywords") {
        $report_sql .= " AND 2l.keyword LIKE 'WT%'";
    }

    //If landing pages report type
    if ($type == "landing_pages") {
        $report_sql .= " GROUP BY 2c.landing_page_id";
    } else {
        $report_sql .= " GROUP BY 2l.$select_id";
    }

    $report_result = $db->query($report_sql);
    if ($report_result === false) {
        return legacy_api_database_error($db);
    }
    $rows = $report_result->num_rows;
    // Income in other currencies than the account's is apart, as on every
    // report: listed as other_currencies, and never added to it.
    $currencies = null;
    $total_others = [];
    if ($rows > 0) {
        try {
            $conn = new \Prosper202\Database\Connection($db);
            $currencies = \Prosper202\DataEngine\ClickCurrencies::forReport(
                $conn,
                $mysql['user_id'],
                \Prosper202\Conversion\Ledger\RowCurrency::ofAccount($conn, $mysql['user_id']),
                $mysql['date_from'],
                $mysql['date_to'],
                \Prosper202\DataEngine\ShowRows::plain(),
                '2c',
                '2c.click_payout*2c.click_lead',
                '2c.click_lead'
            );
        } catch (\Prosper202\Database\Exceptions\QueryException $failed) {
            error_log('Legacy report: the currencies of its revenue could not be read: ' . $failed->getMessage());
            return legacy_api_database_error($db);
        }
        $income_sql = $currencies?->incomeSql() ?? '2c.click_payout*2c.click_lead';
        $others_sql = $currencies?->columns() ?? '';
        $others_join = $currencies === null ? '' : ' ' . \Prosper202\DataEngine\LedgerClicks::inline(
            $db,
            $currencies->join,
            $currencies->types,
            $currencies->binds
        ) . ' ';
        // A fetch that fails is false, which a bare loop reads as the last row.
        while (($report_row = $report_result->fetch_assoc()) !== null) {
            if ($report_row === false) {
                return legacy_api_database_error($db);
            }
            $click_sql = "SELECT 
							COUNT(*) AS clicks,
							AVG(2c.click_cpc) AS avg_cpc,
							SUM(2cr.click_out) AS click_throughs,
							SUM(2c.click_lead) AS leads,
							SUM(IF(2c.aff_campaign_id = 0, 0, 2c.click_payout)) AS payouts,
							SUM(2c.aff_campaign_id <> 0) AS sent,
							SUM($income_sql) AS income$others_sql
					   FROM
							202_clicks AS 2c
					   LEFT OUTER JOIN 202_clicks_advance AS 2ca ON (2ca.click_id = 2c.click_id)$others_join";

            //If referers report type
            if ($type == "referers") {
                $click_sql .= "
					   		LEFT OUTER JOIN 202_clicks_site AS 2cs ON (2cs.click_id = 2c.click_id)
							LEFT OUTER JOIN 202_site_urls AS 2su ON (2cs.click_referer_site_url_id=2su.site_url_id)
							LEFT OUTER JOIN 202_site_domains AS 2l ON (2l.site_domain_id = 2su.site_domain_id)";
            } elseif ($type != "landing_pages") {
                // A landing page row is counted by the click's own id
                // (below), with no join.
                $click_sql .= reportDimensionJoin($type);
            }

            //If any of C1-C4 variables are set
            // A value is a filter even when it is "0"; only an empty one is none.
            if ($mysql['c1'] !== '' || $mysql['c2'] !== '' || $mysql['c3'] !== '' || $mysql['c4'] !== '') {
                $click_sql .= "LEFT OUTER JOIN 202_clicks_tracking AS 2cv ON (2cv.click_id = 2c.click_id)";

                if ($mysql['c1'] !== '') {
                    $click_sql .= "LEFT OUTER JOIN 202_tracking_c1 AS 2c1 ON (2c1.c1_id = 2cv.c1_id)";
                }

                if ($mysql['c2'] !== '') {
                    $click_sql .= "LEFT OUTER JOIN 202_tracking_c2 AS 2c2 ON (2c2.c2_id = 2cv.c2_id)";
                }

                if ($mysql['c3'] !== '') {
                    $click_sql .= "LEFT OUTER JOIN 202_tracking_c3 AS 2c3 ON (2c3.c3_id = 2cv.c3_id)";
                }

                if ($mysql['c4'] !== '') {
                    $click_sql .= "LEFT OUTER JOIN 202_tracking_c4 AS 2c4 ON (2c4.c4_id = 2cv.c4_id)";
                }
            }

            //If any other
            $click_sql .= " LEFT OUTER JOIN 202_clicks_record AS 2cr ON (2cr.click_id = 2c.click_id)"
                . " WHERE 2c.user_id='" . $mysql['user_id'] . "'"
                . " AND click_time >= '" . $mysql['date_from'] . "' AND click_time <= '" . $mysql['date_to'] . "'"
                . $latest;

            //If C variables are set
            if ($mysql['c1'] !== '') {
                $click_sql .= " AND 2c1.c1='" . $mysql['c1'] . "'";
            }
            if ($mysql['c2'] !== '') {
                $click_sql .= " AND 2c2.c2='" . $mysql['c2'] . "'";
            }
            if ($mysql['c3'] !== '') {
                $click_sql .= " AND 2c3.c3='" . $mysql['c3'] . "'";
            }
            if ($mysql['c4'] !== '') {
                $click_sql .= " AND 2c4.c4='" . $mysql['c4'] . "'";
            }

            //If CID variable is set
            if ($mysql['aff_campaign_id'] !== '') {
                $click_sql .= " AND 2c.aff_campaign_id='" . $mysql['aff_campaign_id'] . "'";
            }

            //If landing pages report type
            if ($type == "landing_pages") {
                $click_sql .= "AND 2c." . $select_id . "='" . $report_row[$select_id] . "'
					   				  GROUP BY 2c." . $select_id;
            } elseif ($report_row[$select_id] === null) {
                // The "[no referer]", "[no keyword]" or "[no text ad]" row:
                // every click the report grouped there, whether it names
                // nothing, a record that is gone or another account's ad.
                $click_sql .= " AND 2l." . $select_id . " IS NULL";
                if ($type == "locations_isp") {
                    $click_sql .= " AND 2ca." . $select_id . " >= 1";
                }
            } elseif ($type == "referers") {
                $click_sql .= "AND 2l." . $select_id . "='" . $report_row[$select_id] . "'";
            } else {
                $click_sql .= "AND 2ca." . $select_id . "='" . $report_row[$select_id] . "'";
            }

            $click_result = $db->query($click_sql);
            if ($click_result === false) {
                return legacy_api_database_error($db);
            }
            $click_row = $click_result->fetch_assoc();
            if (!is_array($click_row)) {
                // COUNT(*) always answers a row: none is a fetch that failed.
                return legacy_api_database_error($db);
            }
            $country_code = '';

            //get the stats
            $clicks = 0;
            $clicks = $click_row['clicks'];

            $total_clicks += $clicks;

            $click_throughs = 0;
            $click_throughs = $click_row['click_throughs'];

            $total_click_throughs += $click_throughs;

            //ctr rate
            $ctr_ratio = 0;
            $ctr_ratio = legacy_api_ratio($click_throughs, $clicks, 2, 100);

            $total_ctr_ratio = legacy_api_ratio($total_click_throughs, $total_clicks, 2, 100);

            //avg cpc and cost
            $avg_cpc = 0;
            $avg_cpc = $click_row['avg_cpc'];

            $cost = 0;
            $cost = $clicks * $avg_cpc;

            $total_cost += $cost;
            $total_avg_cpc = legacy_api_ratio($total_cost, $total_clicks, 5);

            //leads
            $leads = 0;
            $leads = $click_row['leads'];

            $total_leads += $leads;

            //signup ratio
            $su_ratio = 0;
            $su_ratio = legacy_api_ratio($leads, $clicks, 2, 100);

            $total_su_ratio = legacy_api_ratio($total_leads, $total_clicks, 2, 100);

            //income
            $income = 0;
            $income = $click_row['income'];

            $total_income += $income;

            //payout
            $payout = legacy_api_payout($income, $leads, $click_row['payouts'], $click_row['sent']);
            $total_payouts += $click_row['payouts'];
            $total_sent += $click_row['sent'];
            $total_payout = legacy_api_payout($total_income, $total_leads, $total_payouts, $total_sent);

            //grab the EPC
            $epc = 0;
            $epc = legacy_api_ratio($income, $clicks, 2);

            $total_epc = legacy_api_ratio($total_income, $total_clicks, 2);

            //net income
            $net = 0;
            $net = $income - $cost;

            $total_net = $total_income - $total_cost;

            //roi
            $roi = 0;
            $roi = legacy_api_ratio($net, $cost, 0, 100);

            // a percentage, as each row's is
            $total_roi = legacy_api_ratio($total_net, $total_cost, 0, 100);

            if ($name == "keyword") {
                if (!$report_row['keyword']) {
                    $report_row[$name] = "[no keyword]";
                }
            }

            if ($name == "text_ad_name") {
                if (!$report_row['text_ad_name']) {
                    $report_row[$name] = "[no text ad]";
                }
            }

            if ($name == "referer") {
                if (!$report_row['site_domain_host']) {
                    $report_row[$name] = "[no referer]";
                } else {
                    $report_row[$name] = $report_row['site_domain_host'];
                }
            }

            if ($type == "landing_pages") {
                if (!$report_row['landing_page_nickname']) {
                    $report_row[$name] = "[direct link]";
                } else {
                    $report_row[$name] = $report_row['landing_page_nickname'];
                }
            }

            $data[] = [
                $name => $report_row[$name],
                "clicks" => $clicks,
                "click_throughs" => $click_throughs,
                "lp_ctr" => $ctr_ratio . "%",
                "leads" => $leads,
                "su_ratio" => $su_ratio . "%",
                "payout" => legacy_api_dollar_format($payout),
                "epc" => legacy_api_dollar_format($epc),
                "avg_cpc" => "$" . $avg_cpc,
                "income" => legacy_api_dollar_format($income),
                "cost" => legacy_api_dollar_format($cost),
                "net" => legacy_api_dollar_format($net),
                "roi" => $roi . "%"
            ];
            if ($currencies !== null) {
                $data[] = legacy_api_with_currencies((array) array_pop($data), $click_row);
                $total_others = \Prosper202\DataEngine\ClickCurrencies::add($total_others, $click_row);
            }
        }

        $totals = [
            "clicks" => $total_clicks,
            "click_throughs" => $total_click_throughs,
            "lp_ctr" => $total_ctr_ratio . "%",
            "leads" => $total_leads,
            "su_ratio" => $total_su_ratio . "%",
            "payout" => legacy_api_dollar_format($total_payout),
            "epc" => legacy_api_dollar_format($total_epc),
            "avg_cpc" => legacy_api_dollar_format($total_avg_cpc),
            "income" => legacy_api_dollar_format($total_income),
            "cost" => legacy_api_dollar_format($total_cost),
            "net" => legacy_api_dollar_format($total_net),
            "roi" => $total_roi . "%"
        ];
        $totals = legacy_api_with_currencies($totals, $total_others);
    } else {
        $totals = [];
    }
    // Named as the report was asked for, here and not in the row loop:
    // every row's statement reads $type as the table to join.
    $key = match ($type) {
        'locations_country' => 'countries',
        'locations_city' => 'cities',
        'locations_isp' => 'carriers',
        'wtkeywords' => 'keywords',
        default => $type,
    };

    return ["date_range" => $date, $key => $data, "totals" => $totals];
}

function getCampaignID($db, $campaign, $user): bool
{
    // v2 hands the user id as an int, and cid can arrive as a list (cid[]=1).
    $mysql['user_id'] = $db->real_escape_string((string) $user);
    $mysql['campaign_id'] = $db->real_escape_string(is_scalar($campaign) ? (string) $campaign : '');
    $key_sql = "SELECT 	*
				FROM   	`202_aff_campaigns` 
				WHERE  	`user_id`='" . $mysql['user_id'] . "' AND `aff_campaign_id`='" . $mysql['campaign_id'] . "'";
    $key_result = _mysqli_query($db, $key_sql);
    if ($key_result === false) {
        echo legacy_api_json(legacy_api_database_error($db));
        die();
    }

    if ($key_result->num_rows > 0) {
        return true;
    } else {
        echo legacy_api_json(['msg' => 'Campaign not found', 'error' => true, 'status' => 404]);
        die();
    }
}

function validateDate($date, $format = 'm/d/Y'): bool
{
    // A date not sent (date_from without date_to) or sent as a list.
    if (!is_string($date)) {
        return false;
    }
    $d = DateTime::createFromFormat($format, $date);
    return $d && $d->format($format) == $date;
}

function getTimestamp($datefrom, $dateto): array
{
    $date = [];

    $from = explode('/', (string) $datefrom);
    $from_month = trim($from[0]);
    $from_day = trim($from[1]);
    $from_year = trim($from[2]);

    $date_from = mktime(0, 0, 0, (int)$from_month, (int)$from_day, (int)$from_year);

    $to = explode('/', (string) $dateto);
    $to_month = trim($to[0]);
    $to_day = trim($to[1]);
    $to_year = trim($to[2]);

    $date_to = mktime(23, 59, 59, (int)$to_month, (int)$to_day, (int)$to_year);

    $date['from'] = $date_from;
    $date['to'] = $date_to;

    return $date;
}

/**
 * An answer as the legacy API prints it: JSON, slashes unescaped, indented.
 * Bytes that are not UTF-8 are replaced rather than failing the whole
 * answer, and one that still cannot be encoded (a NAN or an infinity) is the
 * API's error under a 500: json_encode()'s false printed an empty 200.
 *
 * @param array<mixed> $data
 */
function legacy_api_json(array $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        error_log('Legacy report API: the answer could not be encoded: ' . json_last_error_msg());
        if (!headers_sent()) {
            http_response_code(500);
        }
        $json = '{"msg":"The answer could not be encoded","error":true,"status":500}';
    }

    return pretty_json($json);
}

function pretty_json($json): string
{

    $result      = '';
    $pos         = 0;
    $strLen      = strlen((string) $json);
    $indentStr   = '  ';
    $newLine     = "\n";
    $prevChar    = '';
    $outOfQuotes = true;

    for ($i = 0; $i <= $strLen; $i++) {
        // Grab the next character in the string.
        $char = substr((string) $json, $i, 1);

        // Are we inside a quoted string?
        if ($char == '"' && $prevChar != '\\') {
            $outOfQuotes = !$outOfQuotes;

            // If this character is the end of an element,
            // output a new line and indent the next line.
        } elseif (($char == '}' || $char == ']') && $outOfQuotes) {
            $result .= $newLine;
            $pos--;
            for ($j = 0; $j < $pos; $j++) {
                $result .= $indentStr;
            }
        }

        // Add the character to the result string.
        $result .= $char;

        // If the last character was the beginning of an element,
        // output a new line and indent the next line.
        if (($char == ',' || $char == '{' || $char == '[') && $outOfQuotes) {
            $result .= $newLine;
            if ($char == '{' || $char == '[') {
                $pos++;
            }

            for ($j = 0; $j < $pos; $j++) {
                $result .= $indentStr;
            }
        }

        $prevChar = $char;
    }

    return $result;
}

// Not dollar_format(): that is functions-tracking202.php's, which takes a
// currency second and formats in the account's symbol.
function legacy_api_dollar_format($amount, $cpv = false): string
{
    if ($cpv == true) {
        $decimals = 5;
    } else {
        $decimals = 2;
    }

    if ($amount >= 0) {
        $new_amount = "\$" . sprintf("%." . $decimals . "f", $amount);
    } else {
        $new_amount = "\$" . sprintf("%." . $decimals . "f", substr((string) $amount, 1, strlen((string) $amount)));
        $new_amount = '(' . $new_amount . ')';
    }

    return $new_amount;
}
