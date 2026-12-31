<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Apps\AppIdentity;
use Api\V3\Apps\Apple\AdAttributionKitProtocol;
use Api\V3\Apps\Apple\JwsVerifier;
use Api\V3\Apps\Apple\PostbackVerifier;
use Api\V3\Apps\Apple\Protocols;
use Api\V3\Apps\Apple\SignatureState;
use Api\V3\Apps\Apple\SkadnetworkProtocol;
use Api\V3\Apps\Apple\SkanEncodingTimeline;
use Api\V3\Support\MysqliStatements;
use Api\V3\Support\PageRows;
use Api\V3\Support\ResponseSanitizer;

/**
 * Read-only access to received app postbacks (SKAdNetwork and
 * AdAttributionKit share one table, told apart by `protocol`), plus the
 * aggregate report and an ad-hoc signature verification utility.
 *
 * Postbacks are written only by the public receivers under /.well-known/;
 * the API never mutates them. A row belongs to the user whose registration
 * claimed it (registration_id); rows nobody has claimed (user_id = 0) become
 * visible once the app is registered — AppRegistrationsController claims
 * them. The postback's own `app_id` is kept as the forensic record of what
 * it named, and stays filterable.
 *
 * Postback fields are authored by whoever POSTs to the open receiver, so
 * every string column is passed through ResponseSanitizer on the way out,
 * and the raw request body is deliberately never served through the API —
 * the parsed columns carry all of its meaning.
 */
class AppPostbacksController
{
    use MysqliStatements;

    /** String columns whose content arrives from the open receiver. */
    private const UNTRUSTED_FIELDS = [
        'version',
        'ad_network_id',
        'transaction_id',
        'source_identifier',
        'coarse_conversion_value',
        'source_domain',
        'marketplace_id',
        'country_code',
        'key_id',
        'remote_ip',
    ];

    private const SELECT_COLUMNS = 'postback_id, user_id, registration_id, received_at, protocol, version, ad_network_id, '
        . 'transaction_id, app_id, source_identifier, campaign_id, conversion_value, '
        . 'coarse_conversion_value, postback_sequence_index, conversion_type, redownload, did_win, '
        . 'ad_interaction_type, source_app_id, source_domain, marketplace_id, fidelity_type, country_code, '
        . 'signature_state, trusted, key_id, remote_ip';

    /**
     * Most ids one `registration_ids` filter may carry.
     *
     * Matches RegisteredApps::MAX, the most apps any page lists, so a page
     * can always name every app it is showing. Not a reference to that
     * constant: tracking202/ is the web tier and the API does not load it,
     * and tests/Apps/RegisteredAppsTest.php asserts the two agree — a
     * ceiling raised there and not here would make the nudge query a 422
     * that developmentNudges() swallows, and the nudges would simply stop
     * appearing.
     */
    private const MAX_REGISTRATION_IDS = 500;

    /**
     * Report grouping modes — the ONE table the SELECT list, the GROUP BY,
     * the retained-group restriction and the output row are all derived
     * from, so adding a mode is a single entry here.
     *
     * Each mode is its list of grouped columns, in output order:
     *   alias  SQL alias the group value comes back under
     *   expr   SQL expression grouped on (a column, or day's bucket)
     *   key    field name in the response group row
     *   kind   how the value renders and how the decode query is bounded
     *
     * kind is a closed set — day, int, nullable-int, string,
     * nullable-string — and both places that consume it (initGroupRow() and
     * restrictToRetainedGroups()) match on it WITHOUT a default arm, so a
     * kind added here and forgotten there fails loudly instead of silently
     * dropping the key column or unbounding the decode query.
     */
    private const GROUP_MODES = [
        'day'             => [['alias' => 'grp_day', 'expr' => 'FLOOR(received_at / 86400) * 86400', 'key' => 'date', 'kind' => 'day']],
        'registration'    => [['alias' => 'grp_registration_id', 'expr' => 'registration_id', 'key' => 'registration_id', 'kind' => 'nullable-int']],
        'ad-network'      => [['alias' => 'grp_ad_network_id', 'expr' => 'ad_network_id', 'key' => 'ad_network_id', 'kind' => 'string']],
        'source'          => [
            ['alias' => 'grp_source_identifier', 'expr' => 'source_identifier', 'key' => 'source_identifier', 'kind' => 'nullable-string'],
            ['alias' => 'grp_campaign_id', 'expr' => 'campaign_id', 'key' => 'campaign_id', 'kind' => 'nullable-int'],
        ],
        'country'         => [['alias' => 'grp_country_code', 'expr' => 'country_code', 'key' => 'country_code', 'kind' => 'nullable-string']],
        'version'         => [['alias' => 'grp_version', 'expr' => 'version', 'key' => 'version', 'kind' => 'nullable-string']],
        'protocol'        => [['alias' => 'grp_protocol', 'expr' => 'protocol', 'key' => 'protocol', 'kind' => 'string']],
        'conversion-type' => [['alias' => 'grp_conversion_type', 'expr' => 'conversion_type', 'key' => 'conversion_type', 'kind' => 'nullable-string']],
        // One group holding the whole window, decode included: the iOS side
        // of the cross-platform report's per-platform rows
        // (AppReportController). It is the report's totals under a key, so
        // report() takes it from them and never runs this expression.
        'platform'        => [['alias' => 'grp_platform', 'expr' => "'ios'", 'key' => 'platform', 'kind' => 'string']],
    ];

    /**
     * The response field each grouping's first column arrives under.
     *
     * Derived from GROUP_MODES rather than restated, so a consumer that
     * renders a group's key — the web report and its CSV both do — cannot
     * drift from the SQL. The first column is the one a mode is named for;
     * 'source' has a second (campaign_id) its caller spells out.
     *
     * @return array<string, string>
     */
    public static function groupKeys(): array
    {
        return array_map(
            static fn (array $columns): string => (string)$columns[0]['key'],
            self::GROUP_MODES
        );
    }

    /**
     * What makes two rows the same postback: the framework's postback id,
     * namespaced by protocol and ad network, per conversion window. Apple
     * says to count unique postback ids, and the receiver deliberately
     * stores a replay whose UNSIGNED fields differ (a different
     * conversion value on the same signed postback) as its own row rather
     * than letting either copy block the other — so the report, not the
     * store, is where a replayed postback collapses to one.
     *
     * Length-prefixed and compared as bytes, for the reason
     * PostbackReceiver::dedupeHash() gives about its own serialization:
     * neither protocol restricts the characters in an ad-network-id or a
     * transaction-id, so joining them with a plain '|' made
     * ('acme.skadnetwork|A9F3', 'B7C2') and ('acme.skadnetwork',
     * 'A9F3|B7C2') — two genuinely different postbacks, stored as two rows
     * — one identity string that counted once. The prefixes pin the field
     * boundaries whatever the strings contain. LENGTH (bytes) rather than
     * CHAR_LENGTH (characters): either is injective used consistently, and
     * bytes are what dedupeHash()'s strlen() counts and what the CAST
     * compares. The CAST is that comparison — the columns collate
     * utf8mb4_general_ci, under which COUNT(DISTINCT ...) folds
     * 'ACME.skadnetwork' into 'acme.skadnetwork', the same two-rows-counted-
     * as-one collapse by a different route.
     */
    private const IDENTITY = "CAST(CONCAT_WS('|',"
        . " CONCAT(LENGTH(protocol), ':', protocol),"
        . " CONCAT(LENGTH(ad_network_id), ':', ad_network_id),"
        . " CONCAT(LENGTH(transaction_id), ':', transaction_id),"
        . ' COALESCE(postback_sequence_index, -1)) AS BINARY)';

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    public function list(array $params): array
    {
        $limit = self::boundedInt($params, 'limit', 50, 1, 500);
        $offset = self::boundedInt($params, 'offset', 0, 0, PHP_INT_MAX);

        [$where, $binds, $types] = $this->buildFilters($params);
        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countSql = "SELECT COUNT(*) as total FROM 202_app_postbacks $whereClause";
        $stmt = $this->prepare($countSql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'Count query failed');
        $countResult = $this->result($stmt);
        $total = (int)(($countResult->fetch_assoc()['total']) ?? 0);
        $stmt->close();

        // Newest first, by receipt time and then by the primary key so the
        // order is total and stable across pages. Ordering by postback_id
        // alone read as the same thing but had no index a tenant's rows are
        // ordered by (every key here is prefixed with user_id), so the
        // server walked the PRIMARY key backwards through every other
        // tenant's rows: 101 ms for page 1 against 0.2 ms on the
        // user_received ref scan, measured on 205k rows of which 5k were
        // the tenant's.
        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM 202_app_postbacks $whereClause"
            . ' ORDER BY received_at DESC, postback_id DESC LIMIT ? OFFSET ?';
        $binds[] = PageRows::fetchLimit($limit);
        $types .= 'i';
        $binds[] = $offset;
        $types .= 'i';

        $stmt = $this->prepare($sql);
        $this->bind($stmt, $types, ...$binds);
        $this->execute($stmt, 'List query failed');
        $result = $this->result($stmt);

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            // Defense in depth: list rows never carry the signature or the
            // raw body (get() serves the signature for forensics), even if
            // the select list changes later.
            unset($row['attribution_signature'], $row['raw_payload']);
            $rows[] = ResponseSanitizer::cleanRowFields($row, self::UNTRUSTED_FIELDS);
        }
        $stmt->close();
        [$rows, $truncated] = PageRows::cut($rows, $limit);

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ];
    }

    public function get(int $id): array
    {
        $sql = 'SELECT ' . self::SELECT_COLUMNS . ', attribution_signature'
            . ' FROM 202_app_postbacks WHERE postback_id = ? AND user_id = ? LIMIT 1';
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'ii', $id, $this->userId);
        $this->execute($stmt, 'Query failed');
        $row = $this->result($stmt)->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new NotFoundException('Postback not found');
        }

        $row = ResponseSanitizer::cleanRowFields($row, self::UNTRUSTED_FIELDS);
        // The signature is served for forensics (copy into /apps/verify, diff
        // against another implementation), so the default 512-char cap would
        // corrupt exactly the oversized forged values this path exists to
        // inspect. Character hygiene still applies; the length cap is the
        // LARGER of the two receivers' limits — SKAdNetwork caps the
        // base64 signature at 4096 bytes, AdAttributionKit stores the whole
        // compact JWS up to MAX_JWS_LENGTH — because a cap that fits only
        // one protocol truncates the other's stored value and appends the
        // truncation marker, and the result no longer verifies when pasted
        // back into /apps/verify. Bytes bound characters, so nothing
        // either receiver accepted is cut here.
        $row['attribution_signature'] = ResponseSanitizer::cleanVisitorString(
            (string)($row['attribution_signature'] ?? ''),
            AdAttributionKitProtocol::MAX_JWS_LENGTH
        );

        return ['data' => $row];
    }

    /**
     * Aggregate postback report with conversion-value decoding.
     *
     * group_by: day (default, UTC), registration, ad-network, source, country,
     * version, protocol, conversion-type. Every metric counts unique
     * postbacks (IDENTITY), so a replay of one signed postback with a
     * different unsigned field counts once. By default every trusted
     * metric (installs, losses, redownloads, re-engagements,
     * conversion-value decoding, revenue) counts ONLY
     * trusted postbacks (trusted = 1) — the receiver stores forged and
     * unverifiable rows flagged, and anyone can POST well-formed junk at the
     * open endpoint, so unverified rows must not move headline numbers.
     * They remain visible per group in the refuted/unvouched _count columns, and
     * an explicit ?signature= filter recomputes the metrics over exactly
     * that class (e.g. signature=invalid to inspect what forged rows claim,
     * or during integration tests with self-signed fixtures).
     */
    public function report(array $params): array
    {
        $groupBy = (string)($params['group_by'] ?? 'day');
        if (!isset(self::GROUP_MODES[$groupBy])) {
            throw new ValidationException('Invalid group_by', [
                'group_by' => 'Must be one of: ' . implode(', ', array_keys(self::GROUP_MODES)),
            ]);
        }
        $groupColumns = self::GROUP_MODES[$groupBy];
        $maxGroups = self::boundedInt($params, 'limit', 100, 1, 500);

        // Day mode keeps only the newest $maxGroups day groups, so without a
        // time_from the query aggregated the tenant's entire retained
        // history (verified rows are kept forever) to throw all but the last
        // few months away, and got slower every month: 73 ms against 46 ms
        // for a default report over 24k rows spanning 800 populated days
        // (MariaDB 10.11). So the day query is TRIED bounded to the newest
        // $maxGroups + 1 days, where the user_received index bounds the
        // scan.
        //
        // The bound is an optimisation, never an answer. It is provably
        // result-identical only when the bounded query comes back FULL: it
        // orders by day DESC, and every day the bound excluded is older than
        // every day it kept, so $maxGroups + 1 groups from inside the window
        // ARE the $maxGroups + 1 newest groups overall. A short page proves
        // nothing about older days — a tenant with 6 populated days spread
        // over 700 came back with 2 — so it is thrown away and the query
        // re-run unbounded. Dense tenants (the ones the bound was measured
        // on) fill the page and never pay for the second query; sparse ones
        // get exactly the groups they got before the bound existed. Since
        // the answer is identical either way, nothing about the window is
        // disclosed to the caller.
        //
        // What a sparse tenant pays for that correctness, measured rather
        // than assumed: 24k rows over 90 populated days spanning 800 days
        // ran 401 ms through the discarded attempt plus the re-run, against
        // 367 ms unbounded — about 9%. The cost falls on tenants one empty
        // day short of a full page, and it buys the case above, where the
        // bound alone answered 2 groups instead of 6.
        //
        // Only day mode: the other modes rank by count, not by time, so a
        // window would change which groups they return and no cheap test
        // could tell that it had.
        $boundedTimeFrom = null;
        if ($groupBy === 'day' && (!isset($params['time_from']) || $params['time_from'] === '')) {
            // Anchored to the caller's time_to when they gave one, so the
            // window covers the newest days they asked about rather than the
            // newest days there are; otherwise to now.
            $anchor = isset($params['time_to']) && $params['time_to'] !== ''
                ? self::strictInt($params['time_to'], 'time_to', 'Invalid time filter', 'Must be a unix timestamp')
                : time();
            // Floored at the epoch. Subtracting the window from an anchor
            // near PHP_INT_MIN lands below it, and buildFilters then rejects
            // the value as a bad time_from — a 422 naming a parameter the
            // caller never sent, which also discloses the window size. A
            // bound of 0 excludes nothing, and the fallback below still
            // decides whether the bounded answer may stand.
            $boundedTimeFrom = max(0, $anchor - ($maxGroups + 1) * 86400);
        }

        $firstParams = $params;
        if ($boundedTimeFrom !== null) {
            $firstParams['time_from'] = $boundedTimeFrom;
        }
        [$where, $binds, $types, $explicitSignature] = $this->buildFilters($firstParams);

        // The trust gate for headline metrics. With an explicit signature
        // filter the row set is already the class the caller asked about.
        $trusted = $explicitSignature ? '1 = 1' : 'trusted = 1';

        $selectGroup = [];
        foreach ($groupColumns as $column) {
            $selectGroup[] = $column['expr'] . ' AS ' . $column['alias'];
        }
        $groupByExpr = implode(', ', array_column($groupColumns, 'expr'));
        $firstAlias = $groupColumns[0]['alias'];

        $winCondition = '(did_win IS NULL OR did_win = 1)';
        $firstWindow = 'COALESCE(postback_sequence_index, 0) = 0';
        $development = SignatureState::DEVELOPMENT->value;
        // conversion_type is the protocol-neutral reading of SKAdNetwork's
        // redownload flag and AdAttributionKit's conversion-type: a
        // re-engagement is neither an install nor a redownload.
        $metrics = self::metricConditions($trusted, $winCondition, $firstWindow, $development);

        // Day groups keep the NEWEST window (DESC + limit, re-sorted
        // ascending for output); other modes keep the busiest groups.
        $orderBy = $groupBy === 'day' ? "$firstAlias DESC" : 'postbacks DESC';

        // One statement shape, run against whichever filter set wins above.
        // $binds is taken by value, so an attempt never leaves its LIMIT
        // bind behind for the next one.
        $runGroups = function (array $where, array $binds, string $types) use (
            $selectGroup,
            $groupByExpr,
            $orderBy,
            $groupColumns,
            $maxGroups,
            $metrics
        ): array {
            $whereClause = 'WHERE ' . implode(' AND ', $where);
            $sql = 'SELECT ' . implode(', ', $selectGroup) . ', '
                . self::metricSelectList($metrics) . "
            FROM 202_app_postbacks
            $whereClause
            GROUP BY $groupByExpr
            ORDER BY $orderBy
            LIMIT ?";

            $stmt = $this->prepare($sql);
            $binds[] = $maxGroups + 1; // one extra row detects truncation
            $this->bind($stmt, $types . 'i', ...$binds);
            $this->execute($stmt, 'Report query failed');
            $result = $this->result($stmt);

            $groups = [];
            while ($row = $result->fetch_assoc()) {
                $key = $this->groupKey($groupColumns, $row);
                $groups[$key] = $this->initGroupRow($groupColumns, $row);
            }
            $stmt->close();
            return $groups;
        };

        // The platform is a constant: its one group is the totals, read below.
        $groupsOut = $groupBy === 'platform' ? [] : $runGroups($where, $binds, $types);
        if ($boundedTimeFrom !== null && count($groupsOut) < $maxGroups + 1) {
            // Short of a full page: older populated days may exist outside
            // the bound, so the bounded attempt cannot stand. Re-run with
            // the caller's own filters and let that answer win — including
            // the $where/$binds/$types the decode query below reuses. The
            // signature filter is the same in both, so $trusted (already
            // captured above) does not change with it.
            [$where, $binds, $types] = $this->buildFilters($params);
            $groupsOut = $runGroups($where, $binds, $types);
        }

        $truncated = count($groupsOut) > $maxGroups;
        if ($truncated) {
            $groupsOut = array_slice($groupsOut, 0, $maxGroups, preserve_keys: true);
        }

        // The same metrics and decode over the whole window, ungrouped. A
        // caller cannot get these by summing the groups: COUNT(DISTINCT
        // identity) is per-group, so one postback stored twice (a replay whose
        // unsigned fields differ) counts once in each day it landed in, and a
        // truncated report is missing whole groups besides. Both make a sum
        // over groups wrong in ways nothing in the response would reveal.
        //
        // Built from $params, never from the $where above. A day report with
        // no time_from tries a window bounded to the newest limit + 1 days
        // first, and when that attempt FILLS the page it stands — leaving
        // $where carrying a synthetic lower bound the caller never asked for.
        // Reusing it here made "the whole window" mean those few days, and
        // the busier the install, the more it hid: exactly the accounts whose
        // lifetime totals matter most. The bound exists to choose which
        // groups come back; it has no business in a total.
        [$timeline, $goals] = $this->encodingTimeline();
        [$totalsWhere, $totalsBinds, $totalsTypes] = $this->buildFilters($params);
        $totals = $this->reportTotals(
            $totalsWhere,
            $totalsBinds,
            $totalsTypes,
            $metrics,
            "$trusted AND $winCondition",
            $timeline,
            $goals
        );

        // Conversion-value decode: distribution of values per group, folded
        // through the user's rules in PHP (rule resolution — app-specific
        // over default — is not expressible as a sane single JOIN). The row
        // set is bounded to the retained group window so the query never
        // aggregates combinations the fold would discard.
        //
        // Each unique postback decodes ONCE, through its first-received
        // copy: a replay of a signed postback carrying a different (unsigned)
        // conversion value is its own row in the store, and counting it in
        // a second value bucket would let whoever holds a genuine postback
        // mint revenue by resending it with new values. Apple's rule is to
        // discard the later duplicates, which MIN(postback_id) per identity
        // is (postback_id is receipt order).
        $cvWhere = $where;
        $cvBinds = $binds;
        $cvTypes = $types;
        $this->restrictToRetainedGroups($groupBy, $groupsOut, $cvWhere, $cvBinds, $cvTypes);
        $cvWhereClause = 'WHERE ' . implode(' AND ', $cvWhere);

        //
        // What a value means depends on when the postback arrived: an
        // encoding edited inside the postback horizon has two meanings a
        // device could have used (SkanEncodingTimeline). Rows are therefore
        // also grouped by the segment of time between two points where some
        // decode can change — a handful per encoding edit, not one per
        // postback — and each segment is decoded once. They decode by the
        // app they name (app_id), not by the registration that claimed them:
        // a deleted registration leaves its postbacks unclaimed, and a new
        // registration of the same app claims them under another id, while
        // the meanings that applied to them are kept by app.
        $breakpoints = $timeline->breakpoints();
        $segmentExpr = self::segmentExpr($breakpoints, 'received_at');
        $identity = self::IDENTITY;
        $cvSql = 'SELECT ' . implode(', ', $selectGroup) . ",
                app_id AS cv_app_id, conversion_value, coarse_conversion_value,
                $segmentExpr AS cv_segment, COUNT(*) AS cnt
            FROM 202_app_postbacks
            $cvWhereClause AND $trusted AND $winCondition
            AND postback_id IN (
                SELECT MIN(postback_id) FROM 202_app_postbacks
                $cvWhereClause AND $trusted AND $winCondition
                GROUP BY $identity
            )
            GROUP BY $groupByExpr, app_id, conversion_value, coarse_conversion_value, cv_segment";
        $stmt = $this->prepare($cvSql);
        // The breakpoints bind first (they sit in the SELECT list); the where
        // clause appears twice (outer query and the first-copy subquery), so
        // its binds do too.
        $this->bind(
            $stmt,
            str_repeat('i', count($breakpoints)) . $cvTypes . $cvTypes,
            ...$breakpoints,
            ...$cvBinds,
            ...$cvBinds
        );
        $this->execute($stmt, 'Report decode query failed');
        $result = $this->result($stmt);

        while ($row = $result->fetch_assoc()) {
            $key = $this->groupKey($groupColumns, $row);
            if (!isset($groupsOut[$key])) {
                continue; // group beyond the retained window (source mode only)
            }
            self::addDecoded($groupsOut[$key], $row, $timeline, $goals);
        }
        $stmt->close();

        if ($groupBy === 'registration') {
            $this->attachRegistrations($groupsOut);
        }
        if ($groupBy === 'platform' && $totals['postbacks'] > 0) {
            $groupsOut['ios'] = ['platform' => 'ios'] + $totals;
        }

        $groups = array_values($groupsOut);
        if ($groupBy === 'day') {
            usort($groups, static fn(array $a, array $b): int => strcmp((string)$a['date'], (string)$b['date']));
        }
        foreach ($groups as &$group) {
            // Event names can be numeric strings; as a PHP array they would
            // JSON-encode as a list and drop the names, which the iOS
            // helper's dictionary decoder rejects. An object survives.
            $group['events'] = (object)$group['events'];
        }
        unset($group);
        $totals['events'] = (object)$totals['events'];

        return [
            'data' => [
                'group_by' => $groupBy,
                'groups' => $groups,
                'totals' => $totals,
            ],
            'meta' => [
                'timezone' => 'UTC',
                'trusted' => $explicitSignature ? 'as-filtered' : 'trusted-only',
                'groups_truncated' => $truncated,
                'notes' => ($explicitSignature
                    ? 'metrics computed over the signature class the filter selected'
                    : 'installs/losses/decoding count trusted postbacks only (trusted = 1); refuted and unvouched rows appear in their own *_count columns')
                    . '; every metric counts unique postbacks (protocol, ad network, postback id, window), so a replayed postback counts once and decodes through its first-received copy'
                    . '; the trusted/refuted/unvouched/test _count columns count unique postbacks per class, so a postback stored in two classes counts in each'
                    . '; installs = winning first-window downloads; redownloads and re-engagements (AdAttributionKit) are reported separately'
                    . '; conversion values decode across all three windows, so measurable/decoded can exceed installs'
                    . '; conversion values decode through the /apps/skan-encodings of the postback\'s app (by App Store id, so a deleted and re-registered app keeps the meanings its earlier encodings had), then the account-wide ones'
                    . ', under every meaning the value had in the ' . SkanEncodingTimeline::HORIZON_DAYS . ' days before the postback arrived'
                    . ' (a device may still hold the document from before an edit): a value whose meanings there disagree counts as ambiguous_encoding and is credited to no goal'
                    . '; data.totals holds the same metrics ungrouped and over the whole window — summing the groups'
                    . ' double-counts a postback that landed in two of them and misses any the truncation dropped',
            ],
        ];
    }

    /** A row's decode fields before anything is folded into it (addDecoded()). */
    private const NOTHING_DECODED = [
        'measurable' => 0,
        'decoded' => 0,
        'undecoded' => 0,
        'ambiguous_encoding' => 0,
        'null_conversion_values' => 0,
        'decoded_revenue' => 0.0,
        'events' => [],
    ];

    /**
     * The conversion_type values the report counts as their own metric, and
     * the alias each one reports under. Keys are the stored vocabulary
     * (AdAttributionKitProtocol::CONVERSION_TYPES); a type missing here is
     * still counted in `postbacks`, just not broken out.
     */
    private const CONVERSION_METRICS = [
        'download' => 'installs',
        'redownload' => 'redownloads',
        're-engagement' => 'reengagements',
    ];

    /**
     * The report's metrics: alias => the postbacks it counts, each once
     * (IDENTITY); null for all of them.
     *
     * One list, because four places have to agree about it — the grouped
     * query, the ungrouped totals beside it, and the two readers that pull
     * the aliases back out of a row. It was four copies of the same nine
     * lines, which is the shape where a metric added to one, or a CASE
     * corrected in one, leaves the page's header disagreeing with its own
     * table: both queries still succeed, both return rows, and nothing
     * downstream can tell the two answers were computed differently.
     *
     * Every argument is a SQL fragment built from constants in report()
     * (never from request input), so interpolating them is safe here.
     *
     * @return array<string, string|null>
     */
    private static function metricConditions(
        string $trusted,
        string $winCondition,
        string $firstWindow,
        string $development
    ): array {
        $won = "$trusted AND $winCondition AND $firstWindow";

        $conditions = [
            'postbacks' => null,
            'losses' => "$trusted AND did_win = 0",
        ];
        foreach (self::CONVERSION_METRICS as $conversionType => $alias) {
            $conditions[$alias] = "$won AND conversion_type = '$conversionType'";
        }
        // The trust classes every signal source shares (Verdict), and the
        // test signals beside them.
        $conditions['trusted_count'] = 'trusted = 1';
        $conditions['refuted_count'] = 'trusted = 0';
        $conditions['unvouched_count'] = 'trusted IS NULL';
        $conditions['test_count'] = "signature_state = '$development'";

        return $conditions;
    }

    /**
     * Every metric alias the report exposes, in SELECT order. Derived from
     * metricConditions() rather than restated, so the readers cannot drift
     * from the query that fills them. The SQL fragments passed in are
     * throwaway: only the conditions depend on them, and only the keys are
     * kept.
     *
     * @return list<string>
     */
    public static function metricKeys(): array
    {
        return array_keys(self::metricConditions('1 = 1', '1 = 1', '1 = 1', ''));
    }

    /**
     * @param array<string, string|null> $metrics alias => condition
     */
    private static function metricSelectList(array $metrics): string
    {
        $parts = [];
        foreach ($metrics as $alias => $condition) {
            $counted = $condition === null ? self::IDENTITY : "CASE WHEN $condition THEN " . self::IDENTITY . ' END';
            $parts[] = "COUNT(DISTINCT $counted) AS $alias";
        }

        return implode(', ', $parts);
    }

    /**
     * The report's metrics and decode over the whole window, ungrouped.
     *
     * Read as one row per postback (IDENTITY) holding which metrics its
     * copies meet and its first counted copy, the one it decodes through:
     * a metric is how many rows meet it, which is COUNT(DISTINCT) of the
     * identity under its condition without building the identity again for
     * each. A postback stored as two rows counts once here however many
     * groups it would have been spread across.
     *
     * @param list<string> $where
     * @param list<mixed> $binds
     * @param array<string, string|null> $metrics alias => condition, from metricConditions()
     * @param string $counted the copies a postback may decode through
     * @param array<int, array{event_name: string, revenue: string}> $goals
     * @return array<string, mixed>
     */
    private function reportTotals(
        array $where,
        array $binds,
        string $types,
        array $metrics,
        string $counted,
        SkanEncodingTimeline $timeline,
        array $goals
    ): array {
        $met = [];
        $sums = [];
        foreach ($metrics as $alias => $condition) {
            if ($condition !== null) {
                $met[] = "MAX(CASE WHEN $condition THEN 1 ELSE 0 END) AS $alias";
                $sums[] = "SUM(u.$alias) AS $alias";
            } else {
                $sums[] = "COUNT(*) AS $alias";
            }
        }
        $breakpoints = $timeline->breakpoints();
        $whereSql = implode(' AND ', $where);
        $sql = 'SELECT p.app_id AS cv_app_id, p.conversion_value, p.coarse_conversion_value, '
            . self::segmentExpr($breakpoints, 'p.received_at') . ' AS cv_segment, COUNT(u.first_copy) AS cnt, '
            . implode(', ', $sums)
            . " FROM (SELECT MIN(CASE WHEN $counted THEN postback_id END) AS first_copy, " . implode(', ', $met)
            . ' FROM 202_app_postbacks WHERE ' . $whereSql . ' GROUP BY ' . self::IDENTITY . ') AS u'
            . ' LEFT JOIN 202_app_postbacks p ON p.postback_id = u.first_copy AND p.user_id = ?'
            . ' GROUP BY p.app_id, p.conversion_value, p.coarse_conversion_value, cv_segment';

        $stmt = $this->prepare($sql);
        $this->bind(
            $stmt,
            str_repeat('i', count($breakpoints)) . $types . 'i',
            ...[...$breakpoints, ...$binds, $this->userId]
        );
        $this->execute($stmt, 'Report totals query failed');
        $result = $this->result($stmt);

        $totals = array_fill_keys(array_keys($metrics), 0) + self::NOTHING_DECODED;
        while ($row = $result->fetch_assoc()) {
            foreach (array_keys($metrics) as $key) {
                $totals[$key] += (int)$row[$key];
            }
            self::addDecoded($totals, $row, $timeline, $goals);
        }
        $stmt->close();

        return $totals;
    }

    /**
     * The segment of time a postback arrived in, between two points where
     * some decode can change; one bind per breakpoint.
     *
     * @param list<int> $breakpoints
     */
    private static function segmentExpr(array $breakpoints, string $receivedAt): string
    {
        return $breakpoints === []
            ? '0'
            : "INTERVAL($receivedAt, " . implode(', ', array_fill(0, count($breakpoints), '?')) . ')';
    }

    /**
     * Fold `cnt` postbacks carrying one value, received in one segment of
     * the timeline, into a group or the totals.
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $row
     * @param array<int, array{event_name: string, revenue: string}> $goals
     */
    private static function addDecoded(array &$group, array $row, SkanEncodingTimeline $timeline, array $goals): void
    {
        $count = (int)$row['cnt'];
        $fine = $row['conversion_value'] === null ? null : (int)$row['conversion_value'];
        $coarse = $row['coarse_conversion_value'] === null ? null : (string)$row['coarse_conversion_value'];
        if ($fine === null && $coarse === null) {
            $group['null_conversion_values'] += $count;
            return;
        }
        $group['measurable'] += $count;
        $decode = $timeline->decode(
            (int)$row['cv_app_id'],
            $fine,
            $coarse,
            $timeline->representativeTime((int)$row['cv_segment'])
        );
        if ($decode['status'] === SkanEncodingTimeline::AMBIGUOUS) {
            // Two meanings a device could have used: credited to neither.
            $group['ambiguous_encoding'] += $count;
            return;
        }
        $rule = $decode['status'] === SkanEncodingTimeline::DECODED ? ($goals[(int)$decode['goal_id']] ?? null) : null;
        if ($rule === null) {
            // Undecoded, or its goal is gone (damage, logged when loaded).
            $group['undecoded'] += $count;
            return;
        }
        if ($decode['revenue_override'] !== null) {
            $rule['revenue'] = $decode['revenue_override'];
        }
        $group['decoded'] += $count;
        $revenue = (float)$rule['revenue'] * $count;
        $group['decoded_revenue'] = round($group['decoded_revenue'] + $revenue, 5);
        // Keyed by the goal's name: decoded postbacks report "reached
        // level 3" in the vocabulary every other surface uses (§5.5).
        $eventName = (string)$rule['event_name'];
        if (!isset($group['events'][$eventName])) {
            $group['events'][$eventName] = ['count' => 0, 'revenue' => 0.0];
        }
        $group['events'][$eventName]['count'] += $count;
        $group['events'][$eventName]['revenue'] = round($group['events'][$eventName]['revenue'] + $revenue, 5);
    }

    /**
     * Ad-hoc signature verification for a postback payload — lets an
     * operator or agent confirm end-to-end that a captured postback (or a
     * test fixture) verifies before trusting the pipeline. Nothing is
     * stored.
     *
     * The protocol is detected from the body: a `jws-string` key means an
     * AdAttributionKit postback (the JWS alone is enough — the unsigned
     * envelope fields are not needed to judge the signature); anything
     * else is verified as a SKAdNetwork postback.
     *
     * @param array<string, mixed> $payload The postback JSON, as received.
     */
    public function verify(array $payload): array
    {
        if ($payload === []) {
            throw new ValidationException('Provide the postback JSON object as the request body');
        }

        if (array_key_exists('jws-string', $payload)) {
            $jws = $payload['jws-string'];
            if (!is_string($jws) || trim($jws) === '' || strlen($jws) > AdAttributionKitProtocol::MAX_JWS_LENGTH) {
                throw new ValidationException('Invalid postback', [
                    'jws-string' => 'Must be the compact JWS string, at most ' . AdAttributionKitProtocol::MAX_JWS_LENGTH . ' characters',
                ]);
            }
            $decoded = JwsVerifier::decode($jws);
            if (is_string($decoded)) {
                throw new ValidationException('Invalid postback', ['jws-string' => $decoded]);
            }
            return [
                'data' => [
                    'protocol' => AdAttributionKitProtocol::NAME,
                    'signature' => (new JwsVerifier())->verify($decoded)->value,
                    'key_id' => $decoded['header']['kid'],
                    // The decoded parts, so a caller can read what the
                    // postback claims without a JWS tool of their own.
                    'header' => $decoded['header'],
                    'payload' => $decoded['payload'],
                    'known_key_ids' => array_keys(JwsVerifier::APPLE_KEYS),
                    'development_key_ids' => JwsVerifier::DEVELOPMENT_KEY_IDS,
                ],
            ];
        }

        $verifier = new PostbackVerifier();
        $state = $verifier->verify($payload);
        $message = $verifier->buildSignedMessage($payload);

        return [
            'data' => [
                'protocol' => SkadnetworkProtocol::NAME,
                'signature' => $state->value,
                // Base64 of the exact byte string Apple signed (fields joined
                // with U+2063) — for diffing against another implementation
                // when a signature unexpectedly fails.
                'signed_message_base64' => $message === null ? null : base64_encode($message),
                'verifiable_versions' => PostbackVerifier::VERIFIABLE_VERSIONS,
            ],
        ];
    }

    // ─── Internals ───────────────────────────────────────────────────

    /**
     * A paging bound, or a 422 naming the parameter.
     *
     * Deliberately not `max(1, min(500, (int)$v))`: casting silently turned
     * ?limit=abc into 1 and ?offset=-5 into 0, so a caller who mistyped a
     * limit got one row back and read it as "the account has one postback".
     * That is the same silent coercion buildFilters below rejects for every
     * other parameter (error patterns #4 and #5). An out-of-range NUMBER
     * still clamps — a range is a documented ceiling, not a typo.
     *
     * @param array<string, mixed> $params
     */
    public static function boundedInt(array $params, string $key, int $default, int $min, int $max): int
    {
        if (!isset($params[$key]) || $params[$key] === '') {
            return $default;
        }
        $value = self::strictInt($params[$key], $key, 'Invalid paging value', 'Must be an integer');
        return max($min, min($max, $value));
    }

    /**
     * A filter's integer value, or a 422 naming the parameter.
     *
     * The same strict test boundedInt() uses, for the same reason:
     * is_numeric() accepts '1.9', '1e0' and ' 1' and the (int) cast then
     * silently turns each of them into 1 while the message promises an
     * integer — a mistyped filter answering a question the caller never
     * asked (error patterns #4 and #5).
     */
    public static function strictInt(mixed $raw, string $param, string $title, string $requirement): int
    {
        if (!is_int($raw) && !(is_string($raw) && self::isIntegerString($raw))) {
            throw new ValidationException($title, [
                $param => $requirement,
            ]);
        }
        return (int)$raw;
    }

    /**
     * A digit string the int cast reproduces exactly.
     *
     * A digit-only shape is not enough: '9223372036854775808' and
     * '99999999999999999999' saturate to PHP_INT_MAX under the cast (and a
     * negative one to PHP_INT_MIN), so the filter was bound to a number the
     * caller never typed and the empty result read as an answer about their
     * value — the same silent rewrite the digit test was added to remove.
     * AppRegistrationsController::isUsableAppId() refuses the class the same
     * way for the same reason; this is its signed counterpart, so leading
     * zeros ('007' is 7) stay acceptable and only a value the cast MOVES is
     * rejected.
     */
    private static function isIntegerString(string $raw): bool
    {
        if (preg_match('/^-?\d+$/D', $raw) !== 1) {
            return false;
        }
        $negative = $raw[0] === '-';
        $digits = ltrim($negative ? substr($raw, 1) : $raw, '0');
        if ($digits === '') {
            return true; // '0', '-0', '000'
        }
        $canonical = ($negative ? '-' : '') . $digits;
        return $canonical === (string)(int)$canonical;
    }

    /**
     * Shared filter builder for list() and report(). Malformed values are
     * rejected loudly (error pattern #4): a coerced did_win=true would
     * silently filter for LOSING postbacks, and app_id=abc would silently
     * become app 0 — both worse than a 422 naming the field.
     *
     * @return array{0: string[], 1: mixed[], 2: string, 3: bool} where the
     *         final element reports whether an explicit signature filter was
     *         given (list() ignores it; report() keys its trust gate on it).
     */
    private function buildFilters(array $params): array
    {
        $where = ['user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';

        foreach (['time_from' => 'received_at >= ?', 'time_to' => 'received_at <= ?'] as $param => $condition) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = $condition;
                $binds[] = self::strictInt($params[$param], $param, 'Invalid time filter', 'Must be a unix timestamp');
                $types .= 'i';
            }
        }
        foreach (['registration_id', 'app_id', 'campaign_id', 'postback_sequence_index'] as $param) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = "$param = ?";
                $binds[] = self::strictInt($params[$param], $param, 'Invalid filter value', 'Must be an integer');
                $types .= 'i';
            }
        }
        // registration_ids narrows to a SET of registrations, which
        // registration_id alone cannot do. A caller that wants a per-app
        // answer about apps it already knows (the Setup page's test-signal
        // nudges) otherwise has to either ask once per app or group over
        // EVERYTHING and hope its own apps survive the LIMIT — and they do
        // not, because groups come back busiest first.
        //
        // Accepts a list or a comma string. Every element goes through the
        // same strictInt as registration_id: a value the int cast would MOVE
        // is refused rather than silently selecting a different app's rows.
        if (isset($params['registration_ids']) && $params['registration_ids'] !== '' && $params['registration_ids'] !== []) {
            $raw = $params['registration_ids'];
            if (!is_array($raw)) {
                if (!is_scalar($raw)) {
                    throw new ValidationException('Invalid filter value', [
                        'registration_ids' => 'Must be a list of registration ids, or a comma-separated string of them',
                    ]);
                }
                $raw = explode(',', (string)$raw);
            }
            // Trim before the emptiness test so "1, 2" is two ids, not an id
            // and a blank. An empty element is an error, not a skip: dropping
            // it silently would widen the filter the caller asked for.
            $ids = [];
            foreach ($raw as $element) {
                if (!is_scalar($element)) {
                    throw new ValidationException('Invalid filter value', [
                        'registration_ids' => 'Each registration id must be an integer',
                    ]);
                }
                $ids[] = self::strictInt(
                    is_string($element) ? trim($element) : $element,
                    'registration_ids',
                    'Invalid filter value',
                    'Each registration id must be an integer'
                );
            }
            if (count($ids) > self::MAX_REGISTRATION_IDS) {
                throw new ValidationException('Invalid filter value', [
                    'registration_ids' => 'At most ' . self::MAX_REGISTRATION_IDS . ' registration ids',
                ]);
            }
            // Duplicates would repeat a placeholder for no effect; the caller
            // gets the same rows either way, so they are collapsed rather
            // than refused.
            $ids = array_values(array_unique($ids));
            $where[] = 'registration_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            foreach ($ids as $id) {
                $binds[] = $id;
                $types .= 'i';
            }
        }
        foreach (['ad_network_id', 'version', 'transaction_id', 'country_code', 'source_identifier', 'coarse_conversion_value'] as $param) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = "$param = ?";
                $binds[] = (string)$params[$param];
                $types .= 's';
            }
        }
        foreach (['did_win'] as $flag) {
            if (isset($params[$flag]) && $params[$flag] !== '') {
                $bool = filter_var($params[$flag], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    throw new ValidationException('Invalid filter value', [
                        $flag => 'Must be a boolean (1/0/true/false)',
                    ]);
                }
                $where[] = "$flag = ?";
                $binds[] = (int)$bool;
                $types .= 'i';
            }
        }

        // redownload and fidelity_type are the LEGACY (SKAdNetwork)
        // spellings of the protocol-neutral dimensions conversion_type and
        // ad_interaction_type. Only SkadnetworkProtocol writes the raw
        // columns; AdAttributionKit rows leave them NULL and carry the
        // generic pair alone, so filtering on the raw columns silently
        // dropped every AdAttributionKit row from what reads as the same
        // question. Both names are kept for compatibility and translated
        // onto the generic columns; their validation and messages are
        // unchanged (redownload a boolean, fidelity_type an integer).
        if (isset($params['redownload']) && $params['redownload'] !== '') {
            $bool = filter_var($params['redownload'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool === null) {
                throw new ValidationException('Invalid filter value', [
                    'redownload' => 'Must be a boolean (1/0/true/false)',
                ]);
            }
            $where[] = 'conversion_type = ?';
            $binds[] = $bool ? 'redownload' : 'download';
            $types .= 's';
        }
        if (isset($params['fidelity_type']) && $params['fidelity_type'] !== '') {
            $fidelity = self::strictInt($params['fidelity_type'], 'fidelity_type', 'Invalid filter value', 'Must be an integer');
            // The receiver stores only 0 (view-through) and 1 (click), so
            // any other integer selected no row before the translation and
            // must go on selecting none.
            $interaction = match ($fidelity) {
                0 => 'view',
                1 => 'click',
                default => null,
            };
            if ($interaction === null) {
                $where[] = '1 = 0';
            } else {
                $where[] = 'ad_interaction_type = ?';
                $binds[] = $interaction;
                $types .= 's';
            }
        }

        foreach ([
            'protocol' => Protocols::NAMES,
            'conversion_type' => AdAttributionKitProtocol::CONVERSION_TYPES,
            'ad_interaction_type' => AdAttributionKitProtocol::INTERACTION_TYPES,
        ] as $param => $allowed) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $value = strtolower(trim((string)$params[$param]));
                if ($param === 'protocol') {
                    $value = Protocols::normalize($value) ?? $value;
                }
                if (!in_array($value, $allowed, true)) {
                    throw new ValidationException('Invalid filter value', [
                        $param => 'Must be one of: ' . implode(', ', $allowed)
                            . ($param === 'protocol' ? ' (or ' . implode(', ', array_keys(Protocols::ALIASES)) . ')' : ''),
                    ]);
                }
                $where[] = "$param = ?";
                $binds[] = $value;
                $types .= 's';
            }
        }

        // valid/invalid/unverifiable select on the trust bit — the value the
        // report keys on, so "valid" is exactly what the default report
        // counts (including development rows the registration accepts);
        // "development" selects on the verifier's verdict regardless of
        // trust, for an integration tester looking for their own postbacks.
        $explicitSignature = false;
        if (isset($params['signature']) && $params['signature'] !== '') {
            $explicitSignature = true;
            $signature = SignatureState::tryFrom(strtolower(trim((string)$params['signature'])));
            if ($signature === null) {
                throw new ValidationException('Invalid signature filter', [
                    'signature' => 'Must be one of: ' . implode(', ', SignatureState::values()),
                ]);
            }
            $where[] = match ($signature) {
                SignatureState::VALID => 'trusted = 1',
                SignatureState::INVALID => 'trusted = 0',
                SignatureState::UNVERIFIABLE => 'trusted IS NULL',
                SignatureState::DEVELOPMENT => "signature_state = '" . SignatureState::DEVELOPMENT->value . "'",
            };
        }

        return [$where, $binds, $types, $explicitSignature];
    }

    /**
     * Bound the decode query to the groups the report retained, so it never
     * aggregates and ships combinations the fold would discard. Derived
     * from GROUP_MODES, not from a second list of modes: day mode bounds by
     * the retained time window; every other single-column mode binds an IN
     * list of the retained keys (a NULL key — country, version and
     * conversion_type are nullable — becomes an IS NULL branch), with the
     * bind type taken from the column's kind. Multi-column modes (source,
     * two nullable columns) keep the PHP-side discard — their cardinality
     * is bounded by the ad networks' own 4-digit identifier space.
     *
     * @param array<string, array<string, mixed>> $groupsOut
     * @param string[] $where
     * @param mixed[] $binds
     */
    private function restrictToRetainedGroups(string $groupBy, array $groupsOut, array &$where, array &$binds, string &$types): void
    {
        if ($groupsOut === []) {
            // No groups retained: make the decode query return nothing
            // rather than everything.
            $where[] = '1 = 0';
            return;
        }

        $groupColumns = self::GROUP_MODES[$groupBy];
        if (count($groupColumns) !== 1) {
            return; // multi-column mode: bounded in PHP by the fold
        }
        $column = $groupColumns[0];

        if ($column['kind'] === 'day') {
            $days = array_map(static fn(string $key): int => (int)$key, array_keys($groupsOut));
            $where[] = 'received_at >= ?';
            $binds[] = min($days);
            $types .= 'i';
            $where[] = 'received_at < ?';
            $binds[] = max($days) + 86400;
            $types .= 'i';
            return;
        }

        // No default arm: a kind with no bind type here would otherwise
        // leave the decode query unbounded, silently.
        $bindType = match ($column['kind']) {
            'int', 'nullable-int' => 'i',
            'string', 'nullable-string' => 's',
        };
        $expr = $column['expr'];
        $values = [];
        $hasNull = false;
        foreach (array_keys($groupsOut) as $key) {
            if ($key === '' && $column['kind'] !== 'int') {
                $hasNull = true; // NULL group key
            } else {
                $values[] = $bindType === 'i' ? (int)$key : (string)$key;
            }
        }
        $parts = [];
        if ($values !== []) {
            $parts[] = "$expr IN (" . implode(', ', array_fill(0, count($values), '?')) . ')';
            foreach ($values as $value) {
                $binds[] = $value;
                $types .= $bindType;
            }
        }
        if ($hasNull) {
            $parts[] = "$expr IS NULL";
        }
        // A lone integer IN list needs no parentheses; anything that can
        // grow an OR branch is wrapped so the AND join stays correct.
        $where[] = count($parts) === 1 && $bindType === 'i'
            ? $parts[0]
            : '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * @param list<array{alias: string, expr: string, key: string, kind: string}> $groupColumns
     * @param array<string, mixed> $row
     */
    private function groupKey(array $groupColumns, array $row): string
    {
        $parts = [];
        foreach ($groupColumns as $column) {
            $alias = $column['alias'];
            $parts[] = $row[$alias] === null ? '' : (string)$row[$alias];
        }
        return implode('|', $parts);
    }

    /**
     * The group's own key columns, rendered by kind, plus the metric
     * columns. No default arm on the match: a kind with no renderer is a
     * programming error, not a group row that silently lacks its key.
     *
     * @param list<array{alias: string, expr: string, key: string, kind: string}> $groupColumns
     * @return array<string, mixed>
     */
    private function initGroupRow(array $groupColumns, array $row): array
    {
        $group = [];
        foreach ($groupColumns as $column) {
            $value = $row[$column['alias']] ?? null;
            $group[$column['key']] = match ($column['kind']) {
                'day' => gmdate('Y-m-d', (int)$value),
                'int' => (int)$value,
                'nullable-int' => $value === null ? null : (int)$value,
                'string' => ResponseSanitizer::cleanVisitorString((string)($value ?? '')),
                'nullable-string' => $value === null ? null : ResponseSanitizer::cleanVisitorString((string)$value),
            };
        }

        $metrics = [];
        foreach (self::metricKeys() as $key) {
            $metrics[$key] = (int)($row[$key] ?? 0);
        }

        return $group + $metrics + self::NOTHING_DECODED;
    }

    /**
     * Every meaning the user's SKAN encodings have had (the current ones and
     * the history of what they replaced), as a timeline to decode through,
     * and each goal they name: its name and its own fixed value, which a
     * decode reports unless the meaning carries a revenue_override (tiered
     * decoding). A goal is named by its CURRENT version: the report is a
     * reading of what the operator calls the outcome today.
     *
     * Meanings are keyed by app (App Store id; 0 for the account-wide set):
     * a current encoding by its registration's app, a history row by the
     * app it recorded when it was retired — its registration may be gone.
     * A registration-scoped meaning whose app cannot be read is damage: it
     * is logged and given a key no postback has, never read as account-wide
     * (CLAUDE.md #11).
     *
     * @return array{0: SkanEncodingTimeline, 1: array<int, array{event_name: string, revenue: string}>}
     */
    private function encodingTimeline(): array
    {
        $meanings = [];
        foreach ([
            "SELECT e.registration_id, r.platform AS app_platform, r.app_key AS app_key, NULL AS app_id,
                e.fine_value, e.coarse_value, e.goal_id, e.revenue_override, e.effective_at, NULL AS retired_at
             FROM 202_app_skan_encodings e
             LEFT JOIN 202_app_registrations r ON r.registration_id = e.registration_id AND r.user_id = e.user_id
             WHERE e.user_id = ?",
            'SELECT registration_id, NULL AS app_platform, NULL AS app_key, app_id,
                fine_value, coarse_value, goal_id, revenue_override, effective_at, retired_at
             FROM 202_app_skan_encoding_history WHERE user_id = ?',
        ] as $sql) {
            $stmt = $this->prepare($sql);
            $this->bind($stmt, 'i', $this->userId);
            $this->execute($stmt, 'Encodings query failed');
            $result = $this->result($stmt);
            while ($row = $result->fetch_assoc()) {
                $meanings[] = [
                    'app_id' => self::meaningApp($row),
                    'fine_value' => $row['fine_value'] === null ? null : (int)$row['fine_value'],
                    'coarse_value' => $row['coarse_value'] === null ? null : (string)$row['coarse_value'],
                    'goal_id' => (int)$row['goal_id'],
                    'revenue_override' => $row['revenue_override'] === null ? null : (string)$row['revenue_override'],
                    'effective_at' => (int)$row['effective_at'],
                    'retired_at' => $row['retired_at'] === null ? null : (int)$row['retired_at'],
                ];
            }
            $stmt->close();
        }

        $goals = [];
        $goalIds = array_values(array_unique(array_column($meanings, 'goal_id')));
        if ($goalIds !== []) {
            $marks = implode(', ', array_fill(0, count($goalIds), '?'));
            $stmt = $this->prepare(
                "SELECT g.goal_id, g.name, v.definition FROM 202_goals g
                 LEFT JOIN 202_goal_versions v ON v.goal_id = g.goal_id AND v.version = g.current_version
                 WHERE g.user_id = ? AND g.goal_id IN ($marks)"
            );
            $this->bind($stmt, 'i' . str_repeat('i', count($goalIds)), $this->userId, ...$goalIds);
            $this->execute($stmt, 'Encoded goals query failed');
            $result = $this->result($stmt);
            while ($row = $result->fetch_assoc()) {
                $goals[(int)$row['goal_id']] = [
                    'event_name' => (string)$row['name'],
                    'revenue' => self::fixedValueOf($row['definition']),
                ];
            }
            $stmt->close();
            foreach ($goalIds as $goalId) {
                if (!isset($goals[$goalId])) {
                    // A goal an encoding names cannot be archived away or
                    // deleted, so this is damage: say so, and let the value
                    // count as undecoded rather than as some other goal.
                    error_log('p202 app report: a SKAN encoding names goal ' . $goalId . ', which does not exist');
                }
            }
        }

        return [new SkanEncodingTimeline($meanings), $goals];
    }

    /**
     * The app a meaning applies to, for SkanEncodingTimeline: 0 for the
     * account-wide set; the App Store id for a registration's (from the
     * registration for a current encoding, from the row for a history one);
     * and, when that cannot be read, -registration_id — logged, and matched
     * by no postback, because the alternative is decoding it as some other
     * app's or as account-wide.
     *
     * @param array<string, mixed> $row
     */
    private static function meaningApp(array $row): int
    {
        $registrationId = (int)$row['registration_id'];
        if ($registrationId === 0) {
            return 0;
        }
        if ($row['app_id'] !== null) {
            $appId = AppIdentity::appleKey((string)$row['app_id']);
            if ($appId !== null) {
                return (int)$appId;
            }
        } elseif ($row['app_platform'] === AppIdentity::IOS) {
            $appId = AppIdentity::appleKey((string)$row['app_key']);
            if ($appId !== null) {
                return (int)$appId;
            }
        }
        error_log('p202 app report: a SKAN encoding meaning of registration ' . $registrationId
            . ' names no readable iOS app; it decodes no postback');

        return -$registrationId;
    }

    /** A goal's fixed value as a decimal string, or '0' when it has none. */
    private static function fixedValueOf(mixed $definitionJson): string
    {
        if (!is_string($definitionJson)) {
            return '0';
        }
        try {
            $definition = \Prosper202\Goals\GoalDefinition::fromJson($definitionJson);
        } catch (\Prosper202\Goals\InvalidGoalDefinition) {
            return '0';
        }

        return $definition->valueType === 'fixed' && $definition->valueUnits !== null
            ? \Prosper202\Conversion\Ledger\Amount::fromUnits($definition->valueUnits)
            : '0';
    }

    /**
     * Name each registration group: app_name, platform and app_key beside
     * its id. A group whose registration is gone (its postbacks were
     * unlinked when it was deleted) carries nulls.
     *
     * @param array<string, array<string, mixed>> $groupsOut
     */
    private function attachRegistrations(array &$groupsOut): void
    {
        $sql = 'SELECT registration_id, app_name, platform, app_key FROM 202_app_registrations WHERE user_id = ?';
        $stmt = $this->prepare($sql);
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Registration names query failed');
        $result = $this->result($stmt);
        $registrations = [];
        while ($row = $result->fetch_assoc()) {
            $registrations[(int)$row['registration_id']] = $row;
        }
        $stmt->close();

        foreach ($groupsOut as &$group) {
            $registration = $registrations[(int)($group['registration_id'] ?? 0)] ?? null;
            $group['app_name'] = $registration === null ? null : ResponseSanitizer::cleanVisitorString((string)$registration['app_name']);
            $group['platform'] = $registration === null ? null : (string)$registration['platform'];
            $group['app_key'] = $registration === null ? null : (string)$registration['app_key'];
        }
        unset($group);
    }
}
