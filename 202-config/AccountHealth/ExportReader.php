<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

use Prosper202\Destinations\MinorUnits;
use Prosper202\Report\TsvCell;

/**
 * Reads a Google Ads export for the account health check: a Google Ads
 * Editor export, or reports downloaded from Google Ads (campaigns, keywords,
 * search terms, negative keywords, ads) pasted one after another with a blank
 * line between. Each block finds its own header row (title and date lines
 * above it are fine, totals rows are skipped), and each row is sorted into a
 * campaign, ad group, keyword, negative, ad or search term by the columns it
 * fills, so a whole Editor export reads as one paste.
 *
 * The answer is an AccountExport. A paste with nothing to read is refused
 * with the reason (\InvalidArgumentException), never read as an empty account.
 */
final class ExportReader
{
    public const string NO_CAMPAIGN = '(no campaign name)';

    /** Column key => the header names (normalized) that mean it. */
    public const array COLUMNS = [
        'campaign' => ['campaign', 'campaign name'],
        'ctype' => ['campaign type', 'advertising channel type', 'campaign type name'],
        'networks' => ['networks', 'network settings', 'networks setting'],
        'budget' => ['budget', 'daily budget', 'budget amount', 'campaign daily budget', 'avg daily budget'],
        'bid' => ['bid strategy type', 'bid strategy', 'bidding strategy', 'bidding strategy type', 'campaign bid strategy type', 'bid type'],
        'tcpa' => ['target cpa', 'target cpa bid', 'tcpa', 'target cost per action'],
        'troas' => ['target roas', 'troas'],
        'cstatus' => ['campaign status', 'campaign state'],
        'gstatus' => ['ad group status', 'ad group state'],
        'status' => ['status', 'state', 'keyword status', 'ad status', 'criterion status', 'keyword state', 'ad state'],
        'reason' => ['status reasons', 'campaign status reasons', 'primary status', 'primary status reasons'],
        'adgroup' => ['ad group', 'ad group name'],
        'keyword' => ['keyword', 'search keyword', 'keyword text', 'criterion'],
        'negkw' => ['negative keyword', 'negative keywords', 'negative keyword text'],
        'match' => ['match type', 'criterion type', 'keyword match type', 'search keyword match type'],
        'term' => ['search term', 'search query'],
        'added' => ['added excluded', 'added excluded status'],
        'qs' => ['quality score', 'qual score', 'quality score keyword'],
        'ectr' => ['expected ctr', 'exp ctr', 'expected click through rate'],
        'arel' => ['ad relevance'],
        'lp' => ['landing page experience', 'landing page exp', 'landing page exp keyword'],
        'adtype' => ['ad type'],
        'strength' => ['ad strength'],
        'approval' => ['approval status', 'policy status', 'ad approval status', 'policy'],
        'path1' => ['path 1', 'path1'],
        'path2' => ['path 2', 'path2'],
        'url' => ['final url', 'final urls'],
        'rotation' => ['ad rotation'],
        'locopt' => ['targeting method', 'location option', 'positive geo target type', 'location targeting option', 'location options'],
        'impr' => ['impr', 'impressions', 'impr '],
        'clicks' => ['clicks'],
        'cost' => ['cost', 'spend', 'amount spent'],
        'rate' => ['avg cpc', 'average cpc', 'cost per click', 'max cpc', 'max cpc bid', 'default max cpc',
            'avg cpm', 'average cpm', 'cost per thousand impressions', 'cost per 1000 impressions',
            'avg viewable cpm', 'average viewable cpm', 'avg vcpm', 'cost per thousand viewable impressions',
            'avg cpv', 'average cpv', 'cost per view', 'avg cpe', 'average cpe', 'cost per engagement',
            'cost per interaction', 'cost conv', 'cost all conv', 'cost all conversions', 'cost per all conversions',
            'cost per conv', 'cost per conversion', 'avg cpa', 'average cpa', 'avg cost', 'average cost',
            'measurable cost'],
        'currency_code' => ['currency code'],
        'currency' => ['currency'],
        'price_asset' => ['price 1', 'price 2', 'price 3', 'price 4', 'price 5', 'price 6', 'price 7', 'price 8'],
        'conv' => ['conversions', 'conv'],
        'value' => ['conv value', 'conversion value', 'conversions value', 'total conv value'],
        'is' => ['search impr share', 'search impression share', 'search imp share', 'impr share', 'impression share'],
        'lostb' => ['search lost is budget', 'search lost impr share budget', 'lost is budget', 'search budget lost is', 'search budget lost impression share', 'search lost impression share budget'],
        'lostr' => ['search lost is rank', 'search lost impr share rank', 'lost is rank', 'search rank lost is', 'search rank lost impression share', 'search lost impression share rank'],
        // Which Google Ads account the rows are in (a manager account's
        // reports carry it), so tracked sales are read for that account.
        'account' => ['account', 'account name', 'customer name'],
        'customerid' => ['customer id', 'account id'],
    ];

    /** The campaign settings a later row may fill in when an earlier one left them blank. */
    private const array CAMPAIGN_KEYS = ['ctype', 'networks', 'budget', 'bid', 'tcpa', 'troas', 'cstatus', 'reason', 'rotation', 'locopt', 'is', 'lostb', 'lostr'];

    private const array MONEY_KEYS = ['budget', 'tcpa', 'cost', 'value', 'rate'];

    private const array MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    public const string SKIP_TOTALS = 'totals row';
    public const string SKIP_NO_HEADER = 'a block with no column headers';

    private const string CAMPAIGN_TYPES = 'search|performance max|shopping|display|video|demand gen|app|smart|local|'
        . 'discovery|hotel|travel';
    private const string TOTAL_LABEL = '/\A(?:grand\s+)?totals?(?:\s*:\s*'
        . '(?:(?:filtered|selected|all(?:\s+enabled|\s+but\s+removed)?|enabled)\s+)?'
        . '(.+?)(?: in your current view)?)?\z/i';
    private const array TOTAL_ENTITIES = [
        'campaign' => 'campaigns?',
        'adgroup' => 'ad groups?',
        'ad' => 'ads?',
        'keyword' => '(?:negative |search )?keywords?|search keywords on display network',
        'term' => '(?:other |matched |unmatched )?search terms?',
    ];
    private const array TOTAL_CONTEXT = [
        'campaign', 'ctype', 'adgroup', 'keyword', 'negkw', 'term',
        'cstatus', 'gstatus', 'status', 'match', 'added', 'adtype', 'url',
        'bid', 'budget', 'tcpa', 'troas', 'networks', 'reason', 'strength', 'approval', 'path1', 'path2',
    ];
    private const array TOTAL_LABEL_COLUMNS = ['campaign', 'adgroup', 'keyword', 'negkw', 'term', 'cstatus', 'gstatus', 'status'];
    private const array ID_HEADERS = ['campaign id', 'ad group id', 'ad id', 'keyword id', 'criterion id'];
    private const array EMPTY_DIMENSIONS = ['', '--', '-', '—', '–', 'n/a'];
    private const array ADDITIVE_METRICS = ['impr', 'clicks', 'cost', 'conv', 'value'];
    private const array DELIMITERS = [TsvCell::SEPARATOR, ',', ';'];
    private const array REPORT_DIMENSIONS = ['campaign', 'adgroup', 'keyword', 'negkw', 'term', 'adtype'];

    // Match only a dimension word here. columnOf() validates the full normalized header.
    private const string REPORT_DIMENSION_TOKEN = '/(?<![a-z0-9])(?:campaign|ad|keywords?|criterion|search)(?![a-z0-9])/i';
    private const string REPORT_SEPARATOR = 'Separate pasted reports with a blank line before each new report.';
    private const string AMBIGUOUS_AD_REPORT = 'This export is ambiguous: ad text also fits a report with monetary fields. '
        . 'Separate pasted reports with a blank line. For a single ad report, include and populate its Ad ID column.';
    private const string AMBIGUOUS_TOTALS = 'The export has campaign names that could be campaign-type totals. Include campaign status and campaign IDs when you export it.';

    /** @var array<string, string>|null */
    private static ?array $lookup = null;

    /**
     * The most rows one export may hold, all kinds together. Rows, not
     * bytes, decide the memory a check takes (a keyword with a campaign of
     * its own takes about 2 KB, whatever its text): at MAX_ROWS rows of the
     * costliest kind a check takes under 70 MB, leaving a 128 MB request
     * room for the rest (ExportScaleTest). An export over it is refused,
     * not cut short.
     */
    public const int MAX_ROWS = 25_000;

    public static function read(string $text): AccountExport
    {
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        if (Numbers::trim($text) === '') {
            throw new \InvalidArgumentException('Paste a Google Ads export to start: a Google Ads Editor export, or one or more reports (campaigns, keywords, search terms, ads) pasted one after another.');
        }
        $b = new self();
        $skipped = [];
        $range = null;
        $currencies = [];
        $accounts = [];
        $customerIds = [];
        $blocks = 0;
        $rowCount = 0;
        // One block at a time, and each block's rows one at a time: the
        // export is held once, as the text it came in.
        foreach (self::chunks($text) as $chunk) {
            $hi = -1;
            $cols = [];
            $head = [];
            $delimiter = self::reportDelimiter($chunk);
            $rows = self::rows($chunk, $delimiter);
            foreach ($rows as $row) {
                $head[] = $row;
                $c = array_map([self::class, 'columnOf'], $row);
                if (count(array_diff($c, [null, 'currency', 'currency_code', 'price_asset'])) >= 2) {
                    $hi = count($head) - 1;
                    $cols = $c;
                    break;
                }
                if (count($head) === 8) {
                    break;
                }
            }
            if ($hi < 0) {
                // No header: every line may still carry the report's dates.
                $any = $head !== [];
                $chunkRange = self::rangeIn(array_map(static fn (array $r): string => implode(' ', $r), $head));
                $rows->next();
                while ($rows->valid()) {
                    $any = true;
                    $chunkRange ??= self::rangeIn([implode(' ', $rows->current())]);
                    $rows->next();
                }
                if ($any) {
                    $skipped[self::SKIP_NO_HEADER] = ($skipped[self::SKIP_NO_HEADER] ?? 0) + 1;
                }
                $range = self::combineRanges($range, $chunkRange);
                continue;
            }
            $chunkRange = self::rangeIn(array_map(static fn (array $r): string => implode(' ', $r), array_slice($head, 0, $hi)));
            $range = self::combineRanges($range, $chunkRange);
            $header = $head[$hi];
            unset($head);
            $idx = [];
            $totalContext = [];
            $labelColumn = null;
            $currencyColumns = [];
            $moneyColumns = [];
            $priceColumns = array_keys($cols, 'price_asset', true);
            foreach ($cols as $i => $k) {
                if (
                    in_array($k, self::TOTAL_CONTEXT, true)
                    || ($k !== null && preg_match('/\A[hd][0-9]+\z/', $k) === 1)
                ) {
                    $totalContext[$i] = $k;
                } elseif ($k === null && in_array(self::normalize($header[$i]), self::ID_HEADERS, true)) {
                    $totalContext[$i] = 'id';
                } elseif ($k === null && $totalContext === [] && $labelColumn === null) {
                    $labelColumn = $i;
                }
                if ($k === 'currency' || $k === 'currency_code') {
                    $currencyColumns[$i] = $k;
                    continue;
                }
                if ($k !== null && $k !== 'rate' && $k !== 'price_asset' && !isset($idx[$k])) {
                    $idx[$k] = $i;
                }
                if (in_array($k, self::MONEY_KEYS, true)) {
                    $moneyColumns[$i] = self::currencyOf($header[$i]);
                }
            }
            if (isset($idx['negkw']) && !isset($idx['keyword'])) {
                $idx['keyword'] = $idx['negkw'];
            }
            $neg = isset($idx['negkw']);
            $report = match (true) {
                isset($idx['term']) => 'term',
                isset($idx['keyword']) => 'keyword',
                self::hasAdReportColumns(array_keys($idx)) => 'ad',
                isset($idx['adgroup']) => 'adgroup',
                default => 'campaign',
            };
            $metricColumns = $report === 'campaign'
                ? array_intersect_key($idx, array_fill_keys(self::ADDITIVE_METRICS, true)) : [];
            $detailTotals = [];
            $invalidDetailMetrics = false;
            $reportedTotals = ['current view' => [], 'report' => [], 'account' => []];
            $ambiguousRows = [];
            $blockCurrencies = [];
            foreach (array_keys($idx) as $k) {
                if ($k !== 'negkw') {
                    $b->has[$k] = true;
                }
            }
            $rows->next();
            $followsReportDates = false;
            while ($rows->valid()) {
                $r = $rows->current();
                $offset = $rows->key();
                $rows->next();
                if (count(array_diff($r, [''])) === 0) {
                    continue;
                }
                if (self::mightContainReportHeader($r, $followsReportDates)) {
                    $boundaryError = self::reportBoundaryError($chunk, $offset, $rows, $r, $header, $cols, $delimiter, $followsReportDates);
                    if ($boundaryError !== null) {
                        throw new \InvalidArgumentException($boundaryError);
                    }
                }
                $followsReportDates = count($r) === 1 && self::rangeIn($r) !== null;
                foreach ($moneyColumns as $i => $_currency) {
                    if (preg_match(self::TOTAL_LABEL, $r[$i] ?? '') === 1) {
                        throw new \InvalidArgumentException('The export has a totals label in a monetary column. Include the report name and status columns when you export it.');
                    }
                }
                $total = self::totalRow($r, $totalContext, $labelColumn, $report);
                if ($total === 'ambiguous') {
                    if (count($ambiguousRows) === 12) {
                        throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
                    }
                    $ambiguousRows[] = $r;
                    continue;
                }
                if ($total !== null) {
                    if (isset($reportedTotals[$total]) && $metricColumns !== [] && count($reportedTotals[$total]) < 8) {
                        $reportedTotals[$total][] = $r;
                    }
                    $skipped[self::SKIP_TOTALS] = ($skipped[self::SKIP_TOTALS] ?? 0) + 1;
                    continue;
                }
                if (++$rowCount > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('The export has more than ' . number_format(self::MAX_ROWS) . ' rows, more than one check reads. Export fewer reports, or fewer campaigns at a time, and check the rest separately.');
                }
                self::readCurrencies($r, $moneyColumns, $currencyColumns, $priceColumns, $blockCurrencies);
                $o = [];
                foreach ($idx as $k => $i) {
                    $o[$k] = $r[$i] ?? '';
                }
                if ($metricColumns !== [] && ($o['campaign'] ?? '') !== '') {
                    try {
                        foreach (self::totalMetrics($r, $metricColumns, $moneyColumns) as $key => $amount) {
                            $detailTotals[$key] = ($detailTotals[$key] ?? 0.0) + $amount;
                        }
                    } catch (\InvalidArgumentException) {
                        $invalidDetailMetrics = true;
                    }
                }
                $o['neg'] = $neg || preg_match('/negative/i', $o['match'] ?? '') === 1;
                if (($o['account'] ?? '') !== '') {
                    $accounts[$o['account']] = true;
                }
                if (($o['customerid'] ?? '') !== '') {
                    $customerIds[$o['customerid']] = true;
                }
                $b->add($blocks, $o);
            }
            if ($ambiguousRows !== []) {
                if ($invalidDetailMetrics) {
                    throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
                }
                $metrics = static function (array $row) use (
                    $metricColumns,
                    $moneyColumns,
                    $currencyColumns,
                    $priceColumns
                ): array {
                    $units = [];
                    self::readCurrencies($row, $moneyColumns, $currencyColumns, $priceColumns, $units);

                    return ['values' => self::totalMetrics($row, $metricColumns, $moneyColumns), 'units' => $units];
                };
                $detailMask = self::reconcileTotals(
                    $detailTotals,
                    $blockCurrencies,
                    array_map($metrics, $ambiguousRows),
                    array_map($metrics, $reportedTotals['current view'] ?: $reportedTotals['report'] ?: $reportedTotals['account'])
                );
                foreach ($ambiguousRows as $i => $row) {
                    if (($detailMask & (1 << $i)) === 0) {
                        $skipped[self::SKIP_TOTALS] = ($skipped[self::SKIP_TOTALS] ?? 0) + 1;
                        continue;
                    }
                    self::readCurrencies($row, $moneyColumns, $currencyColumns, $priceColumns, $blockCurrencies);
                    $detail = ['neg' => false];
                    foreach ($idx as $key => $position) {
                        $detail[$key] = $row[$position] ?? '';
                    }
                    $b->add($blocks, $detail);
                    $rowCount++;
                }
                if ($rowCount > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('The export has more than ' . number_format(self::MAX_ROWS) . ' rows. Export fewer reports, or fewer campaigns at a time, and check the rest separately.');
                }
            }
            $currencies += $blockCurrencies;
            $blocks++;
        }
        if ($blocks === 0) {
            throw new \InvalidArgumentException('No column headers were found. Each pasted report should start with its header row (Campaign, Ad group, Keyword, Cost and so on).');
        }

        $export = $b->finish($blocks, $skipped, $range);
        $export->currencies = array_map('strval', array_keys($currencies));
        $export->accounts = array_map('strval', array_keys($accounts));
        $export->customerIds = array_map('strval', array_keys($customerIds));

        return $export;
    }

    /**
     * A label can appear in a name or status column, or in the first
     * leading label column of a customized report. A type label in a name
     * column without other detail needs reconciliation against the total.
     *
     * @param list<string> $row
     * @param array<int, string> $context
     */
    private static function totalRow(
        array $row,
        array $context,
        ?int $labelColumn,
        string $report
    ): ?string {
        $label = $labelColumn === null ? '' : strtolower($row[$labelColumn] ?? '');
        $markers = $label === '' ? [] : ['label' => $label];
        $campaignType = '';
        foreach ($context as $i => $key) {
            $value = strtolower($row[$i] ?? '');
            if (in_array($value, self::EMPTY_DIMENSIONS, true)) {
                continue;
            }
            if ($key === 'ctype') {
                $campaignType = $value;
                continue;
            }
            if (
                !in_array($key, self::TOTAL_LABEL_COLUMNS, true)
                || preg_match(self::TOTAL_LABEL, $value) !== 1
            ) {
                return null;
            }
            $markers[$key] = $value;
        }

        $structural = array_fill_keys(['label', 'cstatus', 'gstatus', 'status'], true);
        foreach (array_intersect_key($markers, $structural) + $markers as $key => $value) {
            if (preg_match(self::TOTAL_LABEL, $value, $match) !== 1) {
                continue;
            }
            $label = $match[1] ?? '';
            $entity = self::TOTAL_ENTITIES[$report];
            if ($campaignType === '' && preg_match('/\A(?:account|' . $entity . ')?\z/', $label) === 1) {
                if ($label === 'account') {
                    return 'account';
                }
                if (preg_match('/\b(?:filtered|selected)\b| in your current view\z/', $value) === 1) {
                    return 'current view';
                }

                return 'report';
            }
            if (
                preg_match('/\A(?:' . self::CAMPAIGN_TYPES . ')(?: campaigns?)?\z/', $label) !== 1
                || ($campaignType !== '' && preg_replace('/ campaigns?\z/', '', $label) !== $campaignType)
            ) {
                continue;
            }
            if (
                in_array($report, ['campaign', 'keyword'], true)
                && isset($structural[$key])
            ) {
                return 'subtotal';
            }
            if ($report === 'campaign' && $key === 'campaign') {
                return 'ambiguous';
            }
        }

        return null;
    }

    /**
     * @param list<string> $row
     * @param array<string, int> $columns
     * @param array<int, ?string> $moneyColumns
     * @return array<string, float>
     */
    private static function totalMetrics(array $row, array $columns, array $moneyColumns): array
    {
        $metrics = [];
        foreach ($columns as $key => $i) {
            $cell = $row[$i] ?? '';
            if ($cell === '' || strtolower($cell) === 'n/a') {
                continue;
            }
            if (!array_key_exists($i, $moneyColumns) && preg_match('/[\p{L}\p{Sc}]/u', $cell) === 1) {
                throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
            }
            self::parseMoneyCell($cell);
            $number = Numbers::num($cell);
            if (!is_finite($number)) {
                throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
            }
            $metrics[$key] = $number;
        }

        return $metrics;
    }

    /**
     * @param array<string, float> $detail
     * @param list<array{values: array<string, float>, units: array<string, true>}> $reported
     */
    private static function totalsAgree(array $detail, array $reported): bool
    {
        if ($detail === []) {
            return false;
        }
        foreach ($reported as $total) {
            $candidate = $total['values'];
            if (array_diff_key($candidate, $detail) !== []) {
                continue;
            }
            foreach ($detail as $key => $amount) {
                if (!isset($candidate[$key]) || abs($candidate[$key] - $amount) > 0.00001) {
                    continue 2;
                }
            }
            return true;
        }

        return false;
    }

    /**
     * Require a unique interpretation of the sparse rows. Enumerating both
     * interpretations is bounded by the twelve permitted candidate rows.
     *
     * @param array<string, float> $detail
     * @param array<string, true> $units
     * @param list<array{values: array<string, float>, units: array<string, true>}> $ambiguous
     * @param list<array{values: array<string, float>, units: array<string, true>}> $reported
     */
    private static function reconcileTotals(array $detail, array $units, array $ambiguous, array $reported): int
    {
        $match = null;
        $unitsAgree = false;
        for ($mask = 0; $mask < 1 << count($ambiguous); $mask++) {
            $sum = $detail;
            $maskUnits = $units;
            foreach ($ambiguous as $i => $row) {
                if (($mask & (1 << $i)) === 0) {
                    continue;
                }
                $maskUnits += $row['units'];
                foreach ($row['values'] as $key => $amount) {
                    $sum[$key] = ($sum[$key] ?? 0.0) + $amount;
                }
            }
            if (self::totalsAgree($sum, $reported)) {
                if ($match !== null) {
                    throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
                }
                $match = $mask;
                // Currency must support the unique numeric interpretation.
                // It cannot by itself distinguish a candidate from a subtotal.
                $unitsAgree = count($maskUnits) <= 1 && self::totalsAgree(
                    $sum,
                    array_values(array_filter(
                        $reported,
                        static fn (array $total): bool => array_diff_key($total['units'], $maskUnits) === []
                    ))
                );
            }
        }

        if ($match === null || !$unitsAgree) {
            throw new \InvalidArgumentException(self::AMBIGUOUS_TOTALS);
        }

        return $match;
    }

    /**
     * The export's blocks, split at blank lines (or lines of only
     * separators), the blank ones left out.
     *
     * @return \Generator<int, string>
     */
    private static function chunks(string $text): \Generator
    {
        $start = 0;
        $lineStart = 0;
        $field = 0;
        $canOpenQuote = true;
        $cursor = 0;
        $length = strlen($text);
        $delimiter = ',';
        $activeColumns = null;
        while ($cursor < $length) {
            if ($cursor === $lineStart) {
                $line = rtrim(substr($text, $cursor, strcspn($text, "\n", $cursor)), "\r");
                $candidate = preg_match(self::REPORT_DIMENSION_TOKEN, $line) === 1
                    ? self::headerDelimiter($line)
                    : null;
                if ($candidate !== null && ($activeColumns === null || $candidate !== $delimiter)) {
                    $columns = array_map([self::class, 'columnOf'], self::csv($line, $candidate)[0] ?? []);
                    if (
                        $activeColumns === null
                        || (
                            !self::corroboratesReportLayout($text, $delimiter, $cursor, $activeColumns, stopAtHeader: true)
                            && self::corroboratesReportLayout($text, $candidate, $cursor, $columns)
                        )
                    ) {
                        // A confirmed adjacent header can switch dialect before separator validation.
                        $delimiter = $candidate;
                        $activeColumns = $columns;
                    }
                }
            }
            $cursor += strcspn($text, "\"\n" . $delimiter, $cursor);
            if ($cursor >= $length) {
                break;
            }
            $character = $text[$cursor];
            if ($character === '"') {
                if (!$canOpenQuote) {
                    $cursor++;
                    continue;
                }
                $canOpenQuote = false;
                if (Numbers::trim(substr($text, $field, $cursor - $field)) === '') {
                    // A quoted field may contain newlines, separator-looking lines and escaped quotes.
                    do {
                        $quote = strpos($text, '"', $cursor + 1);
                        $cursor = $quote === false ? $length : $quote + 1;
                    } while ($quote !== false && ($text[$cursor] ?? '') === '"');
                    continue;
                }
            } else {
                if ($character === "\n" && preg_match('/\G\n[ \t,;]*\r?\n/', $text, $m, 0, $cursor) === 1) {
                    $chunk = substr($text, $start, $cursor - $start);
                    if (Numbers::trim($chunk) !== '') {
                        yield $chunk;
                    }
                    $cursor += strlen($m[0]) - 1;
                    $start = $cursor + 1;
                    $delimiter = ',';
                    $activeColumns = null;
                }
                if ($character === "\n") {
                    $lineStart = $cursor + 1;
                }
                $field = $cursor + 1;
                $canOpenQuote = true;
            }
            $cursor++;
        }
        $chunk = substr($text, $start);
        if (Numbers::trim($chunk) !== '') {
            yield $chunk;
        }
    }

    /** @param list<string> $cells */
    private static function mightContainReportHeader(array $cells, bool $followsReportDates): bool
    {
        return $followsReportDates || preg_grep(self::REPORT_DIMENSION_TOKEN, $cells) !== [];
    }

    /**
     * Require a data row corroborating the candidate unless a date preamble marks the boundary.
     * Missing metrics still corroborate a new layout when the header cannot be an active data row.
     * @param \Generator<int, list<string>> $rows
     * @param list<string> $current
     * @param list<string> $activeHeader
     * @param list<?string> $activeColumns
     */
    private static function reportBoundaryError(
        string $chunk,
        int $offset,
        \Generator $rows,
        array $current,
        array $activeHeader,
        array $activeColumns,
        string $activeDelimiter,
        bool $followsReportDates
    ): ?string {
        $next = $rows->current() ?? [];
        $nextOffset = $rows->key() ?? strlen($chunk);
        $rawHeader = substr($chunk, $offset, $nextOffset - $offset);
        foreach (self::DELIMITERS as $delimiter) {
            $sameDelimiter = $delimiter === $activeDelimiter;
            if (!$sameDelimiter && !str_contains($rawHeader, $delimiter)) {
                continue;
            }
            $header = $sameDelimiter ? $current : (self::csv($rawHeader, $delimiter)[0] ?? []);
            $columns = array_map([self::class, 'columnOf'], $header);
            $hasReportColumns = self::hasReportColumns($columns);
            $settingsWithMoney = self::hasCampaignSettingsColumns($columns)
                && array_intersect(self::MONEY_KEYS, $columns) !== [];
            if (!$hasReportColumns && !$settingsWithMoney) {
                continue;
            }
            $changesHeaderUnit = self::changesHeaderUnit($activeHeader, $activeColumns, $header, $columns);
            $monetarySettings = $settingsWithMoney && ($columns !== $activeColumns || $changesHeaderUnit);
            if (!$hasReportColumns && !$monetarySettings) {
                continue;
            }
            if ($followsReportDates) {
                return self::REPORT_SEPARATOR;
            }
            if ($next === []) {
                continue;
            }
            // Headline, keyword and campaign text can equal header aliases in a valid active row.
            $fitsActive = self::fitsReportRow($current, $activeColumns);
            $activeContinues = $sameDelimiter
                ? ($fitsActive && self::fitsReportRow($next, $activeColumns))
                : self::corroboratesReportLayout($chunk, $activeDelimiter, $offset, $activeColumns, stopAtHeader: true);
            $newNegativeReport = self::hasNegativeReportColumns($columns) && !in_array('negkw', $activeColumns, true);
            $currencyColumns = array_intersect($columns, ['currency_code', 'currency']);
            $movesCurrency = $currencyColumns !== []
                && $currencyColumns !== array_intersect($activeColumns, ['currency_code', 'currency'])
                && array_intersect(self::MONEY_KEYS, $columns) !== [];
            if ($activeContinues && !$newNegativeReport && !$changesHeaderUnit && !$movesCurrency && !$monetarySettings) {
                continue;
            }
            $activeIsAd = self::hasAdReportColumns($activeColumns);
            $candidateContinues = self::corroboratesReportLayout(
                $chunk,
                $delimiter,
                $offset,
                $columns,
                $activeContinues,
                requireRowCurrency: $activeContinues && $movesCurrency && !$changesHeaderUnit && !$monetarySettings,
                requireSettingsMoney: $monetarySettings
            );
            if (!$candidateContinues) {
                continue;
            }
            if ($activeContinues && $activeIsAd) {
                $adIdColumn = array_search('ad id', array_map([self::class, 'normalize'], $activeHeader), true);
                if (
                    $adIdColumn !== false
                    && preg_match('/\A[1-9][0-9]*\z/', $current[$adIdColumn] ?? '') === 1
                    && preg_match('/\A[1-9][0-9]*\z/', $next[$adIdColumn] ?? '') === 1
                ) {
                    continue;
                }

                if (!$changesHeaderUnit && ($movesCurrency || $monetarySettings)) {
                    return self::AMBIGUOUS_AD_REPORT;
                }
            }

            return self::REPORT_SEPARATOR;
        }

        return null;
    }

    /**
     * @param list<string> $activeHeader
     * @param list<?string> $activeColumns
     * @param list<string> $header
     * @param list<?string> $columns
     */
    private static function changesHeaderUnit(array $activeHeader, array $activeColumns, array $header, array $columns): bool
    {
        $activeUnits = [];
        foreach ($activeColumns as $i => $key) {
            if (in_array($key, self::MONEY_KEYS, true) && ($unit = self::currencyOf($activeHeader[$i])) !== null) {
                $activeUnits[$unit] = true;
            }
        }
        foreach ($columns as $i => $key) {
            if (in_array($key, self::MONEY_KEYS, true) && ($unit = self::currencyOf($header[$i])) !== null) {
                if (!isset($activeUnits[$unit])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<?string> $columns */
    private static function hasReportColumns(array $columns): bool
    {
        return self::hasNegativeReportColumns($columns)
            || (array_intersect(self::REPORT_DIMENSIONS, $columns) !== []
                && array_intersect(self::ADDITIVE_METRICS, $columns) !== []);
    }

    /** @param list<?string> $columns */
    private static function hasAdReportColumns(array $columns): bool
    {
        return array_intersect(['adtype', 'strength'], $columns) !== []
            || preg_grep('/\A[hd][0-9]+\z/', array_filter($columns)) !== [];
    }

    /** @param list<?string> $columns */
    private static function hasNegativeReportColumns(array $columns): bool
    {
        return in_array('negkw', $columns, true)
            && in_array('match', $columns, true)
            && array_intersect(['campaign', 'adgroup'], $columns) !== [];
    }

    /** @param list<?string> $columns */
    private static function hasCampaignSettingsColumns(array $columns): bool
    {
        return in_array('campaign', $columns, true)
            && array_intersect(['cstatus', 'status', 'ctype'], $columns) !== []
            && array_diff($columns, [null, 'campaign', 'status', 'currency', 'currency_code', ...self::CAMPAIGN_KEYS]) === [];
    }

    /** @param list<?string> $columns @param list<string> $row */
    private static function corroboratesCampaignSettings(array $columns, array $row): bool
    {
        $campaign = $row[array_search('campaign', $columns, true)] ?? '';
        if (in_array(strtolower($campaign), self::EMPTY_DIMENSIONS, true)) {
            return false;
        }
        $statuses = [
            'enabled', 'paused', 'removed', 'eligible', 'eligible limited', 'not eligible',
            'limited by budget', 'budget limited', 'limited budget', 'limited', 'pending', 'ended',
        ];
        foreach (array_keys(array_intersect($columns, ['cstatus', 'status'])) as $i) {
            if (in_array(self::normalize($row[$i] ?? ''), $statuses, true)) {
                return true;
            }
        }
        $typeColumn = array_search('ctype', $columns, true);
        $type = $typeColumn === false ? '' : self::normalize($row[$typeColumn] ?? '');

        return preg_match('/\A(?:' . self::CAMPAIGN_TYPES . ')\z/', $type) === 1;
    }

    /** @param list<?string> $columns */
    private static function corroboratesReportLayout(
        string $text,
        string $delimiter,
        int $offset,
        array $columns,
        bool $needsCoverage = false,
        bool $stopAtHeader = false,
        bool $requireRowCurrency = false,
        bool $requireSettingsMoney = false
    ): bool {
        $rows = self::rows($text, $delimiter, $offset);
        $rows->rewind();
        $rows->next();
        $hasEvidence = false;
        // A foreign separator can split an active-looking label into several
        // text fields. A performance layout needs one of its own measured values.
        $needsObservedValue = $needsCoverage || ($stopAtHeader && array_intersect(self::ADDITIVE_METRICS, $columns) !== []);
        for (; $rows->valid(); $rows->next()) {
            $row = $rows->current();
            if ($stopAtHeader && self::mightContainReportHeader($row, false)) {
                if (self::hasReportColumns(array_map([self::class, 'columnOf'], $row))) {
                    return false;
                }
            }
            if (!self::fitsReportRow($row, $columns)) {
                if (!$hasEvidence) {
                    return false;
                }
                // A later header can end an already measured layout. Validate
                // its own rows too, so an ordinary active-only row can still
                // disprove a sequence of header-like ads or keywords.
                $columns = array_map([self::class, 'columnOf'], $row);
                if (!self::hasReportColumns($columns) && !self::hasCampaignSettingsColumns($columns)) {
                    return false;
                }
                $hasEvidence = false;
                $requireRowCurrency = false;
                $requireSettingsMoney = false;
                continue;
            }
            if (self::hasNegativeReportColumns($columns)) {
                // A negative report needs a keyword and match type in its own columns.
                $keyword = $row[array_search('negkw', $columns, true)] ?? '';
                $match = $row[array_search('match', $columns, true)] ?? '';
                if ($match !== '' && preg_match('/\A(?:(?:campaign|ad group) )?(?:negative )?(?:exact|phrase|broad)(?: match)?\z/', self::normalize($match)) !== 1) {
                    return false;
                }
                $rowHasEvidence = !in_array(strtolower($keyword), self::EMPTY_DIMENSIONS, true) && $match !== '';
            } elseif (self::hasCampaignSettingsColumns($columns)) {
                $rowHasEvidence = self::corroboratesCampaignSettings($columns, $row)
                    && (!$requireSettingsMoney || self::fitsReportRow($row, $columns, true, $requireRowCurrency));
            } else {
                // A dimension-only row can precede measured evidence.
                $rowHasEvidence = count($row) > 1 && (
                    !$needsObservedValue || self::fitsReportRow($row, $columns, true, $requireRowCurrency)
                );
            }
            if ($rowHasEvidence) {
                if (!$needsCoverage) {
                    return true;
                }
                $hasEvidence = true;
            }
        }

        // When the active layout still fits, verify that later rows also fit
        // the candidate before treating it as a second report.
        return $hasEvidence;
    }

    /** @param list<string> $row @param list<?string> $columns */
    private static function fitsReportRow(
        array $row,
        array $columns,
        bool $needsMetric = false,
        bool $requireRowCurrency = false
    ): bool {
        // Exports may omit trailing empty cells.
        if (count($row) > count($columns)) {
            return false;
        }
        $hasDimension = false;
        $hasMetric = false;
        $hasMoney = false;
        $hasCurrency = false;
        $measureMoney = $requireRowCurrency || ($needsMetric && self::hasCampaignSettingsColumns($columns));
        foreach ($columns as $i => $key) {
            $cell = $row[$i] ?? '';
            if (in_array(strtolower($cell), self::EMPTY_DIMENSIONS, true)) {
                continue;
            }
            $hasDimension = $hasDimension || in_array($key, self::REPORT_DIMENSIONS, true);
            if ($requireRowCurrency && ($key === 'currency_code' || $key === 'currency')) {
                $hasCurrency = $hasCurrency || MinorUnits::supports(strtoupper($cell));
            }
            $isMoney = in_array($key, self::MONEY_KEYS, true);
            if (!in_array($key, self::ADDITIVE_METRICS, true) && !($measureMoney && $isMoney)) {
                continue;
            }
            if (!$isMoney && preg_match('/[\p{L}\p{Sc}]/u', $cell) === 1) {
                return false;
            }
            try {
                $codes = self::parseMoneyCell($cell);
                if ($requireRowCurrency && $isMoney) {
                    foreach ($codes as $code) {
                        $hasCurrency = $hasCurrency || MinorUnits::supports($code);
                    }
                }
            } catch (\InvalidArgumentException) {
                return false;
            }
            if (!is_finite(Numbers::num($cell))) {
                return false;
            }
            $hasMetric = true;
            $hasMoney = $hasMoney || $isMoney;
        }

        return $hasDimension
            && (!$needsMetric || $hasMetric)
            && (!$requireRowCurrency || ($hasCurrency && $hasMoney));
    }

    /** The column a header names, or null: headlines and descriptions are h1…h15, d1…d4, their pins hp1, dp1. */
    public static function columnOf(string $header): ?string
    {
        if (self::$lookup === null) {
            self::$lookup = [];
            foreach (self::COLUMNS as $k => $names) {
                foreach ($names as $n) {
                    self::$lookup[$n] ??= $k;
                }
            }
        }
        $n = self::normalize($header);
        if (isset(self::$lookup[$n])) {
            return self::$lookup[$n];
        }
        // Related conversion metrics supply currency evidence without replacing
        // the primary Cost or Conv. value columns used by the audit.
        $metric = (string) preg_replace('/ by (?:conv|conversions?) time\z/', '', $n);
        if (
            ($metric !== $n && in_array(self::$lookup[$metric] ?? null, self::MONEY_KEYS, true))
            || preg_match('/\A(?:
                  (?:(?:all|total|cross\x20device|view\x20through|engaged\x20view)\x20)?
                  (?:(?:conv|conversions?)\x20)?value
                  (?:\x20(?:per\x20)?(?:all\x20)?(?:conv|conversions?|clicks?|interactions?))?
                | cost\x20(?:per\x20)?(?:all\x20)?(?:conv|conversions?|clicks?|interactions?)
            )\z/x', $metric) === 1
        ) {
            return 'rate';
        }
        if (preg_match('/^headline ([0-9]{1,2})$/D', $n, $m) === 1) {
            return 'h' . $m[1];
        }
        if (preg_match('/^headline ([0-9]{1,2}) (position|pinned field|pin)$/D', $n, $m) === 1) {
            return 'hp' . $m[1];
        }
        if (preg_match('/^description ([0-9])$/D', $n, $m) === 1 || preg_match('/^description line ([0-9])$/D', $n, $m) === 1) {
            return 'd' . $m[1];
        }
        if (preg_match('/^description ([0-9]) (position|pinned field|pin)$/D', $n, $m) === 1) {
            return 'dp' . $m[1];
        }

        return null;
    }

    /** The currency a header names in brackets, "Cost (EUR)", or null. */
    public static function currencyOf(string $header): ?string
    {
        return preg_match('/\(([A-Za-z]{3})\)\s*$/', $header, $m) === 1 ? strtoupper($m[1]) : null;
    }

    /**
     * Currency in a price asset applies to the asset, not to the account's spend.
     *
     * @param list<string> $row
     * @param array<int, ?string> $moneyColumns
     * @param array<int, string> $currencyColumns
     * @param list<int> $priceColumns
     * @param array<string, true> $currencies
     */
    private static function readCurrencies(
        array &$row,
        array $moneyColumns,
        array $currencyColumns,
        array $priceColumns,
        array &$currencies,
    ): void {
        $isPriceAsset = false;
        foreach ($priceColumns as $i) {
            if (($row[$i] ?? '') !== '') {
                $isPriceAsset = true;
                break;
            }
        }
        $hasMoney = false;
        $amountCurrencies = [];
        foreach (array_keys($moneyColumns) as $i) {
            $cell = $row[$i] ?? '';
            if ($cell === '') {
                continue;
            }
            $codes = self::parseMoneyCell($cell);
            $amount = Numbers::num($cell);
            if (!is_finite($amount) || ($isPriceAsset && $amount === 0.0)) {
                continue;
            }
            $hasMoney = true;
            $row[$i] = $cell;
            $amountCurrencies += array_fill_keys($codes, true);
        }
        if (!$hasMoney) {
            return;
        }
        // A populated reporting row uses the column units even when a metric is blank.
        $currencies += array_fill_keys(array_filter($moneyColumns), true) + $amountCurrencies;
        foreach ($currencyColumns as $i => $key) {
            $code = strtoupper(Numbers::trim($row[$i] ?? ''));
            if ($code === '' || ($key === 'currency' && $isPriceAsset)) {
                continue;
            }
            if (preg_match('/\A[A-Z]{3}\z/', $code) !== 1) {
                throw new \InvalidArgumentException('The export has an invalid Currency code; use three-letter codes such as EUR.');
            }
            $currencies[$code] = true;
        }
    }

    /** @return list<string> explicit codes in an amount, leaving its signed number in `$cell` */
    private static function parseMoneyCell(string &$cell): array
    {
        if (preg_match('/[0-9]/', $cell) !== 1) {
            return [];
        }
        if (preg_match('/[0-9][^\r\n]*\p{Sc}[^\r\n]*[0-9]/u', $cell) === 1) {
            throw new \InvalidArgumentException('The export has an invalid currency amount; use a value such as EUR 12.50.');
        }
        $symbolsRemoved = (string) preg_replace('/\p{Sc}/u', '', str_replace('−', '-', $cell));
        $codes = [];
        $number = preg_replace_callback(
            '/(\A[\s\p{Z}(+-]*)([A-Z]{3})(?=[\s\p{Z}(+-]*[0-9.,])|(?<=[0-9.,)])[\s\p{Z}]*([A-Z]{3})(?=[\s\p{Z})]*\z)/iu',
            static function (array $match) use (&$codes): string {
                $codes[] = strtoupper($match[3] ?? $match[2]);

                return $match[1];
            },
            $symbolsRemoved,
        );
        $number = Numbers::trim($number ?? '');
        $unsigned = Numbers::trim(
            str_starts_with($number, '(') && str_ends_with($number, ')')
                ? substr($number, 1, -1)
                : (string) preg_replace('/\A[+-]/', '', $number),
        );
        // Match the whole amount before Numbers::num reads it. Preserve the
        // thousands separators seen in existing CSV and spreadsheet exports.
        if (
            preg_match('/\A(?:
               [0-9]+(?:\.[0-9]+|,[0-9]{1,2})?
              |\.[0-9]+
              |[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?
              |[0-9]{1,3}(?:;[0-9]{3})+(?:\.[0-9]+)?
              |[1-9][0-9]{0,2}(?:\.[0-9]{3})+(?:,[0-9]+)?
              |[0-9]{1,3}(?:[\x20\x{00A0}\x{202F}][0-9]{3})+(?:\.[0-9]+|,[0-9]{1,2})?
            )\z/ux', $unsigned) !== 1
        ) {
            throw new \InvalidArgumentException('The export has an invalid currency amount; use a value such as EUR 12.50.');
        }
        $cell = $number;

        return $codes;
    }

    private static function normalize(string $h): string
    {
        $n = mb_strtolower($h, 'UTF-8');
        $n = (string) preg_replace('/\s*\((usd|eur|gbp|cad|aud|[a-z]{3})\)\s*$/u', '', $n);
        $n = (string) preg_replace('/[^a-z0-9%]+/', ' ', $n);

        return trim($n, ' ');
    }

    /**
     * Splits delimited text into rows of trimmed cells. A cell that starts
     * with a quote (after blanks) runs to its closing quote, "" inside it
     * being one quote.
     *
     * Whether the cell so far is blank is asked once it is not: a cell
     * that is not blank stays so as it grows, and asking at every quote
     * made a long cell of quotes take minutes (ExportScaleTest).
     *
     * @return \Generator<int, list<string>>
     */
    private static function rows(string $text, string $d, int $offset = 0): \Generator
    {
        $row = [];
        $cell = '';
        $filled = false;
        $q = false;
        $len = strlen($text);
        for ($i = $offset; $i < $len; $i++) {
            $c = $text[$i];
            if ($q) {
                if ($c === '"') {
                    if (($text[$i + 1] ?? '') === '"') {
                        $cell .= '"';
                        $i++;
                    } else {
                        $q = false;
                    }
                } else {
                    $cell .= $c;
                }
                continue;
            }
            if ($c === '"' && !$filled) {
                if (Numbers::trim($cell) === '') {
                    $q = true;
                    $cell = '';
                    continue;
                }
                $filled = true;
            }
            if ($c === $d) {
                $row[] = Numbers::trim($cell);
                $cell = '';
                $filled = false;
                continue;
            }
            if ($c === "\r") {
                continue;
            }
            if ($c === "\n") {
                $row[] = Numbers::trim($cell);
                yield $offset => $row;
                $offset = $i + 1;
                $row = [];
                $cell = '';
                $filled = false;
                continue;
            }
            $cell .= $c;
        }
        if ($cell !== '' || $row !== []) {
            $row[] = Numbers::trim($cell);
            yield $offset => $row;
        }
    }

    /**
     * Splits delimited text into rows of trimmed cells (rows()).
     *
     * @return list<list<string>>
     */
    public static function csv(string $text, string $d): array
    {
        return iterator_to_array(self::rows($text, $d), false);
    }

    private static function reportDelimiter(string $text): string
    {
        // A later report using another delimiter must not hide the first report's header from the reader.
        foreach (array_slice(preg_split('/\r?\n/', $text, 9) ?: [], 0, 8) as $line) {
            $delimiter = self::headerDelimiter($line);
            if ($delimiter !== null) {
                return $delimiter;
            }
        }

        return self::sniff($text);
    }

    private static function headerDelimiter(string $line): ?string
    {
        $best = null;
        $matches = 1;
        foreach (self::DELIMITERS as $delimiter) {
            if (!str_contains($line, $delimiter)) {
                continue;
            }
            $cells = self::csv($line, $delimiter)[0] ?? [];
            $columns = array_unique(array_filter(array_map([self::class, 'columnOf'], $cells)));
            if (count($columns) > $matches && array_intersect(self::REPORT_DIMENSIONS, $columns) !== []) {
                $best = $delimiter;
                $matches = count($columns);
            }
        }

        return $best;
    }

    /** Tab, comma or semicolon: the one that gives the most lines the same, widest cell count. */
    public static function sniff(string $text): string
    {
        $lines = array_values(array_filter(
            array_slice(preg_split('/\r?\n/', $text) ?: [], 0, 30),
            static fn (string $l): bool => Numbers::trim($l) !== ''
        ));
        $best = ',';
        $score = -1.0;
        foreach (self::DELIMITERS as $d) {
            $n = array_map(static fn (string $l): int => count(self::csv($l, $d)[0] ?? []), $lines);
            $top = max([0, ...$n]);
            $s = $top > 1 ? count(array_filter($n, static fn (int $x): bool => $x === $top)) * log($top) : 0.0;
            if ($s > $score) {
                $best = $d;
                $score = $s;
            }
        }

        return $best;
    }

    /**
     * The date range a report's title lines give ("November 1, 2026 -
     * November 30, 2026"), or null.
     *
     * @param list<string> $lines
     * @return array{from: string, to: string, days: int}|null
     */
    private static function rangeIn(array $lines): ?array
    {
        foreach ($lines as $l) {
            if (preg_match('/([A-Za-z]{3,9})\.? ([0-9]{1,2}), ([0-9]{4})\s*[-–—]\s*([A-Za-z]{3,9})\.? ([0-9]{1,2}), ([0-9]{4})/u', $l, $m) !== 1) {
                continue;
            }
            $ma = self::MONTHS[strtolower(substr($m[1], 0, 3))] ?? null;
            $mb = self::MONTHS[strtolower(substr($m[4], 0, 3))] ?? null;
            if ($ma === null || $mb === null) {
                continue;
            }
            $utc = new \DateTimeZone('UTC');
            $a = (new \DateTimeImmutable('2000-01-01', $utc))->setDate((int) $m[3], $ma, (int) $m[2]);
            $b = (new \DateTimeImmutable('2000-01-01', $utc))->setDate((int) $m[6], $mb, (int) $m[5]);

            return [
                'from' => $a->format('Y-m-d'),
                'to' => $b->format('Y-m-d'),
                'days' => (int) Numbers::round(($b->getTimestamp() - $a->getTimestamp()) / 86400) + 1,
            ];
        }

        return null;
    }

    private static function dead(string $s): bool
    {
        return preg_match('/paused|removed|deleted|ended|disabled|inactive/i', $s) === 1;
    }

    /** A keyword's text without match-type brackets or quotes, lowercased and single-spaced. */
    public static function keywordText(string $k): string
    {
        $k = (string) preg_replace('/^[\["]+|[\]"]+$/', '', $k);
        $k = (string) preg_replace('/[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $k);

        return mb_strtolower(Numbers::trim($k), 'UTF-8');
    }

    /** @param array<string, mixed> $r */
    private static function matchOf(array $r): string
    {
        $m = strtolower((string) ($r['match'] ?? ''));
        $k = (string) ($r['keyword'] ?? '');
        if (str_contains($m, 'exact')) {
            return 'exact';
        }
        if (str_contains($m, 'phrase')) {
            return 'phrase';
        }
        if (str_contains($m, 'broad')) {
            return 'broad';
        }
        if (preg_match('/^\[.*\]$/s', $k) === 1) {
            return 'exact';
        }
        if (preg_match('/^".*"$/s', $k) === 1) {
            return 'phrase';
        }

        return $m !== '' ? 'broad' : '';
    }

    /** @var array<string, bool> the columns any block carried */
    private array $has = [];
    /** @var array<string, ExportCampaign> */
    private array $camps = [];
    /** @var array<string, ExportGroup> */
    private array $groups = [];
    /** @var list<ExportKeyword> */
    private array $kws = [];
    /** @var list<ExportNegative> */
    private array $negs = [];
    /** @var list<ExportAd> */
    private array $ads = [];
    /** @var list<ExportTerm> */
    private array $terms = [];
    /** @var array<string, int> */
    private array $read = ['campaigns' => 0, 'adgroups' => 0, 'keywords' => 0, 'negatives' => 0, 'ads' => 0, 'terms' => 0];
    /** @var array<string, string> one copy of each repeated name and status */
    private array $pool = [];

    private const array KIND_READ = ['camp' => 'campaigns', 'ag' => 'adgroups', 'kw' => 'keywords', 'neg' => 'negatives', 'ad' => 'ads', 'term' => 'terms'];

    private function __construct()
    {
    }

    /** The one copy of a value many rows repeat (a campaign's name, a status). */
    private function same(string $s): string
    {
        return $this->pool[$s] ??= $s;
    }

    private function camp(string $name): ExportCampaign
    {
        $k = $name !== '' ? $name : self::NO_CAMPAIGN;
        if (!isset($this->camps[$k])) {
            $c = new ExportCampaign();
            $c->name = $k;
            $c->rows = 0;
            $c->kw = 0;
            $c->statRows = 0;
            foreach (['impr', 'clicks', 'cost', 'conv', 'value'] as $s) {
                $c->$s = NAN;
            }
            $c->statusCol = '';
            $c->fromKw = false;
            foreach (self::CAMPAIGN_KEYS as $s) {
                $c->$s = '';
            }
            $this->camps[$k] = $c;
        }

        return $this->camps[$k];
    }

    private static function groupKey(string $campaign, string $adgroup): string
    {
        return $campaign . "\u{0001}" . $adgroup;
    }

    private function grp(string $c, string $g): ExportGroup
    {
        $k = self::groupKey($c, $g);
        if (!isset($this->groups[$k])) {
            $o = new ExportGroup();
            $o->campaign = $c;
            $o->name = $g;
            $o->explicit = false;
            $o->status = '';
            $this->groups[$k] = $o;
            $this->camp($c)->groups++;
        }

        return $this->groups[$k];
    }

    /**
     * Sorts one row into a campaign, ad group, keyword, negative, ad or
     * search term by the columns it fills.
     *
     * @param array<string, mixed> $r the row's cells by column key
     */
    private function add(int $bi, array $r): void
    {
        $s = fn (string $k): string => isset($r[$k]) && $r[$k] !== '' ? $this->same((string) $r[$k]) : '';
        $hasAdCopy = false;
        foreach ($r as $k => $v) {
            if (preg_match('/\A[hd][0-9]+\z/', (string) $k) === 1 && $v !== '' && $v !== false) {
                $hasAdCopy = true;
                break;
            }
        }
        if ($s('term') !== '') {
            $kind = 'term';
        } elseif ($s('keyword') !== '' && $r['neg']) {
            $kind = 'neg';
        } elseif ($s('keyword') !== '') {
            $kind = 'kw';
        } elseif ($hasAdCopy || $s('adtype') !== '' || $s('strength') !== '') {
            $kind = 'ad';
        } elseif ($s('adgroup') !== '') {
            $kind = 'ag';
        } elseif ($s('campaign') !== '') {
            $kind = 'camp';
        } else {
            return;
        }
        $this->read[self::KIND_READ[$kind]]++;
        $c = $this->camp($s('campaign'));
        $stats = [];
        foreach (self::ADDITIVE_METRICS as $k) {
            $stats[$k] = array_key_exists($k, $r) ? Numbers::num((string) $r[$k]) : NAN;
        }
        foreach (self::CAMPAIGN_KEYS as $k) {
            if ($c->$k === '' && $s($k) !== '') {
                $c->$k = $s($k);
            }
        }
        if ($kind === 'camp') {
            $c->rows++;
            $c->costColumn = $c->costColumn || array_key_exists('cost', $r);
            $c->convColumn = $c->convColumn || array_key_exists('conv', $r);
            if ($s('status') !== '' && $c->cstatus === '') {
                $c->cstatus = $s('status');
            }
            if ($s('status') !== '' && $c->statusCol === '') {
                $c->statusCol = $s('status');
            }
            // The first report to supply each metric owns it. Day rows in
            // that report add up, while overlapping totals elsewhere do not.
            $performance = false;
            $active = Numbers::hasActivity($stats['impr'], $stats['clicks'], $stats['cost'], $stats['conv']);
            $c->hasActivity = $c->hasActivity || $active;
            foreach (['impr', 'clicks'] as $field) {
                if (is_finite($stats[$field])) {
                    $c->reportCoverage[$bi][$field] = ($c->reportCoverage[$bi][$field] ?? 0.0) + $stats[$field];
                }
            }
            foreach ($stats as $metric => $value) {
                if ($active && !is_finite($value) && array_key_exists($metric, $r)) {
                    $c->incomplete[$metric][$bi] = true;
                }
                $block = $metric . 'Block';
                if (is_finite($value) && ($c->$block === null || $c->$block === $bi)) {
                    $c->$block = $bi;
                    $c->$metric = (is_finite($c->$metric) ? $c->$metric : 0.0) + $value;
                    $performance = $performance || $metric !== 'value';
                }
            }
            $c->statRows += (int) $performance;
        }
        if ($kind === 'ag') {
            $g = $this->grp($s('campaign'), $s('adgroup'));
            $g->explicit = true;
            if ($g->status === '') {
                $g->status = $s('gstatus') !== '' ? $s('gstatus') : $s('status');
            }
        }
        if ($kind === 'kw' || $kind === 'ad') {
            $g = $s('adgroup') !== '' ? $this->grp($s('campaign'), $s('adgroup')) : null;
            if ($g !== null) {
                if ($g->status === '' && $s('gstatus') !== '') {
                    $g->status = $s('gstatus');
                }
            }
            $o = $kind === 'kw' ? new ExportKeyword() : new ExportAd();
            $o->campaign = $s('campaign');
            $o->adgroup = $s('adgroup');
            $o->status = $s('status');
            $o->gstatus = $s('gstatus') !== '' ? $s('gstatus') : ($g !== null ? $g->status : '');
            $o->cstatus = $s('cstatus');
            foreach ($stats as $k => $v) {
                $o->$k = $v;
            }
            if ($o instanceof ExportKeyword) {
                $o->text = self::keywordText($s('keyword'));
                $o->raw = $s('keyword');
                $o->match = self::matchOf($r);
                $o->qs = Numbers::qualityScore($s('qs'));
                $o->ectr = $s('ectr');
                $o->arel = $s('arel');
                $o->lp = $s('lp');
                $o->url = $s('url');
                $this->kws[] = $o;
                $c->kw++;
            } else {
                $o->H = [];
                $o->HP = [];
                $o->D = [];
                $o->DP = [];
                for ($i = 1; $i <= 15; $i++) {
                    if ($s("h$i") !== '') {
                        $o->H[] = $s("h$i");
                        $o->HP[] = $s("hp$i");
                    }
                }
                for ($i = 1; $i <= 4; $i++) {
                    if ($s("d$i") !== '') {
                        $o->D[] = $s("d$i");
                        $o->DP[] = $s("dp$i");
                    }
                }
                $t = strtolower($s('adtype'));
                $o->type = str_contains($t, 'responsive search') ? 'rsa'
                    : (preg_match('/expanded text|^text ad$|^text$/', $t) === 1 ? 'eta'
                    : ($t !== '' ? 'other' : ($o->H !== [] ? 'rsa' : 'unknown')));
                $o->path1 = $s('path1');
                $o->path2 = $s('path2');
                $o->url = $s('url');
                $o->strength = $s('strength');
                $o->approval = $s('approval');
                $o->hasPins = false;
                foreach (array_keys($r) as $k) {
                    if (preg_match('/^[hd]p[0-9]/', (string) $k) === 1) {
                        $o->hasPins = true;
                        break;
                    }
                }
                $this->ads[] = $o;
            }
        }
        if ($kind === 'neg') {
            $m = $s('match');
            $k = $s('keyword');
            $n = new ExportNegative();
            $n->campaign = $s('campaign');
            $n->adgroup = $s('adgroup');
            $n->text = self::keywordText($k);
            $n->match = stripos($m, 'exact') !== false ? 'exact'
                : (stripos($m, 'phrase') !== false ? 'phrase'
                : (preg_match('/^\[.*\]$/s', $k) === 1 ? 'exact'
                : (preg_match('/^".*"$/s', $k) === 1 ? 'phrase' : 'broad')));
            $n->level = stripos($m, 'campaign') !== false || $s('adgroup') === '' ? 'campaign' : 'adgroup';
            $n->status = $s('status');
            $this->negs[] = $n;
        }
        if ($kind === 'term') {
            $t = new ExportTerm();
            $t->campaign = $s('campaign');
            $t->adgroup = $s('adgroup');
            $t->text = self::keywordText($s('term'));
            $t->raw = $s('term');
            $t->added = $s('added');
            $t->kw = self::keywordText($s('keyword'));
            foreach ($stats as $k => $v) {
                $t->$k = $v;
            }
            $this->terms[] = $t;
        }
    }

    /**
     * @param array{from: string, to: string, days: int}|null $range
     * @param array{from: string, to: string, days: int}|null $chunkRange
     * @return array{from: string, to: string, days: int}|null
     */
    private static function combineRanges(?array $range, ?array $chunkRange): ?array
    {
        if ($range !== null && $chunkRange !== null && $range !== $chunkRange) {
            throw new \InvalidArgumentException('The pasted reports cover different dates. Export each report for the same date range and paste them again.');
        }

        return $range ?? $chunkRange;
    }

    /** @param list<ExportKeyword> $keywords */
    private function fillCampaignMetrics(ExportCampaign $campaign, array $keywords): void
    {
        $needCost = $campaign->costBlock === null;
        $needConversions = $campaign->convBlock === null;
        if ($keywords === []) {
            return;
        }

        $cost = $conversions = $clicks = $impressions = 0.0;
        foreach ($keywords as $keyword) {
            $clicks += $keyword->clicks;
            $impressions += $keyword->impr;
            $cost += $keyword->cost;
            $conversions += $keyword->conv;
            $campaign->hasActivity = $campaign->hasActivity
                || Numbers::hasActivity($keyword->impr, $keyword->clicks, $keyword->cost, $keyword->conv);
        }
        $keywordOnly = $needCost && $needConversions
            && !$campaign->costColumn && !$campaign->convColumn
            && $campaign->clicksBlock === null && $campaign->imprBlock === null;
        $sameScope = $this->keywordCoverageMatches($campaign, ['impr' => $impressions, 'clicks' => $clicks])
            && ($needCost || abs($campaign->cost - $cost) < 0.005)
            && ($needConversions || abs($campaign->conv - $conversions) < 0.000001);
        $campaign->keywordScopeMatches = $keywordOnly || ($sameScope && $campaign->moneyScopesMatch);
        if (!$campaign->keywordScopeMatches) {
            return;
        }

        $bothMissing = $needCost && $needConversions;
        if ($needCost && ($bothMissing || $campaign->costColumn)) {
            $campaign->cost = $cost;
        }
        if ($needConversions && ($bothMissing || $campaign->convColumn) && is_finite($conversions)) {
            $campaign->conv = $conversions;
            $campaign->fromKw = true;
        }
    }

    /** @param array{impr: float, clicks: float} $keywordCoverage */
    private function keywordCoverageMatches(ExportCampaign $campaign, array $keywordCoverage): bool
    {
        $corroborated = [];
        foreach ($campaign->reportCoverage as $block => $coverage) {
            foreach ($coverage as $field => $amount) {
                if (isset($campaign->incomplete[$field][$block]) || $keywordCoverage[$field] !== $amount) {
                    return false;
                }
                if ($amount > 0) {
                    $corroborated[$block] = true;
                }
            }
        }

        // A different report's matching activity cannot certify the scope of retained totals.
        return $corroborated !== []
            && ($campaign->costBlock === null || isset($corroborated[$campaign->costBlock]))
            && ($campaign->convBlock === null || isset($corroborated[$campaign->convBlock]));
    }

    private function reportScopesMatch(ExportCampaign $campaign, int $first, int $second): bool
    {
        if ($first === $second) {
            return true;
        }
        $comparison = $campaign->reportCoverage[$second] ?? [];
        $shared = array_intersect_key($campaign->reportCoverage[$first] ?? [], $comparison);
        foreach ($shared as $metric => $amount) {
            if (
                isset($campaign->incomplete[$metric][$first]) || isset($campaign->incomplete[$metric][$second])
                || $amount !== $comparison[$metric]
            ) {
                return false;
            }
        }

        return Numbers::hasActivity(...array_values($shared));
    }

    private function trackedReportClicks(ExportCampaign $campaign): float
    {
        if (!$campaign->moneyScopesMatch) {
            return NAN;
        }
        $owners = array_filter(
            [$campaign->convBlock, $campaign->costBlock, $campaign->valueBlock],
            static fn (?int $block): bool => $block !== null
        );
        foreach (array_unique([...$owners, $campaign->clicksBlock]) as $block) {
            if ($block === null || isset($campaign->incomplete['clicks'][$block])) {
                continue;
            }
            $clicks = $campaign->reportCoverage[$block]['clicks'] ?? NAN;
            if (!is_finite($clicks)) {
                continue;
            }
            foreach ($owners as $owner) {
                if (!$this->reportScopesMatch($campaign, $block, $owner)) {
                    continue 2;
                }
            }

            return $clicks;
        }

        return NAN;
    }

    /**
     * @param array<string, int> $skipped
     * @param array{from: string, to: string, days: int}|null $range
     */
    private function finish(int $blocks, array $skipped, ?array $range): AccountExport
    {
        $camps = $this->camps;
        $this->pool = [];
        // The placeholder campaign goes when nothing real used it.
        if (isset($camps[self::NO_CAMPAIGN]) && count($camps) > 1) {
            $c = $camps[self::NO_CAMPAIGN];
            if ($c->rows === 0 && $c->kw === 0 && $c->groups === 0) {
                unset($camps[self::NO_CAMPAIGN]);
            }
        }
        // A campaign's keywords, by the campaign name they give, for a
        // campaign with no campaign report to take its spend from.
        $kwsOf = new RowsByKey($this->kws, static fn (ExportKeyword $k): string => $k->campaign);
        foreach ($camps as $c) {
            $c->bidL = mb_strtolower($c->bid, 'UTF-8');
            $c->smart = preg_match('/maxim[iu][sz]e conversions?\b|maxim[iu][sz]e conv|target cpa|target roas|\btcpa\b|\btroas\b|maximize conversion value|maximise conversion value/', $c->bidL) === 1;
            $c->valueBid = preg_match('/target roas|troas|conversion value/', $c->bidL) === 1;
            $c->manual = $c->bidL !== '' && !$c->smart;
            $ct = $c->ctype;
            $c->type = preg_match('/performance max|pmax/i', $ct) === 1 ? 'pmax'
                : (preg_match('/display/i', $ct) === 1 ? 'display'
                : (preg_match('/video|youtube/i', $ct) === 1 ? 'video'
                : (preg_match('/shopping/i', $ct) === 1 ? 'shopping'
                : (preg_match('/demand gen|discovery/i', $ct) === 1 ? 'demandgen'
                : (preg_match('/search/i', $ct) === 1 || $c->kw > 0 ? 'search'
                : ($ct !== '' ? 'other' : 'unknown'))))));
            $c->live = !self::dead($c->cstatus);
            // The Status column can say "Limited by budget" while Campaign
            // status says Eligible; "Eligible (limited)" needs a budget reason.
            $st = $c->cstatus . ' ' . $c->statusCol;
            $c->limited = preg_match('/limited by budget|budget limited|limited \(budget\)/i', $st . ' ' . $c->reason) === 1
                || (preg_match('/limited/i', $st) === 1 && preg_match('/budget/i', $c->reason) === 1);
            $c->isv = Numbers::share($c->is);
            $c->lostbv = Numbers::share($c->lostb);
            $c->lostrv = Numbers::share($c->lostr);
            foreach ($c->incomplete as $metric => $blocksWithGaps) {
                $block = $metric . 'Block';
                $owner = $c->$block;
                if ($owner !== null && isset($blocksWithGaps[$owner])) {
                    $c->$metric = NAN;
                }
            }
            if ($c->costBlock !== null && $c->convBlock !== null) {
                $c->moneyScopesMatch = $this->reportScopesMatch($c, $c->costBlock, $c->convBlock);
            }
            $c->utmReportClicks = $this->trackedReportClicks($c);
            $this->fillCampaignMetrics($c, $kwsOf->of($c->name));
        }
        unset($kwsOf);
        $campOf = static fn (string $name): ?ExportCampaign => $camps[$name !== '' ? $name : self::NO_CAMPAIGN] ?? null;
        $groupOf = fn (ExportKeyword|ExportAd $r): ?ExportGroup => $r->adgroup !== '' ? $this->groups[self::groupKey($r->campaign, $r->adgroup)] : null;
        foreach ($this->groups as $g) {
            $c = $campOf($g->campaign);
            $g->live = !self::dead($g->status) && !($c !== null && !$c->live);
            $g->c = $c;
            if ($c !== null && $g->live) {
                $c->liveGroups++;
            }
        }
        foreach ($this->kws as $k) {
            $c = $campOf($k->campaign);
            $k->live = !self::dead($k->status) && !self::dead($k->gstatus) && !self::dead($k->cstatus) && !($c !== null && !$c->live);
            $k->c = $c;
            $g = $groupOf($k);
            if ($g !== null) {
                $g->keywords++;
                $g->liveKeywords += (int) $k->live;
            }
        }
        foreach ($this->ads as $a) {
            $c = $campOf($a->campaign);
            $a->live = !self::dead($a->status) && !self::dead($a->gstatus) && !self::dead($a->cstatus) && !($c !== null && !$c->live);
            $g = $groupOf($a);
            if ($g !== null && $a->live) {
                $g->liveAds++;
                $g->liveRsas += (int) ($a->type === 'rsa');
            }
        }

        $export = new AccountExport(
            $blocks,
            $this->read,
            $skipped,
            $range,
            $this->has,
            array_values($camps),
            array_values($this->groups),
            $this->kws,
            $this->negs,
            $this->ads,
            $this->terms
        );
        $export->total();

        return $export;
    }
}
