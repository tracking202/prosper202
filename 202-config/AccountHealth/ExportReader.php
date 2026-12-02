<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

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
        'conv' => ['conversions', 'conv'],
        'value' => ['conv value', 'conversion value', 'conversions value', 'total conv value'],
        'is' => ['search impr share', 'search impression share', 'search imp share', 'impr share', 'impression share'],
        'lostb' => ['search lost is budget', 'search lost impr share budget', 'lost is budget', 'search budget lost is', 'search budget lost impression share', 'search lost impression share budget'],
        'lostr' => ['search lost is rank', 'search lost impr share rank', 'lost is rank', 'search rank lost is', 'search rank lost impression share', 'search lost impression share rank'],
    ];

    /** The campaign settings a later row may fill in when an earlier one left them blank. */
    private const array CAMPAIGN_KEYS = ['ctype', 'networks', 'budget', 'bid', 'tcpa', 'troas', 'cstatus', 'reason', 'rotation', 'locopt', 'is', 'lostb', 'lostr'];

    private const array MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    public const string SKIP_TOTALS = 'totals row';
    public const string SKIP_NO_HEADER = 'a block with no column headers';

    /** @var array<string, string>|null */
    private static ?array $lookup = null;

    public static function read(string $text): AccountExport
    {
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        if (Numbers::trim($text) === '') {
            throw new \InvalidArgumentException('Paste a Google Ads export to start: a Google Ads Editor export, or one or more reports (campaigns, keywords, search terms, ads) pasted one after another.');
        }
        $chunks = array_values(array_filter(
            preg_split('/\r?\n[ \t,;]*\r?\n/', $text) ?: [],
            static fn (string $c): bool => Numbers::trim($c) !== ''
        ));
        $blocks = [];
        $skipped = [];
        $range = null;
        $currencies = [];
        foreach ($chunks as $chunk) {
            $rows = self::csv($chunk, self::sniff($chunk));
            $hi = -1;
            $cols = [];
            for ($i = 0; $i < min(count($rows), 8); $i++) {
                $c = array_map([self::class, 'columnOf'], $rows[$i]);
                if (count(array_filter($c, static fn (?string $k): bool => $k !== null)) >= 2) {
                    $hi = $i;
                    $cols = $c;
                    break;
                }
            }
            $pre = array_map(
                static fn (array $r): string => implode(' ', $r),
                array_slice($rows, 0, $hi < 0 ? count($rows) : $hi)
            );
            $range ??= self::rangeIn($pre);
            if ($hi < 0) {
                if ($rows !== []) {
                    $skipped[self::SKIP_NO_HEADER] = ($skipped[self::SKIP_NO_HEADER] ?? 0) + 1;
                }
                continue;
            }
            $idx = [];
            foreach ($cols as $i => $k) {
                if ($k !== null && !isset($idx[$k])) {
                    $idx[$k] = $i;
                }
                $currency = $k !== null ? self::currencyOf($rows[$hi][$i]) : null;
                if ($currency !== null) {
                    $currencies[$currency] = true;
                }
            }
            if (isset($idx['negkw']) && !isset($idx['keyword'])) {
                $idx['keyword'] = $idx['negkw'];
            }
            $neg = isset($idx['negkw']);
            $out = [];
            foreach (array_slice($rows, $hi + 1) as $r) {
                $first = '';
                foreach ($r as $cell) {
                    if ($cell !== '') {
                        $first = $cell;
                        break;
                    }
                }
                if ($first === '') {
                    continue;
                }
                if (preg_match('/^total\b/i', $r[0] ?? '') === 1 || preg_match('/^total\b/i', $first) === 1) {
                    $skipped[self::SKIP_TOTALS] = ($skipped[self::SKIP_TOTALS] ?? 0) + 1;
                    continue;
                }
                $o = [];
                foreach ($idx as $k => $i) {
                    $o[$k] = $r[$i] ?? '';
                }
                $o['neg'] = $neg || preg_match('/negative/i', $o['match'] ?? '') === 1;
                $out[] = $o;
            }
            $blocks[] = ['cols' => array_values(array_filter(array_keys($idx), static fn (string $k): bool => $k !== 'negkw')), 'rows' => $out];
        }
        if ($blocks === []) {
            throw new \InvalidArgumentException('No column headers were found. Each pasted report should start with its header row (Campaign, Ad group, Keyword, Cost and so on).');
        }

        $export = self::build($blocks, $skipped, $range);
        $export->currencies = array_keys($currencies);

        return $export;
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
     * @return list<list<string>>
     */
    public static function csv(string $text, string $d): array
    {
        $rows = [];
        $row = [];
        $cell = '';
        $q = false;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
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
            if ($c === '"' && Numbers::trim($cell) === '') {
                $q = true;
                $cell = '';
                continue;
            }
            if ($c === $d) {
                $row[] = Numbers::trim($cell);
                $cell = '';
                continue;
            }
            if ($c === "\r") {
                continue;
            }
            if ($c === "\n") {
                $row[] = Numbers::trim($cell);
                $rows[] = $row;
                $row = [];
                $cell = '';
                continue;
            }
            $cell .= $c;
        }
        if ($cell !== '' || $row !== []) {
            $row[] = Numbers::trim($cell);
            $rows[] = $row;
        }

        return $rows;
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
        foreach ([TsvCell::SEPARATOR, ',', ';'] as $d) {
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

    /**
     * @param list<array{cols: list<string>, rows: list<array<string, mixed>>}> $blocks
     * @param array<string, int> $skipped
     * @param array{from: string, to: string, days: int}|null $range
     */
    private static function build(array $blocks, array $skipped, ?array $range): AccountExport
    {
        $has = [];
        foreach ($blocks as $b) {
            foreach ($b['cols'] as $c) {
                $has[$c] = true;
            }
        }
        /** @var array<string, \stdClass> $camps */
        $camps = [];
        /** @var array<string, \stdClass> $groups */
        $groups = [];
        $kws = [];
        $negs = [];
        $ads = [];
        $terms = [];
        $camp = static function (string $name) use (&$camps): \stdClass {
            $k = $name !== '' ? $name : self::NO_CAMPAIGN;
            if (!isset($camps[$k])) {
                $c = new \stdClass();
                $c->name = $k;
                $c->rows = 0;
                $c->kw = 0;
                $c->ag = [];
                $c->statBlock = null;
                $c->statRows = 0;
                foreach (['impr', 'clicks', 'cost', 'conv', 'value'] as $s) {
                    $c->$s = NAN;
                }
                $c->statusCol = '';
                $c->fromKw = false;
                foreach (self::CAMPAIGN_KEYS as $s) {
                    $c->$s = '';
                }
                $camps[$k] = $c;
            }

            return $camps[$k];
        };
        $grp = static function (string $c, string $g) use (&$groups): \stdClass {
            $k = $c . "\u{0001}" . $g;
            if (!isset($groups[$k])) {
                $o = new \stdClass();
                $o->campaign = $c;
                $o->name = $g;
                $o->kws = [];
                $o->ads = [];
                $o->explicit = false;
                $o->status = '';
                $o->key = $k;
                $groups[$k] = $o;
            }

            return $groups[$k];
        };
        $read = ['campaigns' => 0, 'adgroups' => 0, 'keywords' => 0, 'negatives' => 0, 'ads' => 0, 'terms' => 0];
        $kindRead = ['camp' => 'campaigns', 'ag' => 'adgroups', 'kw' => 'keywords', 'neg' => 'negatives', 'ad' => 'ads', 'term' => 'terms'];
        foreach ($blocks as $bi => $b) {
            foreach ($b['rows'] as $r) {
                $s = static fn (string $k): string => (string) ($r[$k] ?? '');
                $hasHeadline = false;
                foreach ($r as $k => $v) {
                    if (preg_match('/^h[0-9]/', (string) $k) === 1 && $v !== '' && $v !== false) {
                        $hasHeadline = true;
                        break;
                    }
                }
                if ($s('term') !== '') {
                    $kind = 'term';
                } elseif ($s('keyword') !== '' && $r['neg']) {
                    $kind = 'neg';
                } elseif ($s('keyword') !== '') {
                    $kind = 'kw';
                } elseif ($hasHeadline || $s('adtype') !== '' || $s('strength') !== '') {
                    $kind = 'ad';
                } elseif ($s('adgroup') !== '') {
                    $kind = 'ag';
                } elseif ($s('campaign') !== '') {
                    $kind = 'camp';
                } else {
                    continue;
                }
                $read[$kindRead[$kind]]++;
                $c = $camp($s('campaign'));
                $stats = [];
                foreach (['impr', 'clicks', 'cost', 'conv', 'value'] as $k) {
                    $stats[$k] = array_key_exists($k, $r) ? Numbers::num((string) $r[$k]) : NAN;
                }
                foreach (self::CAMPAIGN_KEYS as $k) {
                    if ($c->$k === '' && $s($k) !== '') {
                        $c->$k = $s($k);
                    }
                }
                if ($kind === 'camp') {
                    $c->rows++;
                    if ($s('status') !== '' && $c->cstatus === '') {
                        $c->cstatus = $s('status');
                    }
                    if ($s('status') !== '' && $c->statusCol === '') {
                        $c->statusCol = $s('status');
                    }
                    // Rows for one campaign in one report add up (a report
                    // split by day); a second report of it is not counted again.
                    $any = is_finite($stats['impr']) || is_finite($stats['clicks']) || is_finite($stats['cost']) || is_finite($stats['conv']);
                    if ($any && ($c->statBlock === null || $c->statBlock === $bi)) {
                        $c->statBlock = $bi;
                        $c->statRows++;
                        foreach (['impr', 'clicks', 'cost', 'conv', 'value'] as $k) {
                            if (is_finite($stats[$k])) {
                                $c->$k = (is_finite($c->$k) ? $c->$k : 0.0) + $stats[$k];
                            }
                        }
                    }
                }
                if ($kind === 'ag') {
                    $g = $grp($s('campaign'), $s('adgroup'));
                    $g->explicit = true;
                    if ($g->status === '') {
                        $g->status = $s('gstatus') !== '' ? $s('gstatus') : $s('status');
                    }
                    $c->ag[$g->key] = $g;
                }
                if ($kind === 'kw' || $kind === 'ad') {
                    $g = $s('adgroup') !== '' ? $grp($s('campaign'), $s('adgroup')) : null;
                    if ($g !== null) {
                        if ($g->status === '' && $s('gstatus') !== '') {
                            $g->status = $s('gstatus');
                        }
                        $c->ag[$g->key] = $g;
                    }
                    $o = new \stdClass();
                    $o->campaign = $s('campaign');
                    $o->adgroup = $s('adgroup');
                    $o->status = $s('status');
                    $o->gstatus = $s('gstatus') !== '' ? $s('gstatus') : ($g !== null ? $g->status : '');
                    $o->cstatus = $s('cstatus');
                    foreach ($stats as $k => $v) {
                        $o->$k = $v;
                    }
                    if ($kind === 'kw') {
                        $o->text = self::keywordText($s('keyword'));
                        $o->raw = $s('keyword');
                        $o->match = self::matchOf($r);
                        $o->qs = Numbers::qualityScore($s('qs'));
                        $o->ectr = $s('ectr');
                        $o->arel = $s('arel');
                        $o->lp = $s('lp');
                        $o->url = $s('url');
                        $kws[] = $o;
                        if ($g !== null) {
                            $g->kws[] = $o;
                        }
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
                        $ads[] = $o;
                        if ($g !== null) {
                            $g->ads[] = $o;
                        }
                    }
                }
                if ($kind === 'neg') {
                    $m = $s('match');
                    $k = $s('keyword');
                    $n = new \stdClass();
                    $n->campaign = $s('campaign');
                    $n->adgroup = $s('adgroup');
                    $n->text = self::keywordText($k);
                    $n->match = stripos($m, 'exact') !== false ? 'exact'
                        : (stripos($m, 'phrase') !== false ? 'phrase'
                        : (preg_match('/^\[.*\]$/s', $k) === 1 ? 'exact'
                        : (preg_match('/^".*"$/s', $k) === 1 ? 'phrase' : 'broad')));
                    $n->level = stripos($m, 'campaign') !== false || $s('adgroup') === '' ? 'campaign' : 'adgroup';
                    $n->status = $s('status');
                    $negs[] = $n;
                }
                if ($kind === 'term') {
                    $t = new \stdClass();
                    $t->campaign = $s('campaign');
                    $t->adgroup = $s('adgroup');
                    $t->text = self::keywordText($s('term'));
                    $t->raw = $s('term');
                    $t->added = $s('added');
                    $t->kw = self::keywordText($s('keyword'));
                    foreach ($stats as $k => $v) {
                        $t->$k = $v;
                    }
                    $terms[] = $t;
                }
            }
        }
        // The placeholder campaign goes when nothing real used it.
        if (isset($camps[self::NO_CAMPAIGN]) && count($camps) > 1) {
            $c = $camps[self::NO_CAMPAIGN];
            if ($c->rows === 0 && $c->kw === 0 && $c->ag === []) {
                unset($camps[self::NO_CAMPAIGN]);
            }
        }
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
            if ($c->statRows === 0) {
                // With no campaign report, spend comes from its keywords.
                $cost = 0.0;
                $conv = 0.0;
                $found = false;
                foreach ($kws as $k) {
                    if ($k->campaign === $c->name && is_finite($k->cost)) {
                        $found = true;
                        $cost += $k->cost;
                        $conv += is_finite($k->conv) ? $k->conv : 0.0;
                    }
                }
                if ($found) {
                    $c->cost = $cost;
                    $c->conv = $conv;
                    $c->fromKw = true;
                }
            }
        }
        $campOf = static fn (string $name): ?\stdClass => $camps[$name !== '' ? $name : self::NO_CAMPAIGN] ?? null;
        foreach ($groups as $g) {
            $c = $campOf($g->campaign);
            $g->live = !self::dead($g->status) && !($c !== null && !$c->live);
            $g->c = $c;
        }
        foreach ($kws as $k) {
            $c = $campOf($k->campaign);
            $k->live = !self::dead($k->status) && !self::dead($k->gstatus) && !self::dead($k->cstatus) && !($c !== null && !$c->live);
            $k->c = $c;
        }
        foreach ($ads as $a) {
            $c = $campOf($a->campaign);
            $a->live = !self::dead($a->status) && !self::dead($a->gstatus) && !self::dead($a->cstatus) && !($c !== null && !$c->live);
        }

        $export = new AccountExport(
            count($blocks),
            $read,
            $skipped,
            $range,
            $has,
            array_values($camps),
            array_values($groups),
            $kws,
            $negs,
            $ads,
            $terms
        );
        $export->total();

        return $export;
    }
}
