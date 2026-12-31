<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\RequestFlag;
use Api\V3\Support\StatementHelpers;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Database\Connection;
use Prosper202\Report\Claims\ClaimsEngine;
use Prosper202\Report\Claims\PlatformClaims;

/**
 * GET /reports/claims: what each ad platform claims it drove, beside what
 * Prosper202 counted for that traffic source over the same window and
 * filters (the platform over-claim check).
 *
 * The caller types each platform's claim, as its ads manager reports it,
 * against the traffic source it sends: `claimed_conversions=3:480,5:260`,
 * and optionally `claimed_revenue` and `claimed_view_through` in the same
 * form. Prosper202 supplies everything else: each source's own conversions,
 * revenue and cost, every source's total, and so the sales that came from
 * sources nobody claimed. Nothing is fetched from any ad platform.
 */
final class PlatformClaimsController
{
    use StatementHelpers;

    /** The most sources one check compares. */
    public const int MAX_SOURCES = 20;

    /** The largest claim, in conversions or money, one source may name. */
    private const float MAX_VALUE = 1_000_000_000_000.0;

    /** A claimed figure: digits, up to 4 decimals, no sign or thousands separators. */
    private const string VALUE = '[0-9]{1,13}(?:\.[0-9]{1,4})?';

    private const array OWN_PARAMS = ['claimed_conversions', 'claimed_revenue', 'claimed_view_through', 'click_only', 'counting'];

    /**
     * How the platforms count, as Google Ads names its conversion setting:
     * `every` purchase (Meta, TikTok and Google's purchase default), or `one`
     * per click (Google's "One", used for leads). Prosper202's side is
     * counted the same way: every counted sale, or each click that sold.
     */
    public const array COUNTING = ['every', 'one'];

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null
    ) {
    }

    /**
     * The parameters /reports/claims takes: the window and every report
     * filter but ppc_network_id (the claims name the sources), and its own.
     *
     * @return list<string>
     */
    public static function params(): array
    {
        return [...array_values(array_diff(ReportFilter::params(), ['ppc_network_id'])), ...self::OWN_PARAMS];
    }

    /**
     * @param array<string, mixed> $params the query string
     * @return array<string, mixed>
     */
    public function claims(array $params): array
    {
        if (array_key_exists('ppc_network_id', $params)) {
            throw new ValidationException('Invalid ppc_network_id', [
                'ppc_network_id' => 'Not a filter of this report: the claims name the traffic sources (claimed_conversions=ID:COUNT,...), and the other sources are what the claims are compared with',
            ]);
        }
        ReportFilter::rejectUnknown($params, self::params());

        $conversions = self::claimList($params, 'claimed_conversions', true);
        $revenue = self::claimList($params, 'claimed_revenue', false);
        $views = self::claimList($params, 'claimed_view_through', false);
        $clickOnly = RequestFlag::param($params, 'click_only', false);
        $counting = $params['counting'] ?? '';
        if ($counting === '') {
            $counting = 'every';
        }
        if (!is_string($counting) || !in_array($counting, self::COUNTING, true)) {
            throw new ValidationException('Invalid counting', [
                'counting' => 'Valid values: every (each purchase, as Meta, TikTok and Google count purchases), one (each click that converted, as Google counts with its "One" setting)',
            ]);
        }
        foreach (['claimed_revenue' => $revenue, 'claimed_view_through' => $views] as $name => $list) {
            $stray = array_diff(array_keys($list), array_keys($conversions));
            if ($stray !== []) {
                throw new ValidationException('Invalid ' . $name, [
                    $name => 'Names traffic source ' . implode(', ', $stray) . ', which claimed_conversions does not: every source claimed takes its conversions',
                ]);
            }
        }
        foreach ($views as $id => $view) {
            if ($view > $conversions[$id]) {
                throw new ValidationException('Invalid claimed_view_through', [
                    'claimed_view_through' => "Traffic source $id: view-through ($view) is more than its claimed conversions ({$conversions[$id]}); view-through is the part of the conversions credited to views",
                ]);
            }
        }
        if ($clickOnly) {
            $missingViews = array_diff_key($conversions, $views);
            if ($missingViews !== []) {
                throw new ValidationException('Invalid click_only', [
                    'click_only' => 'Click-only comparison needs claimed_view_through for every claimed source. Missing: '
                        . implode(', ', array_keys($missingViews)) . '. Enter 0 if a source reports none.',
                ]);
            }
        }

        $names = $this->sourceNames(array_keys($conversions));
        $filters = array_diff_key($params, array_flip(self::OWN_PARAMS));
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);

        // One snapshot: a sale recorded between them would be in one and not the next.
        [$summary, $breakdown, $sales] = (new Connection($this->db))->atOneMoment(static function () use ($reports, $filters, $conversions): array {
            $summary = $reports->summary($filters);
            $breakdown = $reports->breakdown($filters + [
                'breakdown' => 'ppc_network',
                'ppc_network_id' => implode(',', array_keys($conversions)),
                'limit' => (string) ReportsController::BREAKDOWN_MAX_LIMIT,
            ]);
            // A platform counts a sale it was told of and keeps it when the sale
            // is refunded later, so its claim is held to every sale and to the
            // revenue before refunds. Converting clicks undercount a click that
            // sold twice: an honest platform read as over-claiming.
            $sales = $reports->salesBySource($filters);

            return [$summary, $breakdown, $sales];
        });
        if ($breakdown['truncated'] ?? true) {
            throw new DatabaseException('The traffic source breakdown answered more rows than sources asked for');
        }

        $tracked = [];
        foreach ($names as $id => $name) {
            $tracked[$id] = ['name' => $name, 'conversions' => 0, 'revenue' => 0.0, 'refunds' => 0.0, 'cost' => 0.0];
        }
        foreach ($breakdown['data'] as $row) {
            $id = self::intOf($row['id'] ?? null);
            if ($id === null || !isset($tracked[$id])) {
                throw new DatabaseException('The traffic source breakdown answered a source not asked for');
            }
            $tracked[$id]['conversions'] = $counting === 'one'
                ? (int) $row['total_leads']
                : ($sales[$id]['conversions'] ?? 0);
            $tracked[$id]['revenue'] = (float) $row['total_income'];
            $tracked[$id]['cost'] = (float) $row['total_cost'];
            $tracked[$id]['other_currency'] = ClickCurrencies::hasMoney($row['other_currencies'] ?? []);
        }
        foreach ($tracked as $id => $_) {
            $tracked[$id]['refunds'] = $sales[$id]['refund_amount'] ?? 0.0;
        }

        $claims = [];
        foreach ($conversions as $id => $count) {
            $claims[] = ['id' => $id, 'conversions' => $count, 'revenue' => $revenue[$id] ?? null, 'view_through' => $views[$id] ?? null];
        }
        $compared = PlatformClaims::compare($claims, $tracked, [
            'conversions' => $counting === 'one'
                ? (int) $summary['data']['total_leads']
                : array_sum(array_column($sales, 'conversions')),
            'revenue' => (float) $summary['data']['total_income'],
            'refunds' => array_sum(array_column($sales, 'refund_amount')),
        ], $clickOnly);

        return $compared + [
            'counting' => $counting,
            'currency' => $summary['data']['currency'],
            'other_currencies' => $summary['other_currencies'],
            'platforms' => array_map(
                static fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'], 'window' => $p['window']],
                ClaimsEngine::PLATFORMS
            ),
        ];
    }

    /**
     * The account's traffic sources a claim can name, as sourceNames()
     * accepts them: deleted ones too, after the rest, since their clicks are
     * still in the window (Analyze › Platform Claims offers a row each).
     *
     * @return list<array{id: int, name: string, deleted: bool}>
     */
    public function sources(): array
    {
        $stmt = $this->prepare('SELECT ppc_network_id, ppc_network_name, ppc_network_deleted FROM 202_ppc_networks'
            . ' WHERE user_id = ? ORDER BY ppc_network_deleted <> 0, ppc_network_name, ppc_network_id');
        $this->bind($stmt, 'i', $this->userId);
        $this->execute($stmt, 'Traffic source list failed');
        $result = $this->resultOf($stmt, 'Traffic source list failed');
        $out = [];
        while ($row = $result->fetch_assoc()) {
            $out[] = ['id' => (int) $row['ppc_network_id'], 'name' => (string) $row['ppc_network_name'], 'deleted' => (int) $row['ppc_network_deleted'] !== 0];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Whether one claimed figure is a value claimList() reads: a number of 0
     * or more, up to 4 decimals, no thousands separators.
     */
    public static function isClaimValue(string $value): bool
    {
        return preg_match('/^' . self::VALUE . '$/', $value) === 1 && (float) $value <= self::MAX_VALUE;
    }

    /**
     * One `ID:VALUE,ID:VALUE` list, as id => value. Refuses a malformed
     * entry, an id named twice and more than MAX_SOURCES, naming the
     * parameter and the entry (CLAUDE.md #4).
     *
     * @param array<string, mixed> $params
     * @return array<int, float>
     */
    public static function claimList(array $params, string $name, bool $required): array
    {
        $raw = $params[$name] ?? '';
        if (!is_string($raw)) {
            throw new ValidationException('Invalid ' . $name, [$name => 'One value: ID:NUMBER pairs separated by commas (3:480,5:260)']);
        }
        if (trim($raw) === '') {
            if ($required) {
                throw new ValidationException('Missing ' . $name, [
                    $name => 'Required: each platform\'s claimed conversions against the traffic source it sends, as ID:NUMBER pairs separated by commas (3:480,5:260); ids from `p202 ppc-network list`',
                ]);
            }

            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if (preg_match('/^([1-9][0-9]{0,9}):(' . self::VALUE . ')$/', $entry, $m) !== 1) {
                throw new ValidationException('Invalid ' . $name, [
                    $name => "\"$entry\" is not ID:NUMBER: a traffic source id, a colon, and a number of 0 or more with up to 4 decimals and no thousands separators (3:480 or 3:1250.5)",
                ]);
            }
            $id = (int) $m[1];
            $value = (float) $m[2];
            if ($value > self::MAX_VALUE) {
                throw new ValidationException('Invalid ' . $name, [$name => "Traffic source $id: $m[2] is above " . number_format(self::MAX_VALUE, 0, '.', '')]);
            }
            if (isset($out[$id])) {
                throw new ValidationException('Invalid ' . $name, [$name => "Traffic source $id is named twice; give each source once"]);
            }
            $out[$id] = $value;
        }
        if (count($out) > self::MAX_SOURCES) {
            throw new ValidationException('Invalid ' . $name, [$name => 'At most ' . self::MAX_SOURCES . ' traffic sources in one check']);
        }

        return $out;
    }

    /**
     * Each id's traffic source name, for this account's sources only (a
     * deleted one included: its clicks are still in the window). An id that
     * is not this account's is refused by name.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function sourceNames(array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->prepare("SELECT ppc_network_id, ppc_network_name FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_id IN ($marks)");
        $this->bind($stmt, 'i' . str_repeat('i', count($ids)), $this->userId, ...$ids);
        $this->execute($stmt, 'Traffic source lookup failed');
        $result = $this->resultOf($stmt, 'Traffic source lookup failed');
        $found = [];
        while ($row = $result->fetch_assoc()) {
            $found[(int) $row['ppc_network_id']] = (string) $row['ppc_network_name'];
        }
        $stmt->close();

        $missing = array_values(array_diff($ids, array_keys($found)));
        if ($missing !== []) {
            throw new ValidationException('Unknown traffic source', [
                'claimed_conversions' => 'No traffic source ' . implode(', ', $missing) . ' in this account; ids are from `p202 ppc-network list`',
            ]);
        }
        $names = [];
        foreach ($ids as $id) {
            $names[$id] = $found[$id];
        }

        return $names;
    }

    private static function intOf(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^[0-9]+$/', $v) === 1) {
            return (int) $v;
        }

        return null;
    }
}
