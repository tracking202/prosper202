<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

use Prosper202\Report\TsvCell;

/**
 * The account health check: 55 checks over an AccountExport, each saying
 * what it found, the money involved and the fix, or that it could not run
 * and what it needs (na), or that it does not apply (skip).
 *
 * Each check is weighted 1 to 3 by how much money it usually moves. Pass
 * scores full weight, warn (review) half, fail (fix) nothing; the score is
 * the weighted share of the checks that could run, given only when at least
 * MIN_SCORED ran. Checks marked rule use practitioners' rules of thumb, not
 * Google's own rules.
 *
 * Nothing here reads the database or the network: the checks are rules.
 */
final class AccountAudit
{
    public const int MIN_SCORED = 8;

    /** What a check's money is, by kind. */
    public const array KIND = [
        'waste' => 'Spent with no conversions',
        'excess' => 'Spent above the account’s average cost',
        'stake' => 'Spend on the flagged items',
        'missed' => 'Spend you’re missing (budget room)',
        'likely' => 'Spent with no sales, less what its sales are still likely to be worth',
    ];

    /** The checks that flag spend with no sales, judged by ZeroSales unless the reference rules are asked for. */
    public const array ZERO_SALES = ['camp-zero', 'kw-waste', 'st-waste'];

    private const array POINTS = ['pass' => 1.0, 'warn' => 0.5, 'fail' => 0.0];

    private const string WASTE = '/\b(free|jobs?|careers?|salary|salaries|hiring|internship|diy|how to|what is|login|log in|sign in|torrent|crack|used|second hand|cheap|template|definition|meaning|pdf|course|courses|training|reddit|wiki|youtube)\b/';

    /**
     * Each check, in the order the answer lists them: id, area, weight,
     * title, the leak it names when its money is waste, and whether its
     * threshold is a rule of thumb.
     */
    public const array CHECKS = [
        ['conv-any', 'Measurement', 3, 'Conversions are being recorded', 'spend with no conversions recorded', false],
        ['camp-zero', 'Measurement', 3, 'No campaign spends heavily with no conversions', 'campaigns spending with no conversions', false],
        ['value', 'Measurement', 2, 'Value-based bidding has values to work with', '', false],
        ['smart-volume', 'Measurement', 2, 'Smart Bidding campaigns have enough conversions', '', true],
        ['autotag', 'Measurement', 2, 'Auto-tagging is on', '', false],
        ['goals', 'Measurement', 2, 'Only real outcomes are Primary conversion goals', '', false],
        ['ec', 'Measurement', 1, 'Enhanced conversions are on', '', false],
        ['budget-good', 'Budgets and bidding', 3, 'Campaigns that convert well aren’t held back by budget', '', false],
        ['budget-bad', 'Budgets and bidding', 1, 'Budget-limited campaigns are worth more budget', '', false],
        ['broad-smart', 'Budgets and bidding', 3, 'Broad match runs with Smart Bidding', '', false],
        ['manual-volume', 'Budgets and bidding', 1, 'Campaigns with plenty of conversions test Smart Bidding', '', true],
        ['tcpa-tight', 'Budgets and bidding', 1, 'Targets are realistic', '', true],
        ['cpa-outlier', 'Budgets and bidding', 2, 'No campaign pays far more per conversion than the rest', 'campaigns paying far above average per conversion', false],
        ['display-exp', 'Campaign settings', 2, 'Search campaigns stay on Search', '', true],
        ['partners', 'Campaign settings', 1, 'Search partners are a choice, not a default', '', true],
        ['rotation', 'Campaign settings', 1, 'Ads rotate to the better performer', '', false],
        ['location', 'Campaign settings', 2, 'Location option reaches people who are there', '', true],
        ['idle', 'Campaign settings', 1, 'Enabled campaigns actually serve', '', false],
        ['empty-camp', 'Campaign settings', 2, 'Enabled campaigns have live ad groups', '', false],
        ['kw-waste', 'Keywords', 3, 'No keyword spends heavily with no conversions', 'keywords spending with no conversions', true],
        ['qs-low', 'Keywords', 2, 'Little spend goes to keywords with a low Quality Score', '', false],
        ['qs-lp', 'Keywords', 2, 'Landing pages aren’t rated below average', '', false],
        ['qs-ad', 'Keywords', 1, 'Ads are relevant to their keywords', '', false],
        ['qs-ctr', 'Keywords', 1, 'Expected click-through rate isn’t below average', '', false],
        ['bmm', 'Keywords', 1, 'No leftover broad match modifier keywords', '', false],
        ['dupes', 'Keywords', 2, 'Each keyword lives in one place', '', false],
        ['kw-idle', 'Keywords', 1, 'Most keywords get impressions', '', true],
        ['big-groups', 'Keywords', 1, 'Ad groups are tightly themed', '', true],
        ['no-kw', 'Keywords', 2, 'Search ad groups have keywords', '', false],
        ['st-waste', 'Search terms and negatives', 3, 'No search term spends heavily with no conversions', 'search terms spending with no conversions', true],
        ['st-words', 'Search terms and negatives', 2, 'No spend on obvious non-buyer searches', 'spend on non-buyer searches', true],
        ['st-share', 'Search terms and negatives', 1, 'Most search-term spend leads somewhere', '', true],
        ['st-winners', 'Search terms and negatives', 1, 'Converting searches are keywords', '', false],
        ['neg-exist', 'Search terms and negatives', 2, 'Every Search campaign has negatives', '', false],
        ['neg-conflict', 'Search terms and negatives', 3, 'No negative blocks your own keywords', '', false],
        ['no-ads', 'Ads', 3, 'Every live ad group has a live ad', '', false],
        ['two-rsas', 'Ads', 1, 'Ad groups have two responsive search ads', '', false],
        ['strength', 'Ads', 2, 'Ads have Good or Excellent ad strength', '', false],
        ['headlines', 'Ads', 1, 'Responsive ads use most of their 15 headlines', '', true],
        ['descs', 'Ads', 1, 'Responsive ads use all 4 descriptions', '', false],
        ['length', 'Ads', 3, 'Text fits the character limits', '', false],
        ['pins', 'Ads', 1, 'Pinning is kept to a minimum', '', false],
        ['dup-h', 'Ads', 1, 'Headlines within an ad are distinct', '', false],
        ['eta', 'Ads', 1, 'No expanded text ads still running', '', false],
        ['policy', 'Ads', 3, 'No ads are disapproved', '', false],
        ['paths', 'Ads', 1, 'Ads use their display path', '', false],
        ['urls', 'Ads', 2, 'Every ad has a final URL', '', false],
        ['clutter', 'Structure', 1, 'Paused clutter is under control', '', true],
        ['concentration', 'Structure', 1, 'Spend isn’t all riding on one campaign', '', true],
        ['brand-split', 'Structure', 1, 'Brand searches have their own campaign', '', true],
        ['pmax-overlap', 'Structure', 1, 'Performance Max and Search share the budget sensibly', '', false],
        ['auto-apply', 'Only in Google Ads', 2, 'Auto-applied recommendations are ones you chose', '', false],
        ['assets', 'Only in Google Ads', 1, 'Sitelinks, callouts and snippets are in place', '', false],
        ['schedule', 'Only in Google Ads', 1, 'Ad schedule matches when you can answer', '', false],
        ['change-history', 'Only in Google Ads', 1, 'Recent changes are ones your team made', '', false],
    ];

    /**
     * One row to paste into Google Ads Editor: tab-separated like a download,
     * a tab or line break in a cell made a space, but no formula quote, since
     * Editor would keep the quote in the keyword.
     *
     * @param list<string> $cells
     */
    private static function pasteRow(array $cells): string
    {
        return implode(TsvCell::SEPARATOR, array_map(static fn (string $c): string => (string) preg_replace('/[\t\r\n]+/', ' ', $c), $cells));
    }

    /**
     * @param string $symbol what money is written with: "$", "€", "EUR "
     * @param list<string> $doubts why a row judged on Prosper202's sales
     *     may have sales it has not tracked yet (TrackedSales::doubts()): a
     *     row with none tracked that Google counted conversions on is then
     *     one to review, not to pause
     * @param bool $referenceRules judge ZERO_SALES by the reference checker's
     *     fixed thresholds (spend of 2× the average cost per conversion, 1×
     *     for a search term), which flag rows by chance alone; only the
     *     comparison with the reference (AccountAuditParityTest) asks for them
     */
    public function __construct(
        private readonly string $symbol = '$',
        private readonly array $doubts = [],
        private readonly bool $referenceRules = false,
    )
    {
    }

    /**
     * The checks run over $d, scored. $before is called with each check's id
     * before it runs (to put the counts it reads in place), and $extra are
     * results worked out elsewhere, listed and scored after the checks.
     *
     * @param list<array<string, mixed>> $extra
     *
     * @return array{
     *     results: list<array<string, mixed>>, score: ?int, raw: ?int, min: int, grade: ?string,
     *     checked: int, total: int, pass: int, warn: int, fail: int, na: int, skip: int,
     *     issues: list<array<string, mixed>>, biggest: ?array<string, mixed>, weightChecked: int, weightAll: int
     * }
     */
    public function audit(AccountExport $d, ?\Closure $before = null, array $extra = []): array
    {
        $results = [];
        foreach (self::CHECKS as [$id, $area, $weight, $title, $leak, $rule]) {
            if ($before !== null) {
                $before($id);
            }
            try {
                $r = $this->run($id, $d);
            } catch (\Throwable) {
                $r = self::na('This check couldn’t read the data in this export.');
            }
            $results[] = ['id' => $id, 'g' => $area, 'w' => $weight, 't' => $title, 'leak' => $leak, 'rule' => $rule] + $r;
        }
        foreach ($extra as $r) {
            $results[] = $r;
        }
        $scored = array_values(array_filter($results, static fn (array $r): bool => isset(self::POINTS[$r['s']])));
        $w = array_sum(array_column($scored, 'w'));
        $points = 0.0;
        foreach ($scored as $r) {
            $points += $r['w'] * self::POINTS[$r['s']];
        }
        $raw = $w > 0 ? (int) Numbers::round(100 * $points / $w) : null;
        $score = count($scored) >= self::MIN_SCORED ? $raw : null;
        $count = static fn (string $s): int => count(array_filter($results, static fn (array $r): bool => $r['s'] === $s));
        $issues = array_values(array_filter($results, static fn (array $r): bool => $r['s'] === 'fail' || $r['s'] === 'warn'));
        $sortMoney = static fn (array $r): float => ($r['kind'] ?? null) !== 'missed' && ($r['money'] ?? null) !== null ? (float) $r['money'] : 0.0;
        usort($issues, static function (array $a, array $b) use ($sortMoney): int {
            if ($a['s'] !== $b['s']) {
                return $a['s'] === 'fail' ? -1 : 1;
            }

            return ($sortMoney($b) <=> $sortMoney($a)) ?: ($b['w'] <=> $a['w']);
        });
        $money = array_values(array_filter(
            $issues,
            static fn (array $r): bool => ($r['money'] ?? 0) > 0 && $r['leak'] !== '' && in_array($r['kind'] ?? null, [null, 'excess', 'likely'], true)
        ));
        usort($money, static fn (array $a, array $b): int => $b['money'] <=> $a['money']);
        $grade = $score === null ? null
            : ($score >= 85 ? 'in good shape' : ($score >= 70 ? 'sound, with some leaks' : ($score >= 50 ? 'in need of work' : 'leaking money')));

        return [
            'results' => $results,
            'score' => $score,
            'raw' => $raw,
            'min' => self::MIN_SCORED,
            'grade' => $grade,
            'checked' => count($scored),
            'total' => count($results),
            'pass' => $count('pass'),
            'warn' => $count('warn'),
            'fail' => $count('fail'),
            'na' => $count('na'),
            'skip' => $count('skip'),
            'issues' => $issues,
            'biggest' => $money[0] ?? null,
            'weightChecked' => $w,
            'weightAll' => array_sum(array_column(array_filter($results, static fn (array $r): bool => $r['s'] !== 'skip'), 'w')),
        ];
    }

    /**
     * Each area's score over its checks that could run, or null when none did.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array{area: string, score: ?int, checked: int, total: int}>
     */
    public static function areas(array $results): array
    {
        $out = [];
        foreach ($results as $r) {
            $out[$r['g']] ??= ['area' => $r['g'], 'score' => null, 'checked' => 0, 'total' => 0, 'w' => 0, 'p' => 0.0];
            $out[$r['g']]['total']++;
            if (isset(self::POINTS[$r['s']])) {
                $out[$r['g']]['checked']++;
                $out[$r['g']]['w'] += $r['w'];
                $out[$r['g']]['p'] += $r['w'] * self::POINTS[$r['s']];
            }
        }

        return array_values(array_map(static fn (array $a): array => [
            'area' => $a['area'],
            'score' => $a['w'] > 0 ? (int) Numbers::round(100 * $a['p'] / $a['w']) : null,
            'checked' => $a['checked'],
            'total' => $a['total'],
        ], $out));
    }

    /**
     * The issues as a plain-text list to paste into a ticket or a note,
     * biggest first, then what could not be checked and what it needs.
     *
     * @param array<string, mixed> $audit audit()'s answer
     */
    public function fixList(array $audit): string
    {
        $l = ['Google Ads account fixes, biggest first', ''];
        foreach ($audit['issues'] as $i => $r) {
            $l[] = ($i + 1) . '. ' . ($r['s'] === 'fail' ? 'Failed' : 'Review') . ': ' . $r['t'];
            $l[] = '   Found: ' . $r['ev'];
            if (($r['money'] ?? 0) > 0) {
                $l[] = '   ' . self::KIND[$r['kind'] ?? 'waste'] . ': ' . $this->fmt($r['money']);
            }
            $l[] = '   Fix: ' . $r['fix'];
            foreach (array_slice($r['items'] ?? [], 0, 5) as $x) {
                $l[] = '   - ' . $x;
            }
            $l[] = '';
        }
        $na = array_values(array_filter($audit['results'], static fn (array $r): bool => $r['s'] === 'na'));
        if ($na !== []) {
            $l[] = 'Not checked (needs more data):';
            foreach ($na as $r) {
                $l[] = '- ' . $r['t'] . ': ' . $r['need'];
            }
        }

        return implode("\n", $l);
    }

    /** Money as the answer's sentences write it: $1,234, $123, $12.50. */
    public function fmt(float $x): string
    {
        if (!is_finite($x)) {
            return '–';
        }
        $a = abs($x);

        return $this->symbol . ($a >= 1000 ? Numbers::grouped(Numbers::round($x))
            : ($a >= 100 ? Numbers::text(Numbers::round($x)) : Numbers::fixed($x, 2)));
    }

    /** The most words of phrase negatives negativeConflicts() puts in its automaton (about 25 MB); the rest are found by hash. */
    public const int PHRASE_NODES = 200_000;

    /** The most bytes negativeConflicts() gives to sets of keywords as bits; the rest are lists. */
    public const int BIT_BYTES = 24_000_000;

    /** A prime under 2^31, so a hash times the base stays inside an int. */
    private const int HASH_MOD = 2_147_483_647;

    /**
     * Each live keyword a negative in its campaign (or in none) blocks, with
     * the first such negative in the export's order.
     *
     * An exact negative is found by its text. Phrase negatives are found by
     * one pass over the keyword's words through an automaton of their words
     * (Aho-Corasick), one per campaign and ad group, up to $phraseNodes of
     * their words; past that, by a hash of their words, compared with a hash
     * of each run of the keyword's words of each of their lengths (a base
     * chosen per call, and every hit compared word by word). A broad negative
     * blocks the keywords in every one of its sets: the keywords with each of
     * its words, in its campaign, in its ad group. A set is a string of one bit
     * per live keyword, so a negative's keywords are the `&` of its sets
     * (taken in C), or, for a set of few keywords (or past $bitBytes), a list
     * of them, and the negatives are taken in the export's order, each finding
     * only the keywords no earlier one found. A negative with a word no live
     * keyword has, or more words than any, blocks none. Of negatives
     * that act alike (one campaign, ad group, match and text; for broad ones,
     * the same set of words) the first is kept, the only one that can be
     * found first.
     *
     * @return list<array{\stdClass, \stdClass}>
     */
    public static function negativeConflicts(AccountExport $d, int $phraseNodes = self::PHRASE_NODES, int $bitBytes = self::BIT_BYTES): array
    {
        $wordsOf = static fn (string $t): array => array_values(array_unique(explode(' ', $t)));
        // The sets broad negatives name: 'w' and a word, 'c' and a campaign, 'g' and an ad group.
        $named = [];
        foreach ($d->negatives as $n) {
            if ($n->text === '' || $n->match === 'exact' || $n->match === 'phrase') {
                continue;
            }
            foreach (explode(' ', $n->text) as $w) {
                $named['w' . $w] = true;
            }
            if ($n->campaign !== '') {
                $named['c' . $n->campaign] = true;
            }
            if ($n->level === 'adgroup' && $n->adgroup !== '') {
                $named['g' . $n->adgroup] = true;
            }
        }
        // [set]: the live keywords in it, by their place in $live, four bytes each.
        $post = [];
        $live = [];
        $seen = [];
        $longest = 0;
        foreach ($d->keywords as $k) {
            if ($k->live) {
                $r = count($live);
                $live[] = $k;
                $longest = max($longest, substr_count($k->text, ' ') + 1);
                $own = [];
                foreach (self::words($k->text) as $w) {
                    if (!isset($own[$w])) {
                        $own[$w] = true;
                        $seen[$w] = ($seen[$w] ?? 0) + 1;
                        if (isset($named['w' . $w])) {
                            $post['w' . $w] = ($post['w' . $w] ?? '') . pack('V', $r);
                        }
                    }
                }
                foreach (['c' . $k->campaign => $k->campaign, 'g' . $k->adgroup => $k->adgroup] as $set => $v) {
                    if ($v !== '' && isset($named[$set])) {
                        $post[$set] = ($post[$set] ?? '') . pack('V', $r);
                    }
                }
            }
        }
        unset($own, $named);
        // Word ids for the automaton: every word a live keyword has.
        $id = [];
        foreach (array_keys($seen) as $n => $w) {
            $id[$w] = $n + 1;
        }
        $ids = count($id) + 1;
        // [campaign][text] and [campaign][ad group][text]: the first exact negative.
        $exact = [];
        $exactInGroup = [];
        // The broad negatives kept, in order: [index, the sets it names].
        $broad = [];
        // [campaign][ad group or none][words][hash]: the phrase negatives past the automaton.
        $byHash = [];
        $base = random_int(2, self::HASH_MOD - 2);
        // [campaign][ad group or none][match][text, or a broad one's words in order]: the negatives kept.
        $kept = [];
        // The phrase negatives for the automaton: [campaign, ad group or none, word ids, index].
        $phrases = [];
        $budget = $phraseNodes;
        foreach ($d->negatives as $i => $n) {
            if ($n->text === '') {
                continue;
            }
            $inGroup = $n->level === 'adgroup' && $n->adgroup !== '';
            if ($n->match === 'exact') {
                if ($inGroup) {
                    $exactInGroup[$n->campaign][$n->adgroup][$n->text] ??= $i;
                } else {
                    $exact[$n->campaign][$n->text] ??= $i;
                }
                continue;
            }
            $scope = $inGroup ? 'g' . $n->adgroup : '';
            $isPhrase = $n->match === 'phrase';
            $set = $wordsOf($n->text);
            if (!$isPhrase) {
                sort($set, SORT_STRING);
            }
            $key = $isPhrase ? $n->text : implode(' ', $set);
            $match = $isPhrase ? 'phrase' : 'broad';
            if (isset($kept[$n->campaign][$scope][$match][$key])) {
                continue;
            }
            $kept[$n->campaign][$scope][$match][$key] = true;
            if ($isPhrase) {
                foreach ($set as $w) {
                    if (!isset($seen[$w])) {
                        continue 2;
                    }
                }
                $words = explode(' ', $n->text);
                if (count($words) > $longest) {
                    continue;
                }
                if (count($words) <= $budget) {
                    $budget -= count($words);
                    $phrases[] = [$n->campaign, $scope, array_map(static fn (string $w): int => $id[$w], $words), $i];
                } else {
                    $h = 0;
                    foreach ($words as $w) {
                        $h = ($h * $base + $id[$w]) % self::HASH_MOD;
                    }
                    $byHash[$n->campaign][$scope][count($words)][$h][] = $i;
                }
                continue;
            }
            $sets = array_map(static fn (string $w): string => 'w' . $w, $set);
            if ($n->campaign !== '') {
                $sets[] = 'c' . $n->campaign;
            }
            if ($inGroup) {
                $sets[] = 'g' . $n->adgroup;
            }
            foreach ($sets as $x) {
                if (!isset($post[$x])) {
                    continue 2;
                }
            }
            $broad[] = [$i, $sets];
        }
        unset($kept);
        // Use bitsets for the largest posting lists while the byte budget lasts.
        $bytes = intdiv(count($live) + 7, 8);
        $bits = [];
        $sizes = array_map(static fn (string $l): int => intdiv(strlen($l), 4), $post);
        arsort($sizes);
        $room = $bitBytes;
        foreach (array_keys($sizes) as $x) {
            if ($room < $bytes + 64) {
                break;
            }
            $room -= $bytes + 64;
            $b = str_repeat("\0", $bytes);
            foreach (unpack('V*', $post[$x]) as $r) {
                $b[$r >> 3] = chr(ord($b[$r >> 3]) | 1 << ($r & 7));
            }
            $bits[$x] = $b;
            unset($post[$x]);
        }
        unset($sizes);
        $powers = [];
        $negativeWords = [];

        // The automaton: a root per campaign and ad group or none; $next[node * $ids + word]
        // is the node a word leads to, $fail the longest proper suffix of a node's words
        // that is also a node, and $first the first negative ending at a node or at any
        // node its fail links lead to. Built a level at a time, so a node's fail target is
        // in place before it.
        $root = [];
        $next = [];
        $fail = [];
        $first = [];
        $at = [];
        foreach ($phrases as $p => [$c, $scope]) {
            if (!isset($root[$c][$scope])) {
                $root[$c][$scope] = count($fail);
                $fail[] = $root[$c][$scope];
                $first[] = PHP_INT_MAX;
            }
            $at[$p] = $root[$c][$scope];
        }
        for ($depth = 0; $phrases !== []; $depth++) {
            foreach ($phrases as $p => [$c, $scope, $words, $i]) {
                $r = $root[$c][$scope];
                $u = $at[$p];
                $w = $words[$depth];
                $v = $next[$u * $ids + $w] ?? null;
                if ($v === null) {
                    $v = count($fail);
                    $f = $r;
                    if ($u !== $r) {
                        $f = $fail[$u];
                        while (!isset($next[$f * $ids + $w]) && $f !== $r) {
                            $f = $fail[$f];
                        }
                        $f = $next[$f * $ids + $w] ?? $r;
                    }
                    $next[$u * $ids + $w] = $v;
                    $fail[] = $f;
                    $first[] = $first[$f];
                }
                $at[$p] = $v;
                if ($depth === count($words) - 1) {
                    $first[$v] = min($first[$v], $i);
                    unset($phrases[$p], $at[$p]);
                }
            }
        }

        $sureOf = [];
        foreach ($live as $k) {
            $campaigns = $k->campaign !== '' ? ['', $k->campaign] : [''];
            $group = $k->adgroup !== '' ? $k->adgroup : null;
            $scopes = $group !== null ? ['', 'g' . $group] : [''];
            // The first exact or phrase negative that blocks: each found is one.
            $sure = PHP_INT_MAX;
            foreach ($campaigns as $c) {
                if (isset($exact[$c][$k->text])) {
                    $sure = min($sure, $exact[$c][$k->text]);
                }
                if ($group !== null && isset($exactInGroup[$c][$group][$k->text])) {
                    $sure = min($sure, $exactInGroup[$c][$group][$k->text]);
                }
            }
            // The keyword's word ids, four bytes each: a keyword of millions of words
            // is a string of them, not an array.
            $seq = null;
            foreach ($campaigns as $c) {
                foreach ($scopes as $scope) {
                    if (!isset($root[$c][$scope])) {
                        continue;
                    }
                    $seq ??= self::wordIds($k->text, $id);
                    $r = $root[$c][$scope];
                    $state = $r;
                    for ($j = 0, $len = intdiv(strlen($seq), 4); $j < $len; $j++) {
                        $w = unpack('V', $seq, 4 * $j)[1];
                        while (!isset($next[$state * $ids + $w]) && $state !== $r) {
                            $state = $fail[$state];
                        }
                        $state = $next[$state * $ids + $w] ?? $r;
                        if ($first[$state] < $sure) {
                            $sure = $first[$state];
                        }
                    }
                }
            }
            // Each run of the keyword's words as long as a phrase negative past the
            // automaton, by its hash: a hit is a negative only if its words are there.
            foreach ($campaigns as $c) {
                foreach ($scopes as $scope) {
                    if (!isset($byHash[$c][$scope])) {
                        continue;
                    }
                    $seq ??= self::wordIds($k->text, $id);
                    $len = intdiv(strlen($seq), 4);
                    foreach ($byHash[$c][$scope] as $size => $hashes) {
                        if ($size > $len) {
                            continue;
                        }
                        $pow = $powers[$size] ??= self::power($base, $size);
                        $h = 0;
                        for ($j = 0; $j < $len; $j++) {
                            $h = ($h * $base + unpack('V', $seq, 4 * $j)[1]) % self::HASH_MOD;
                            if ($j >= $size) {
                                $h = ($h - unpack('V', $seq, 4 * ($j - $size))[1] * $pow % self::HASH_MOD + self::HASH_MOD) % self::HASH_MOD;
                            }
                            if ($j < $size - 1 || !isset($hashes[$h])) {
                                continue;
                            }
                            foreach ($hashes[$h] as $i) {
                                if ($i >= $sure) {
                                    break;
                                }
                                $neg = $negativeWords[$i] ??= self::wordIds($d->negatives[$i]->text, $id);
                                if (substr_compare($seq, $neg, 4 * ($j - $size + 1), strlen($neg)) === 0) {
                                    $sure = $i;
                                    break;
                                }
                            }
                        }
                    }
                }
            }
            $sureOf[] = $sure;
        }

        // Each broad negative in order finds the keywords in all its sets that no
        // earlier one found: $open has a bit for each keyword still to find.
        $foundBy = [];
        $left = count($live);
        $open = str_repeat("\xFF", intdiv(count($live), 8)) . (count($live) % 8 === 0 ? '' : chr((1 << count($live) % 8) - 1));
        foreach ($broad as [$i, $sets]) {
            if ($left === 0) {
                break;
            }
            $acc = $open;
            $lists = [];
            foreach ($sets as $x) {
                if (isset($bits[$x])) {
                    $acc &= $bits[$x];
                } else {
                    $lists[] = $post[$x];
                }
            }
            $rows = [];
            if ($lists === []) {
                for ($o = strspn($acc, "\0"); $o < $bytes; $o += 1 + strspn($acc, "\0", $o + 1)) {
                    $byte = ord($acc[$o]);
                    for ($b = 0; $b < 8; $b++) {
                        if (($byte >> $b & 1) === 1) {
                            $rows[] = 8 * $o + $b;
                        }
                    }
                }
            } else {
                usort($lists, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
                $rows = unpack('V*', $lists[0]);
                for ($l = 1; $l < count($lists) && $rows !== []; $l++) {
                    $rows = array_intersect($rows, unpack('V*', $lists[$l]));
                }
                $rows = array_filter($rows, static fn (int $r): bool => (ord($acc[$r >> 3]) >> ($r & 7) & 1) === 1);
            }
            foreach ($rows as $r) {
                if ($i < $sureOf[$r]) {
                    $foundBy[$r] = $i;
                }
                $open[$r >> 3] = chr(ord($open[$r >> 3]) & ~(1 << ($r & 7)) & 0xFF);
                $left--;
            }
        }

        $hit = [];
        foreach ($live as $r => $k) {
            $found = min($sureOf[$r], $foundBy[$r] ?? PHP_INT_MAX);
            if ($found !== PHP_INT_MAX) {
                $hit[] = [$k, $d->negatives[$found]];
            }
        }

        return $hit;
    }

    /** $base to the power $exp, modulo HASH_MOD. */
    private static function power(int $base, int $exp): int
    {
        $out = 1;
        for (; $exp > 0; $exp >>= 1, $base = $base * $base % self::HASH_MOD) {
            if (($exp & 1) === 1) {
                $out = $out * $base % self::HASH_MOD;
            }
        }

        return $out;
    }

    /**
     * The words of $text as explode(' ', $text) gives them, one at a time.
     *
     * @return \Generator<int, string>
     */
    private static function words(string $text): \Generator
    {
        $at = 0;
        while (($sp = strpos($text, ' ', $at)) !== false) {
            yield substr($text, $at, $sp - $at);
            $at = $sp + 1;
        }
        yield substr($text, $at);
    }

    /**
     * The ids of $text's words, four bytes each, 0 for a word with none, which
     * no keyword's word has.
     *
     * @param array<string, int> $id
     */
    private static function wordIds(string $text, array $id): string
    {
        $out = '';
        foreach (self::words($text) as $w) {
            $out .= pack('V', $id[$w] ?? 0);
        }

        return $out;
    }

    /** Does negative $n stop keyword text $k from serving? (Close variants aside.) */
    public static function negativeBlocks(\stdClass $n, string $k): bool
    {
        if ($n->text === '') {
            return false;
        }
        $kw = explode(' ', $k);
        $nw = explode(' ', $n->text);
        if ($n->match === 'exact') {
            return $k === $n->text;
        }
        if ($n->match === 'phrase') {
            for ($i = 0; $i + count($nw) <= count($kw); $i++) {
                $all = true;
                foreach ($nw as $j => $w) {
                    if ($kw[$i + $j] !== $w) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    return true;
                }
            }

            return false;
        }
        foreach ($nw as $w) {
            if (!in_array($w, $kw, true)) {
                return false;
            }
        }

        return true;
    }

    /* ---------------- helpers ---------------- */

    /** @return array<string, mixed> */
    private static function s(string $s, array $o = []): array
    {
        return ['s' => $s] + $o;
    }

    /** @return array<string, mixed> */
    private static function na(string $need): array
    {
        return ['s' => 'na', 'need' => $need];
    }

    /** @return array<string, mixed> */
    private static function skip(string $why): array
    {
        return ['s' => 'skip', 'why' => $why];
    }

    private static function pc(float $x): string
    {
        if (!is_finite($x)) {
            return '–';
        }
        $p = $x * 100;

        return ($p < 10 && $x > 0 ? Numbers::fixed($p, 1) : Numbers::text(Numbers::round($p))) . '%';
    }

    private static function pl(int|float $n, string $one, string $many): string
    {
        return Numbers::grouped((float) $n) . ' ' . ($n == 1 ? $one : $many);
    }

    /**
     * @param list<mixed> $a
     * @return list<mixed>
     */
    private static function top(array $a, int $n = 10): array
    {
        return array_slice($a, 0, $n);
    }

    private static function where(\stdClass $r): string
    {
        return $r->adgroup !== '' ? "{$r->campaign} > {$r->adgroup}" : $r->campaign;
    }

    /** null for a sum that is 0 or unreadable, as "no amount". */
    private static function orNull(float $x): ?float
    {
        return is_nan($x) || $x == 0 ? null : $x;
    }

    /** @param list<\stdClass> $rows */
    private static function sumFinite(array $rows, string $field): float
    {
        $t = 0.0;
        foreach ($rows as $r) {
            if (is_finite($r->$field)) {
                $t += $r->$field;
            }
        }

        return $t;
    }

    /** @param list<\stdClass> $rows  costs, a missing one as 0 */
    private static function sumCost(array $rows): float
    {
        $t = 0.0;
        foreach ($rows as $r) {
            $t += Numbers::orZero($r->cost);
        }

        return $t;
    }

    /**
     * @param list<\stdClass> $rows
     * @return list<\stdClass>
     */
    private static function byCostDesc(array $rows): array
    {
        usort($rows, static fn (\stdClass $a, \stdClass $b): int => Numbers::orZero($b->cost) <=> Numbers::orZero($a->cost));

        return $rows;
    }

    /**
     * @param list<\stdClass> $a
     * @param callable(\stdClass): bool $f
     * @return list<\stdClass>
     */
    private static function filter(array $a, callable $f): array
    {
        return array_values(array_filter($a, $f));
    }

    /** @return list<\stdClass> */
    private static function searchCamps(AccountExport $d): array
    {
        return self::filter($d->campaigns, static fn (\stdClass $c): bool => $c->type === 'search' && $c->live);
    }

    private static function has(AccountExport $d, string $col): bool
    {
        return isset($d->has[$col]);
    }

    private function money(float $x): string
    {
        return $this->fmt($x);
    }

    private function costNote(float $cost): string
    {
        return is_finite($cost) ? ', ' . $this->fmt($cost) : '';
    }

    /**
     * The rows a waste check found with no conversions, split into those to
     * act on and those to review first: judged on Prosper202's sales, none
     * tracked, while Google counted some and Prosper202's count is in doubt.
     *
     * @param list<\stdClass> $bad
     * @return array{list<\stdClass>, list<\stdClass>}
     */
    private function sureOrReview(array $bad): array
    {
        if ($this->doubts === []) {
            return [$bad, []];
        }
        $review = static fn (\stdClass $r): bool => is_float($r->googleConv) && is_finite($r->googleConv) && $r->googleConv > 0;

        return [self::filter($bad, static fn (\stdClass $r): bool => !$review($r)), self::filter($bad, $review)];
    }

    /** Both counts of a row to review first. */
    private static function bothCounts(\stdClass $r): string
    {
        $tracked = is_float($r->conv) && is_finite($r->conv) ? $r->conv : 0.0;

        return ' (review first: ' . Numbers::text(Numbers::round($tracked * 100) / 100) . ' tracked; Google counted '
            . Numbers::text(Numbers::round($r->googleConv * 100) / 100) . ')';
    }

    /** Why the rows to review are not to be paused yet, as one sentence. */
    private function reviewWhy(int $n): string
    {
        return 'Google counted conversions on ' . ($n === 1 ? 'it' : 'them') . ' that Prosper202 has not tracked, and ' . implode(', and ', $this->doubts) . '.';
    }

    /* ---------------- the checks ---------------- */

    /** @return array<string, mixed> */
    private function run(string $id, AccountExport $d): array
    {
        $days = $d->range !== null ? $d->range['days'] : 30;

        switch ($id) {
            case 'conv-any':
                if (!is_finite($d->cost) || !self::has($d, 'conv')) {
                    return self::na('A cost column and a conversions column (any campaign, keyword or search term report has both).');
                }
                if ($d->cost <= 0) {
                    return self::skip('No spend in this export.');
                }
                if (!is_finite($d->conv)) {
                    return self::na('Conversion counts are unavailable for some of the reported traffic.');
                }
                if (!$d->moneyScopesMatch) {
                    return self::na('Cost and conversions must describe the same reported traffic.');
                }
                if ($d->conv > 0) {
                    return self::s('pass', ['ev' => self::pl(Numbers::round($d->conv), 'conversion', 'conversions') . ' on ' . $this->money($d->cost) . ' of spend, ' . $this->money($d->cpa) . ' each.']);
                }

                return self::s('fail', [
                    'ev' => $this->money($d->cost) . ' spent and no conversions recorded.',
                    'money' => $d->cost,
                    'fix' => 'Check that a conversion action is set up, firing and marked Primary (Goals > Conversions). Until it is, Smart Bidding and every check below that uses cost per conversion are flying blind.',
                ]);

            case 'camp-zero':
                if (!self::has($d, 'conv') || self::filter($d->campaigns, static fn ($c): bool => is_finite($c->cost)) === []) {
                    return self::na('Cost and conversions by campaign.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('No conversions in the account to compare against (see the first check).');
                }
                if (!$this->referenceRules) {
                    return $this->zeroSales('camp-zero', $d->campaigns, static fn (): bool => true);
                }
                $bad = self::byCostDesc(self::filter(
                    $d->campaigns,
                    static fn ($c): bool => $c->cost >= 2 * $d->cpa && is_finite($c->conv) && $c->conv <= 0
                ));
                if ($bad === []) {
                    return self::s('pass', ['ev' => 'Every campaign that spent more than two average conversions’ worth has at least one conversion.']);
                }
                [$sure, $review] = $this->sureOrReview($bad);
                $reviewItems = array_map(fn ($c): string => "{$c->name}: " . $this->money($c->cost) . self::bothCounts($c), $review);
                if ($sure === []) {
                    return self::s('warn', [
                        'ev' => self::pl(count($review), 'campaign has', 'campaigns have') . ' spent at least twice your average cost per conversion (' . $this->money($d->cpa) . ') with no sales Prosper202 tracked, but Google counted conversions on ' . (count($review) === 1 ? 'it' : 'them') . '.',
                        'items' => $reviewItems,
                        'money' => self::sumFinite($review, 'cost'),
                        'kind' => 'stake',
                        'fix' => 'Don’t pause or cut ' . (count($review) === 1 ? 'it' : 'them') . ' yet: ' . $this->reviewWhy(count($review)) . ' Find which count is right first (see “Prosper202 tracks the sales Google counts”), then cut the budget of any that still has no sales.',
                    ]);
                }

                return self::s('fail', [
                    'ev' => self::pl(count($sure), 'campaign has', 'campaigns have') . ' spent at least twice your average cost per conversion (' . $this->money($d->cpa) . ') with none.'
                        . ($review === [] ? '' : ' Google counted conversions on ' . self::pl(count($review), 'more campaign', 'more campaigns') . ' with none tracked; ' . (count($review) === 1 ? 'it is' : 'they are') . ' to review first.'),
                    'items' => [...array_map(fn ($c): string => "{$c->name}: " . $this->money($c->cost) . ', 0 conversions', $sure), ...$reviewItems],
                    'money' => self::sumFinite($sure, 'cost'),
                    'fix' => 'Check the campaign’s conversion tracking first (a broken tag looks the same). If it’s tracking, pause it or cut its budget and move the money to campaigns that convert.'
                        . ($review === [] ? '' : ' Leave the ones marked “review first” as they are for now: ' . $this->reviewWhy(count($review))),
                ]);

            case 'value':
                if (!self::has($d, 'bid')) {
                    return self::na('Bid strategy by campaign (Google Ads Editor, or the Bid strategy type column).');
                }
                $v = self::filter($d->campaigns, static fn ($c): bool => $c->valueBid && $c->live);
                if ($v === []) {
                    return self::skip('No campaign bids on conversion value.');
                }
                if (!self::has($d, 'value')) {
                    return self::na('A conversion value column for campaigns bidding on value.');
                }
                $bad = self::filter($v, static fn ($c): bool => !(Numbers::num($c->value) > 0) && !($c->value > 0));
                if ($bad === []) {
                    return self::s('pass', ['ev' => self::pl(count($v), 'campaign bids', 'campaigns bid') . ' on value, and each records conversion value.']);
                }

                return self::s('fail', [
                    'ev' => self::pl(count($bad), 'campaign bids', 'campaigns bid') . ' on conversion value but recorded no value.',
                    'items' => array_map(fn ($c): string => "{$c->name}: {$c->bid}, " . $this->money($c->cost) . ' spent, ' . Numbers::text(is_finite($c->conv) ? $c->conv : 0.0) . ' conversions, no value', $bad),
                    'money' => self::orNull(self::sumFinite($bad, 'cost')),
                    'kind' => 'stake',
                    'fix' => 'Send a value with each conversion (the order total, or a fixed value per lead type), or switch these campaigns to Maximize conversions until values arrive.',
                ]);

            case 'smart-volume':
                if (!self::has($d, 'bid') || !self::has($d, 'conv')) {
                    return self::na('Bid strategy and conversions by campaign.');
                }
                $s = self::filter($d->campaigns, static fn ($c): bool => $c->smart && $c->live && is_finite($c->conv));
                if ($s === []) {
                    return self::skip('No live Smart Bidding campaign with conversion data.');
                }
                $bad = self::filter($s, static fn ($c): bool => $c->conv / $days * 30 < 15);
                if ($bad === []) {
                    return self::s('pass', ['ev' => 'Each Smart Bidding campaign has at least about 15 conversions a month.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($bad), 'Smart Bidding campaign has', 'Smart Bidding campaigns have') . ' fewer than about 15 conversions a month' . ($d->range !== null ? '' : ' (assuming this export covers 30 days)') . '.',
                    'items' => array_map(static fn ($c): string => "{$c->name}: {$c->bid}, " . Numbers::text(Numbers::round($c->conv)) . ' conversions', $bad),
                    'money' => null,
                    'fix' => 'Thin data makes automated bids swing. Merge similar campaigns so each has more conversions, or bid toward a more frequent action (a lead form rather than a closed deal) for now.',
                ]);

            case 'autotag':
                return self::na('Not in any export. In Google Ads: Admin > Account settings > Auto-tagging. Without it, Google adds no click id to your links and offline or server-side conversions can’t be matched to clicks.');

            case 'goals':
                return self::na('Not in any export. In Google Ads: Goals > Conversions > Summary. Page views or micro-actions set as Primary teach bidding to buy the wrong thing.');

            case 'ec':
                return self::na('Not in any export. In Google Ads: Goals > Conversions > Settings > Enhanced conversions.');

            case 'budget-good':
                if (self::filter($d->campaigns, static fn ($c): bool => is_finite($c->lostbv) || $c->limited) === []) {
                    return self::na('Search lost IS (budget) or the campaign status ("Limited by budget") from a campaign report.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('Needs conversions to tell a good campaign from a bad one.');
                }
                $lim = self::filter($d->campaigns, static fn ($c): bool => $c->live && ($c->lostbv >= 0.1 || $c->limited) && $c->conv > 0 && $c->cost / $c->conv <= $d->cpa * 1.1);
                if ($lim === []) {
                    return self::s('pass', ['ev' => 'No campaign with a cost per conversion at or below average loses meaningful impression share to budget.']);
                }
                $missed = 0.0;
                foreach ($lim as $c) {
                    $missed += is_finite($c->lostbv) && $c->isv > 0 ? $c->cost * $c->lostbv / $c->isv : 0.0;
                }
                $n = count($lim);

                return self::s('fail', [
                    'ev' => self::pl($n, 'campaign converts', 'campaigns convert') . ' at or below your average cost but ' . ($n === 1 ? 'runs' : 'run') . ' out of budget.',
                    'items' => array_map(fn ($c): string => "{$c->name}: " . $this->money($c->cost / $c->conv) . ' per conversion (account ' . $this->money($d->cpa) . ')'
                        . (is_finite($c->lostbv) ? ', losing ' . self::pc($c->lostbv) . ' of impressions to budget' : ', limited by budget'), $lim),
                    'money' => self::orNull($missed),
                    'kind' => 'missed',
                    'fix' => 'Move budget here from the campaigns flagged in this audit. Raise it in steps of about 20% and watch cost per conversion for a week each time.',
                ]);

            case 'budget-bad':
                if (self::filter($d->campaigns, static fn ($c): bool => is_finite($c->lostbv) || $c->limited) === []) {
                    return self::na('Search lost IS (budget) or the campaign status from a campaign report.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('Needs conversions.');
                }
                $lim = self::filter($d->campaigns, static fn ($c): bool => $c->live && ($c->lostbv >= 0.1 || $c->limited) && !($c->conv > 0 && $c->cost / $c->conv <= $d->cpa * 1.5));
                if ($lim === []) {
                    return self::s('pass', ['ev' => 'No expensive campaign is asking for more budget.']);
                }
                $n = count($lim);

                return self::s('warn', [
                    'ev' => self::pl($n, 'campaign is', 'campaigns are') . ' limited by budget but ' . ($n === 1 ? 'costs' : 'cost') . ' well above average per conversion.',
                    'items' => array_map(fn ($c): string => "{$c->name}: " . ($c->conv > 0 ? $this->money($c->cost / $c->conv) . ' per conversion' : 'no conversions'), $lim),
                    'money' => null,
                    'fix' => 'Don’t raise these budgets. Tighten keywords, bids or targets first; a higher budget would buy more of the same expensive traffic.',
                ]);

            case 'broad-smart':
                if ($d->keywords === [] || !self::has($d, 'match')) {
                    return self::na('Keywords with their match type.');
                }
                if (!self::has($d, 'bid')) {
                    return self::na('Bid strategy by campaign (Google Ads Editor includes it).');
                }
                $br = self::filter($d->keywords, static fn ($k): bool => $k->live && $k->match === 'broad');
                if ($br === []) {
                    return self::skip('No live broad match keywords.');
                }
                $bad = self::filter($br, static fn ($k): bool => $k->c !== null && $k->c->manual);
                if ($bad === []) {
                    return self::s('pass', ['ev' => 'All ' . self::pl(count($br), 'broad match keyword', 'broad match keywords') . ' sit in Smart Bidding campaigns.']);
                }
                $cs = array_values(array_unique(array_map(static fn ($k): string => $k->c->name . ' (' . $k->c->bid . ')', $bad)));

                return self::s('fail', [
                    'ev' => self::pl(count($bad), 'broad match keyword runs', 'broad match keywords run') . ' in ' . self::pl(count($cs), 'campaign', 'campaigns') . ' without Smart Bidding.',
                    'items' => [...$cs, ...array_map(fn ($k): string => "{$k->raw}: " . self::where($k) . $this->costNote($k->cost), self::top($bad, 8))],
                    'money' => self::orNull(self::sumFinite($bad, 'cost')),
                    'kind' => 'stake',
                    'fix' => 'Google says broad match needs Smart Bidding to pick the right searches. Switch these campaigns to a conversion-based strategy, or change the keywords to phrase or exact.',
                ]);

            case 'manual-volume':
                if (!self::has($d, 'bid') || !self::has($d, 'conv')) {
                    return self::na('Bid strategy and conversions by campaign.');
                }
                $m = self::filter($d->campaigns, static fn ($c): bool => $c->live && $c->manual && $c->conv / $days * 30 >= 30);
                if (self::filter($d->campaigns, static fn ($c): bool => $c->manual && $c->live) === []) {
                    return self::skip('No live campaign on manual or click-based bidding.');
                }
                if ($m === []) {
                    return self::s('pass', ['ev' => 'No manual campaign has enough conversions to make Smart Bidding an easy test.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($m), 'campaign bids', 'campaigns bid') . ' manually or for clicks while getting 30 or more conversions a month.',
                    'items' => array_map(static fn ($c): string => "{$c->name}: {$c->bid}, " . Numbers::text(Numbers::round($c->conv)) . ' conversions', $m),
                    'money' => null,
                    'fix' => 'Run a campaign experiment: half the traffic on Maximize conversions or Target CPA for four weeks, and keep the winner.',
                ]);

            case 'tcpa-tight':
                if (!self::has($d, 'tcpa') && !self::has($d, 'troas')) {
                    return self::na('Target CPA or Target ROAS by campaign (Google Ads Editor includes it).');
                }
                if (self::filter($d->campaigns, static fn ($c): bool => !$c->moneyScopesMatch && Numbers::num($c->tcpa) > 0) !== []) {
                    return self::na('The campaign cost and conversions must describe the same reported traffic.');
                }
                $t = self::filter($d->campaigns, static fn ($c): bool => $c->live && Numbers::num($c->tcpa) > 0 && $c->conv > 0 && Numbers::num($c->tcpa) < 0.6 * $c->cost / $c->conv);
                if (self::filter($d->campaigns, static fn ($c): bool => Numbers::num($c->tcpa) > 0 || Numbers::num($c->troas) > 0) === []) {
                    return self::skip('No campaign has a target set.');
                }
                if ($t === []) {
                    return self::s('pass', ['ev' => 'No Target CPA is far below what the campaign actually pays.']);
                }
                $n = count($t);

                return self::s('warn', [
                    'ev' => self::pl($n, 'campaign has a target', 'campaigns have targets') . ' far below ' . ($n === 1 ? 'its' : 'their') . ' actual cost per conversion.',
                    'items' => array_map(fn ($c): string => "{$c->name}: target " . $this->money(Numbers::num($c->tcpa)) . ', actual ' . $this->money($c->cost / $c->conv), $t),
                    'money' => null,
                    'fix' => 'A target well under reality throttles volume. Set it near the last 30 days’ actual, then lower it in steps of 10 to 15%.',
                ]);

            case 'cpa-outlier':
                if (!self::has($d, 'conv') || self::filter($d->campaigns, static fn ($c): bool => is_finite($c->cost)) === []) {
                    return self::na('Cost and conversions by campaign.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('Needs conversions.');
                }
                // Conversions counted on part of a campaign's clicks (TrackedSales'
                // coverage) stand for conv / cover, and the average with them.
                $conv = fn ($c): float => $this->referenceRules ? $c->conv : $c->conv / (is_float($c->cover ?? null) && $c->cover > 0 ? $c->cover : 1.0);
                $cpa = $d->cpa;
                $seen = $scaled = 0.0;
                foreach ($d->campaigns as $c) {
                    if (is_finite($c->conv) && $c->conv > 0) {
                        $seen += $c->conv;
                        $scaled += $conv($c);
                    }
                }
                if ($scaled > 0) {
                    $cpa = $d->cpa * $seen / $scaled;
                }
                $o = self::filter($d->campaigns, static fn ($c): bool => $c->conv > 0 && $c->cost / $conv($c) > 2 * $cpa && $c->cost > $cpa * 2);
                usort($o, static fn ($a, $b): int => ($b->cost - $conv($b) * $cpa) <=> ($a->cost - $conv($a) * $cpa));
                if ($o === []) {
                    return self::s('pass', ['ev' => 'No campaign pays more than twice the account average of ' . $this->money($cpa) . '.']);
                }
                $m = 0.0;
                foreach ($o as $c) {
                    $m += $c->cost - $conv($c) * $cpa;
                }

                return self::s('warn', [
                    'ev' => self::pl(count($o), 'campaign pays', 'campaigns pay') . ' more than twice the account average (' . $this->money($cpa) . ') per conversion.',
                    'items' => array_map(fn ($c): string => "{$c->name}: " . $this->money($c->cost / $conv($c)) . ' per conversion on ' . $this->money($c->cost), $o),
                    'money' => $m,
                    'kind' => 'excess',
                    'fix' => 'Some campaigns cost more for a reason (competitor terms, a pricier product). If these conversions aren’t worth more, lower bids or targets, or move budget away. The money shown is spend above the account average cost.'
                        . ($scaled > $seen ? ' Where Prosper202 saw only part of a campaign\'s clicks, its sales stand for that part (5 sales on 80% of the clicks count as 6.25).' : ''),
                ]);

            case 'display-exp':
                if (!self::has($d, 'networks')) {
                    return self::na('The Networks column (Google Ads Editor).');
                }
                $s = self::searchCamps($d);
                if ($s === []) {
                    return self::skip('No live Search campaigns.');
                }
                $x = self::filter($s, static fn ($c): bool => stripos($c->networks, 'display') !== false);
                if ($x === []) {
                    return self::s('pass', ['ev' => 'No Search campaign has Display Network expansion on.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($x), 'Search campaign also shows', 'Search campaigns also show') . ' on the Display Network.',
                    'items' => array_map(static fn ($c): string => "{$c->name}: {$c->networks}", $x),
                    'money' => null,
                    'fix' => 'Display clicks behave differently and blur Search results. Turn off Display expansion and, if you want display, run it as its own campaign with its own budget.',
                ]);

            case 'partners':
                if (!self::has($d, 'networks')) {
                    return self::na('The Networks column (Google Ads Editor).');
                }
                $s = self::searchCamps($d);
                if ($s === []) {
                    return self::skip('No live Search campaigns.');
                }
                $p = self::filter($s, static fn ($c): bool => stripos($c->networks, 'partner') !== false);
                if ($p === []) {
                    return self::s('pass', ['ev' => 'Search partners are off in every Search campaign.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($p), 'Search campaign includes', 'Search campaigns include') . ' Search partners.',
                    'items' => array_map(static fn ($c): string => $c->name, $p),
                    'money' => null,
                    'fix' => 'Segment the campaign by network (Segment > Network with search partners). Keep partners where their cost per conversion is close to Google’s; turn them off where it isn’t.',
                ]);

            case 'rotation':
                if (!self::has($d, 'rotation')) {
                    return self::na('The Ad rotation column (Google Ads Editor).');
                }
                $r = self::filter($d->campaigns, static fn ($c): bool => $c->live && preg_match('/indefinite|evenly|do not optimi[sz]e/i', $c->rotation) === 1);
                if ($r === []) {
                    return self::s('pass', ['ev' => 'Every campaign uses Optimize rotation.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($r), 'campaign rotates', 'campaigns rotate') . ' ads evenly.',
                    'items' => array_map(static fn ($c): string => "{$c->name}: {$c->rotation}", $r),
                    'money' => null,
                    'fix' => 'Even rotation keeps showing weaker ads. Use Optimize unless you’re running a deliberate ad test.',
                ]);

            case 'location':
                if (!self::has($d, 'locopt')) {
                    return self::na('Not in standard exports. In Google Ads: campaign Settings > Locations > Location options. For a business that serves an area, "Presence" usually beats "Presence or interest".');
                }
                $p = self::filter($d->campaigns, static fn ($c): bool => $c->live && stripos($c->locopt, 'interest') !== false);
                if ($p === []) {
                    return self::s('pass', ['ev' => 'Campaigns target people in or regularly in the location.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($p), 'campaign targets', 'campaigns target') . ' people merely interested in the location.',
                    'items' => array_map(static fn ($c): string => "{$c->name}: {$c->locopt}", $p),
                    'money' => null,
                    'fix' => 'Unless you sell to travellers or people moving, set Location options to Presence.',
                ]);

            case 'idle':
                if (!self::has($d, 'impr')) {
                    return self::na('Impressions by campaign.');
                }
                $i = self::filter($d->campaigns, static fn ($c): bool => $c->live && $c->statRows > 0 && !(Numbers::num($c->impr) > 0) && !($c->impr > 0));
                if ($i === []) {
                    return self::s('pass', ['ev' => 'Every enabled campaign had impressions.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($i), 'enabled campaign had', 'enabled campaigns had') . ' no impressions.',
                    'items' => array_map(static fn ($c): string => $c->name, $i),
                    'money' => null,
                    'fix' => 'Look at the campaign’s status column for the reason (no approved ads, bids too low, a schedule or targeting that excludes everyone) or pause it so the account reads cleanly.',
                ]);

            case 'empty-camp':
                if ($d->groups === []) {
                    return self::na('Ad groups (Google Ads Editor, or an ad group, keyword or ad report).');
                }
                $e = self::filter($d->campaigns, static function ($c): bool {
                    if (!$c->live || ($c->type !== 'search' && $c->type !== 'display') || $c->ag === []) {
                        return false;
                    }
                    foreach ($c->ag as $g) {
                        if ($g->live) {
                            return false;
                        }
                    }

                    return true;
                });
                if ($e === []) {
                    return self::s('pass', ['ev' => 'Every enabled campaign has at least one enabled ad group.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($e), 'enabled campaign has', 'enabled campaigns have') . ' no enabled ad groups.',
                    'items' => array_map(static fn ($c): string => $c->name, $e),
                    'money' => null,
                    'fix' => 'Pause the campaign, or enable an ad group, so it’s clear what’s meant to run.',
                ]);

            case 'kw-waste':
                if ($d->keywords === []) {
                    return self::na('A keyword report or Google Ads Editor export.');
                }
                if (!$d->kwStats || !self::has($d, 'conv')) {
                    return self::na('Cost and conversions on the keywords.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('No conversions in the account to compare against.');
                }
                if (!$this->referenceRules) {
                    return $this->zeroSales('kw-waste', $d->keywords, static fn ($k): bool => $k->live === true);
                }
                $bad = self::byCostDesc(self::filter(
                    $d->keywords,
                    static fn ($k): bool => $k->live && $k->cost >= 2 * $d->cpa && is_finite($k->conv) && $k->conv <= 0
                ));
                if ($bad === []) {
                    return self::s('pass', ['ev' => 'No live keyword has spent twice your average cost per conversion (' . $this->money($d->cpa) . ') without one.']);
                }
                [$sure, $review] = $this->sureOrReview($bad);
                $item = fn ($k): string => "{$k->raw} (" . ($k->match !== '' ? $k->match : 'match?') . '): ' . $this->money($k->cost) . ', ' . self::where($k);
                $reviewItems = array_map(fn ($k): string => $item($k) . self::bothCounts($k), self::top($review, 12));
                if ($sure === []) {
                    return self::s('warn', [
                        'ev' => self::pl(count($review), 'keyword has', 'keywords have') . ' spent at least ' . $this->money(2 * $d->cpa) . ' each (twice your average cost per conversion) with no sales Prosper202 tracked, but Google counted conversions on ' . (count($review) === 1 ? 'it' : 'them') . '.',
                        'items' => $reviewItems,
                        'money' => self::sumFinite($review, 'cost'),
                        'kind' => 'stake',
                        'fix' => 'Don’t pause ' . (count($review) === 1 ? 'it' : 'them') . ' yet: ' . $this->reviewWhy(count($review)) . ' Find which count is right first (see “Prosper202 tracks the sales Google counts”), then pause or lower the bids of any that still has no sales.',
                    ]);
                }

                return self::s('fail', [
                    'ev' => self::pl(count($sure), 'keyword has', 'keywords have') . ' spent at least ' . $this->money(2 * $d->cpa) . ' each (twice your average cost per conversion) with none.'
                        . ($review === [] ? '' : ' Google counted conversions on ' . self::pl(count($review), 'more keyword', 'more keywords') . ' with none tracked; ' . (count($review) === 1 ? 'it is' : 'they are') . ' to review first.'),
                    'items' => [...array_map($item, self::top($sure, 12)), ...$reviewItems],
                    'copy' => implode("\n", array_map(static fn ($k): string => self::pasteRow([$k->campaign, $k->adgroup, $k->raw, $k->match]), $sure)),
                    'money' => self::sumFinite($sure, 'cost'),
                    'fix' => 'Pause them, or lower their bids by half and give them two more weeks. Check the search terms each one matched first; the keyword may be fine and the matching too loose.'
                        . ($review === [] ? '' : ' Leave the ones marked “review first” as they are for now: ' . $this->reviewWhy(count($review))),
                ]);

            case 'qs-low':
                if (!self::has($d, 'qs')) {
                    return self::na('The Quality Score column on a keyword report.');
                }
                $q = self::filter($d->keywords, static fn ($k): bool => $k->live && is_finite($k->qs));
                if ($q === []) {
                    return self::skip('No keyword has a Quality Score yet.');
                }
                $low = self::filter($q, static fn ($k): bool => $k->qs <= 3);
                $tot = self::sumFinite($q, 'cost');
                $lc = self::sumFinite($low, 'cost');
                $sh = $tot > 0 ? $lc / $tot : count($low) / count($q);
                if ($low === [] || $sh < 0.05) {
                    return self::s('pass', ['ev' => $low !== [] ? 'Keywords scoring 3 or less take ' . self::pc($sh) . ' of keyword spend.' : 'No live keyword scores 3 or less.']);
                }
                $n = count($low);

                return self::s($sh >= 0.2 ? 'fail' : 'warn', [
                    'ev' => self::pl($n, 'keyword scores', 'keywords score') . ' 3 or less and ' . ($n === 1 ? 'takes' : 'take') . ' ' . self::pc($sh) . ' of keyword spend.',
                    'items' => array_map(fn ($k): string => "{$k->raw}: Quality Score " . Numbers::text($k->qs) . $this->costNote($k->cost), self::top(self::byCostDesc($low), 10)),
                    'money' => self::orNull($lc),
                    'kind' => 'stake',
                    'fix' => 'Low scores mean paying more per click. Put each keyword in an ad group whose ads use its words, and send it to a page about that exact thing; pause the ones that don’t fit the business.',
                ]);

            case 'qs-lp':
                return $this->qualityPart($d, 'lp', 'landing page experience', 'Speed up the page and make it answer the search: the headline should repeat what the ad promised, with the form or price above the fold on a phone.');

            case 'qs-ad':
                return $this->qualityPart($d, 'arel', 'ad relevance', 'Split ad groups so each has one theme, and use the keyword’s words in at least two headlines.');

            case 'qs-ctr':
                return $this->qualityPart($d, 'ectr', 'expected click-through rate', 'Make the first headlines specific (price, location, the exact product) and test a new ad against the current one.');

            case 'bmm':
                if ($d->keywords === []) {
                    return self::na('A keyword report or Google Ads Editor export.');
                }
                $b = self::filter($d->keywords, static fn ($k): bool => $k->live && preg_match('/(^|\s)\+\S/', $k->raw) === 1);
                if ($b === []) {
                    return self::s('pass', ['ev' => 'No keyword uses the old +plus +sign format.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($b), 'keyword still uses', 'keywords still use') . ' the +plus +sign format, which has matched like phrase match since July 2021.',
                    'items' => array_map(static fn ($k): string => "{$k->raw}: " . self::where($k), self::top($b, 10)),
                    'money' => null,
                    'fix' => 'Rewrite them as phrase match (Google prompts you to when you edit them), and remove any that duplicate an existing phrase keyword.',
                ]);

            case 'dupes':
                if ($d->keywords === []) {
                    return self::na('A keyword report or Google Ads Editor export.');
                }
                $m = [];
                foreach ($d->keywords as $k) {
                    if ($k->live) {
                        $m[$k->text . '|' . $k->match][] = $k;
                    }
                }
                $x = array_values(array_filter($m, static fn (array $l): bool => count(array_unique(array_map([self::class, 'where'], $l))) > 1));
                if ($x === []) {
                    return self::s('pass', ['ev' => 'No live keyword appears twice with the same match type.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($x), 'keyword appears', 'keywords appear') . ' in more than one ad group with the same match type, so they compete with each other.',
                    'items' => array_map(static fn (array $l): string => "{$l[0]->raw} (" . ($l[0]->match !== '' ? $l[0]->match : 'match?') . '): ' . implode('; ', array_map([self::class, 'where'], $l)), self::top($x, 10)),
                    'money' => null,
                    'fix' => 'Keep each keyword in the ad group whose ads and landing page fit it best, and pause the copies.',
                ]);

            case 'kw-idle':
                if ($d->keywords === []) {
                    return self::na('A keyword report or Google Ads Editor export.');
                }
                if (!self::has($d, 'impr')) {
                    return self::na('Impressions on the keywords.');
                }
                $l = self::filter($d->keywords, static fn ($k): bool => $k->live);
                $z = self::filter($l, static fn ($k): bool => !($k->impr > 0));
                if (count($l) < 10) {
                    return self::skip('Fewer than 10 live keywords.');
                }
                if (count($z) / count($l) < 0.3) {
                    return self::s('pass', ['ev' => self::pc(count($z) / count($l)) . ' of live keywords had no impressions.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($z), 'live keyword', 'live keywords') . ' (' . self::pc(count($z) / count($l)) . ') had no impressions.',
                    'items' => array_map(static fn ($k): string => "{$k->raw}: " . self::where($k), self::top($z, 10)),
                    'money' => null,
                    'fix' => 'Pause keywords with no searches to make the account easier to read. If whole themes are silent, check bids and the Low search volume status.',
                ]);

            case 'big-groups':
                if ($d->keywords === [] || $d->groups === []) {
                    return self::na('Keywords with their ad groups.');
                }
                $liveKws = static fn ($g): int => count(array_filter($g->kws, static fn ($k): bool => $k->live));
                $b = self::filter($d->groups, static fn ($g): bool => $g->live && $liveKws($g) > 20);
                if ($b === []) {
                    return self::s('pass', ['ev' => 'No ad group has more than 20 live keywords.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($b), 'ad group has', 'ad groups have') . ' more than 20 live keywords.',
                    'items' => array_map(static fn ($g): string => "{$g->campaign} > {$g->name}: " . $liveKws($g) . ' keywords', $b),
                    'money' => null,
                    'fix' => 'One set of ads can’t speak to that many searches. Split each into groups of closely related keywords with ads written for them.',
                ]);

            case 'no-kw':
                if ($d->keywords === [] || $d->groups === []) {
                    return self::na('Keywords with their ad groups (Google Ads Editor).');
                }
                $e = self::filter($d->groups, static fn ($g): bool => $g->live && $g->c !== null && $g->c->type === 'search' && $g->explicit
                    && array_filter($g->kws, static fn ($k): bool => $k->live) === []);
                if ($e === []) {
                    return self::s('pass', ['ev' => 'Every live Search ad group has at least one live keyword.']);
                }
                $n = count($e);

                return self::s('fail', [
                    'ev' => self::pl($n, 'live Search ad group has', 'live Search ad groups have') . ' no live keywords, so ' . ($n === 1 ? 'it' : 'they') . ' can’t show.',
                    'items' => array_map(static fn ($g): string => "{$g->campaign} > {$g->name}", $e),
                    'money' => null,
                    'fix' => 'Add keywords or pause the ad group. (Dynamic Search Ads groups don’t need keywords; ignore those.)',
                ]);

            case 'st-waste':
                if ($d->terms === []) {
                    return self::na('A search terms report (Insights and reports > Search terms).');
                }
                if (!$d->termStats || !self::has($d, 'conv')) {
                    return self::na('Cost and conversions on the search terms.');
                }
                if (!is_finite($d->cpa)) {
                    return self::skip('No conversions to compare against.');
                }
                if (!$this->referenceRules) {
                    return $this->zeroSales('st-waste', $d->terms, static fn ($t): bool => stripos($t->added, 'excluded') === false);
                }
                $bad = self::byCostDesc(self::filter(
                    $d->terms,
                    static fn ($t): bool => stripos($t->added, 'excluded') === false && $t->cost >= $d->cpa
                        && is_finite($t->conv) && $t->conv <= 0
                ));
                if ($bad === []) {
                    return self::s('pass', ['ev' => 'No search term cost more than one average conversion (' . $this->money($d->cpa) . ') without converting.']);
                }
                $n = count($bad);

                return self::s('fail', [
                    'ev' => self::pl($n, 'search term has', 'search terms have') . ' cost at least ' . $this->money($d->cpa) . ' each (your average cost per conversion) with none, and ' . ($n === 1 ? 'isn’t' : 'aren’t') . ' excluded.',
                    'items' => array_map(fn ($t): string => "{$t->raw}: " . $this->money($t->cost) . ', ' . self::where($t), self::top($bad, 12)),
                    'copy' => implode("\n", array_map(static fn ($t): string => "[{$t->text}]", $bad)),
                    'copyLabel' => 'Copy as exact match negatives',
                    'money' => self::sumFinite($bad, 'cost'),
                    'fix' => 'Add the irrelevant ones as negatives. Exact match negatives (the copied list) block only that search; use phrase for a word that is never right for you.',
                ]);

            case 'st-words':
                if ($d->terms === []) {
                    return self::na('A search terms report.');
                }
                $w = self::filter($d->terms, static fn ($t): bool => stripos($t->added, 'excluded') === false && preg_match(self::WASTE, $t->text) === 1
                    && !($t->conv > 0) && ($t->cost > 0 || !$d->termStats));
                if ($w === []) {
                    return self::s('pass', ['ev' => 'No unconverted search term contains words like free, jobs, salary, how to or login.']);
                }
                $words = [];
                foreach ($w as $t) {
                    preg_match(self::WASTE, $t->text, $m);
                    $words[$m[1]] = ($words[$m[1]] ?? 0.0) + Numbers::orZero($t->cost);
                }
                $ranked = array_keys($words);
                usort($ranked, static fn (string $a, string $b): int => $words[$b] <=> $words[$a]);

                return self::s('warn', [
                    'ev' => self::pl(count($w), 'search term contains', 'search terms contain') . ' words that usually mean someone isn’t buying: ' . implode(', ', array_slice($ranked, 0, 8)) . '.',
                    'items' => array_map(fn ($t): string => $t->raw . ($t->cost > 0 || $t->cost < 0 ? ': ' . $this->money($t->cost) : ''), self::top(self::byCostDesc($w), 10)),
                    'copy' => implode("\n", array_map(static fn (string $k): string => "\"$k\"", array_keys($words))),
                    'copyLabel' => 'Copy as phrase match negatives',
                    'money' => self::orNull(self::sumCost($w)),
                    'fix' => 'Check each word fits your business (a free trial is fine to bid on; "free CRM" may not be), then add the ones that don’t as phrase match negatives on a shared list.',
                ]);

            case 'st-share':
                if ($d->terms === [] || !$d->termStats || !self::has($d, 'conv')) {
                    return self::na('A search terms report with cost and conversions.');
                }
                $tot = self::sumCost($d->terms);
                $z = self::sumCost(self::filter($d->terms, static fn ($t): bool => !($t->conv > 0)));
                if ($tot == 0) {
                    return self::skip('No search-term spend.');
                }
                $s = $z / $tot;
                if ($s < 0.5) {
                    return self::s('pass', ['ev' => self::pc($s) . ' of search-term spend went to searches that never converted.']);
                }

                return self::s('warn', [
                    'ev' => self::pc($s) . ' of search-term spend (' . $this->money($z) . ') went to searches that never converted.',
                    'money' => null,
                    'fix' => 'Some of this is the cost of finding what works. Above half, review the long tail weekly: tighten match types and add negatives for the patterns, not just single searches.',
                ]);

            case 'st-winners':
                if ($d->terms === [] || !self::has($d, 'conv')) {
                    return self::na('A search terms report with conversions.');
                }
                $kw = array_fill_keys(array_map(static fn ($k): string => $k->text, $d->keywords), true);
                $w = self::filter($d->terms, static fn ($t): bool => $t->conv >= 2
                    && preg_match('/added|excluded/i', (string) preg_replace('/^none$/i', '', $t->added)) !== 1
                    && !isset($kw[$t->text]) && $t->text !== $t->kw);
                if ($w === []) {
                    return self::s('pass', ['ev' => 'Every search term with 2 or more conversions is already a keyword.']);
                }
                usort($w, static fn ($a, $b): int => $b->conv <=> $a->conv);
                $n = count($w);

                return self::s('warn', [
                    'ev' => self::pl($n, 'search term converts', 'search terms convert') . ' but ' . ($n === 1 ? 'isn’t' : 'aren’t') . ' a keyword yet.',
                    'items' => array_map(fn ($t): string => "{$t->raw}: " . Numbers::text(Numbers::round($t->conv * 10) / 10) . ' conversions' . $this->costNote($t->cost), self::top($w, 10)),
                    'copy' => implode("\n", array_map(static fn ($t): string => "[{$t->text}]", $w)),
                    'copyLabel' => 'Copy as exact match keywords',
                    'money' => null,
                    'fix' => 'Add them as exact match keywords so you control their bids and ads.',
                ]);

            case 'neg-exist':
                if ($d->negatives === []) {
                    return self::na('Negative keywords: Google Ads Editor, or in Google Ads, Campaigns › Audiences, keywords, and content › Search keywords › Negative search keywords, then Download. Shared negative lists may not be in either; check those in Tools > Shared library.');
                }
                $s = self::searchCamps($d);
                if ($s === []) {
                    return self::skip('No live Search campaigns.');
                }
                $withNeg = array_fill_keys(array_map(static fn ($n): string => $n->campaign, $d->negatives), true);
                $none = self::filter($s, static fn ($c): bool => !isset($withNeg[$c->name]));
                if ($none === []) {
                    return self::s('pass', ['ev' => 'Every live Search campaign has its own negatives (' . self::pl(count($d->negatives), 'negative', 'negatives') . ' in all).']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($none), 'Search campaign has', 'Search campaigns have') . ' no negatives in this export.',
                    'items' => array_map(static fn ($c): string => $c->name, $none),
                    'money' => null,
                    'fix' => 'Apply a shared negative list (jobs, free, DIY and the like) to every Search campaign, then add campaign-specific ones from its search terms. If a shared list is already applied, this is fine: shared lists may not be in the export.',
                ]);

            case 'neg-conflict':
                if ($d->negatives === [] || $d->keywords === []) {
                    return self::na('Keywords and negative keywords together (a Google Ads Editor export has both).');
                }
                $hit = self::negativeConflicts($d);
                if ($hit === []) {
                    return self::s('pass', ['ev' => 'No negative keyword matches one of your live keywords.']);
                }
                $n = count($hit);
                $allGroup = array_filter($hit, static fn (array $h): bool => $h[1]->level !== 'adgroup') === [];

                return self::s('fail', [
                    'ev' => self::pl($n, 'live keyword is', 'live keywords are') . ' blocked by a negative in the same ' . ($allGroup ? 'ad group' : 'campaign') . ', so ' . ($n === 1 ? 'it' : 'they') . ' can’t show.',
                    'items' => array_map(static fn (array $h): string => "{$h[0]->raw} blocked by {$h[1]->match} negative \"{$h[1]->text}\" (" . ($h[1]->level === 'adgroup' ? 'ad group' : 'campaign') . " level, {$h[0]->campaign})", self::top($hit, 10)),
                    'money' => null,
                    'fix' => 'Remove or narrow the negative (switch it to exact match), or pause the keyword if the negative is right.',
                ]);

            case 'no-ads':
                if ($d->ads === [] || $d->groups === []) {
                    return self::na('Ads with their ad groups (Google Ads Editor, or an ads report).');
                }
                $e = self::filter($d->groups, static fn ($g): bool => $g->live && $g->c !== null && $g->c->type !== 'pmax' && ($g->explicit || $g->kws !== [])
                    && array_filter($g->ads, static fn ($a): bool => $a->live) === []);
                if ($e === []) {
                    return self::s('pass', ['ev' => 'Every live ad group has at least one live ad.']);
                }
                $n = count($e);

                return self::s('fail', [
                    'ev' => self::pl($n, 'live ad group has', 'live ad groups have') . ' no live ad, so ' . ($n === 1 ? 'it' : 'they') . ' can’t show.',
                    'items' => array_map(static fn ($g): string => "{$g->campaign} > {$g->name}", $e),
                    'money' => null,
                    'fix' => 'Write a responsive search ad for each, or pause the group.',
                ]);

            case 'two-rsas':
                if ($d->ads === [] || $d->groups === []) {
                    return self::na('Ads with their ad groups.');
                }
                $liveRsas = static fn ($g): int => count(array_filter($g->ads, static fn ($a): bool => $a->live && $a->type === 'rsa'));
                $g = self::filter($d->groups, static fn ($g): bool => $g->live && $g->c !== null && $g->c->type === 'search'
                    && array_filter($g->ads, static fn ($a): bool => $a->live) !== []);
                if ($g === []) {
                    return self::skip('No live Search ad groups with ads.');
                }
                $one = self::filter($g, static fn ($x): bool => $liveRsas($x) < 2);
                if ($one === []) {
                    return self::s('pass', ['ev' => 'Every live Search ad group has at least two responsive search ads.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($one), 'ad group has', 'ad groups have') . ' fewer than two live responsive search ads.',
                    'items' => array_map(static fn ($x): string => "{$x->campaign} > {$x->name}: " . $liveRsas($x), self::top($one, 10)),
                    'money' => null,
                    'fix' => 'Google suggests at least two responsive search ads with Good or Excellent ad strength in each ad group. Add a second with a different angle (price, speed, proof) and let the system learn which works.',
                ]);

            case 'strength':
                if (!self::has($d, 'strength')) {
                    return self::na('The Ad strength column (ads report or Google Ads Editor).');
                }
                $r = self::filter($d->ads, static fn ($a): bool => $a->live && $a->strength !== '' && preg_match('/pending|--|^-$/i', $a->strength) !== 1);
                if ($r === []) {
                    return self::skip('No live ad has a rating yet.');
                }
                $w = self::filter($r, static fn ($a): bool => preg_match('/poor|average/i', $a->strength) === 1);
                if ($w === []) {
                    return self::s('pass', ['ev' => 'All ' . self::pl(count($r), 'rated ad is', 'rated ads are') . ' Good or Excellent.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($w), 'live ad is', 'live ads are') . ' rated Poor or Average.',
                    'items' => array_map(fn ($a): string => self::where($a) . ": {$a->strength}" . $this->costNote($a->cost), self::top($w, 10)),
                    'money' => self::orNull(self::sumFinite($w, 'cost')),
                    'kind' => 'stake',
                    'fix' => 'Add headlines until there are 10 or more distinct ones, include your keywords, and unpin where you can. Ad strength rates the variety of what Google can combine, not how well the ad sells, so check results too.',
                ]);

            case 'headlines':
                return self::rsaCheck(
                    $d,
                    static fn ($a): bool => count($a->H) < 8,
                    static fn ($a): string => count($a->H) . ' headlines',
                    static fn (int $n): string => self::pl($n, 'responsive ad has', 'responsive ads have') . ' fewer than 8 headlines.',
                    'You can give each ad up to 15 headlines. More distinct headlines give Google more to test; 8 to 10 is a practical floor.',
                    'Every responsive ad has 8 or more headlines.',
                    false
                );

            case 'descs':
                return self::rsaCheck(
                    $d,
                    static fn ($a): bool => count($a->D) < 4,
                    static fn ($a): string => count($a->D) . ' descriptions',
                    static fn (int $n): string => self::pl($n, 'responsive ad has', 'responsive ads have') . ' fewer than 4 descriptions.',
                    'Each ad can have 4 descriptions (at least 2). Fill all four with different points: an offer, proof, a detail, a call to action.',
                    'Every responsive ad has 4 descriptions.',
                    true
                );

            case 'length':
                $r = self::filter($d->ads, static fn ($a): bool => $a->H !== [] || $a->D !== []);
                if ($r === []) {
                    return self::na('Ad text (headlines and descriptions from Google Ads Editor).');
                }
                $len = static function (string $s): int {
                    $n = 0;
                    foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
                        $n += preg_match('/[\x{1100}-\x{115F}\x{2E80}-\x{A4CF}\x{AC00}-\x{D7A3}\x{F900}-\x{FAFF}\x{FE30}-\x{FE4F}\x{FF00}-\x{FF60}\x{FFE0}-\x{FFE6}]/u', $ch) === 1 ? 2 : 1;
                    }

                    return $n;
                };
                $dki = static fn (string $s): bool => preg_match('/\{(keyword|location|countdown|customizer)[^}]*\}/i', $s) === 1;
                $over = [];
                foreach ($r as $a) {
                    foreach ($a->H as $h) {
                        if (!$dki($h) && $len($h) > 30) {
                            $over[] = self::where($a) . ": headline \"$h\" is " . $len($h) . ' characters (limit 30)';
                        }
                    }
                    foreach ($a->D as $x) {
                        if (!$dki($x) && $len($x) > 90) {
                            $over[] = self::where($a) . ': description is ' . $len($x) . ' characters (limit 90)';
                        }
                    }
                    foreach ([$a->path1, $a->path2] as $p) {
                        if ($p !== '' && $len($p) > 15) {
                            $over[] = self::where($a) . ": path \"$p\" is " . $len($p) . ' characters (limit 15)';
                        }
                    }
                }
                if ($over === []) {
                    return self::s('pass', ['ev' => 'Every headline, description and path is within its limit.']);
                }

                return self::s('fail', [
                    'ev' => self::pl(count($over), 'piece of ad text is', 'pieces of ad text are') . ' over the limit and won’t be accepted.',
                    'items' => self::top($over, 10),
                    'money' => null,
                    'fix' => 'Headlines take 30 characters, descriptions 90 and paths 15 (wide characters such as Chinese, Japanese and Korean count double). Shorten them before posting from Editor.',
                ]);

            case 'pins':
                $r = self::filter($d->ads, static fn ($a): bool => $a->live && $a->type === 'rsa' && $a->H !== []);
                if ($r === []) {
                    return self::na('Responsive ads with their headlines (Google Ads Editor).');
                }
                if (self::filter($r, static fn ($a): bool => $a->hasPins) === []) {
                    return self::na('The Headline position columns (Google Ads Editor).');
                }
                $filled = static fn (array $l): int => count(array_filter($l, static fn (string $x): bool => $x !== ''));
                $p = self::filter($r, static fn ($a): bool => $filled($a->HP) + $filled($a->DP) >= 3
                    || (count(array_filter($a->HP, static fn (string $x): bool => str_contains($x, '1'))) === 1 && count($a->H) > 1));
                if ($p === []) {
                    return self::s('pass', ['ev' => 'No responsive ad locks its first headline to one option or pins three or more assets.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($p), 'responsive ad pins', 'responsive ads pin') . ' heavily or always shows the same first headline.',
                    'items' => array_map(static fn ($a): string => self::where($a) . ': ' . $filled($a->HP) . ' headlines and ' . $filled($a->DP) . ' descriptions pinned', self::top($p, 10)),
                    'money' => null,
                    'fix' => 'Google says pinning isn’t recommended for most advertisers and can lower ad strength. If a line must show, pin two or three options to that position rather than one.',
                ]);

            case 'dup-h':
                $r = self::filter($d->ads, static fn ($a): bool => $a->live && count($a->H) > 1);
                if ($r === []) {
                    return self::na('Ad headlines (Google Ads Editor).');
                }
                $x = self::filter($r, static fn ($a): bool => count(array_unique(array_map(
                    static fn (string $h): string => (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($h, 'UTF-8')),
                    $a->H
                ))) < count($a->H));
                if ($x === []) {
                    return self::s('pass', ['ev' => 'No ad repeats a headline.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($x), 'ad repeats', 'ads repeat') . ' a headline.',
                    'items' => array_map([self::class, 'where'], self::top($x, 10)),
                    'money' => null,
                    'fix' => 'Replace the repeats with new angles. Repeats add nothing for Google to test and pull ad strength down.',
                ]);

            case 'eta':
                if ($d->ads === [] || !self::has($d, 'adtype')) {
                    return self::na('The Ad type column.');
                }
                $e = self::filter($d->ads, static fn ($a): bool => $a->live && $a->type === 'eta');
                if ($e === []) {
                    return self::s('pass', ['ev' => 'No live expanded text ads.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($e), 'expanded text ad is', 'expanded text ads are') . ' still live.',
                    'items' => array_map([self::class, 'where'], self::top($e, 10)),
                    'money' => null,
                    'fix' => 'They still serve but can’t be edited since 30 June 2022. If one performs well, copy its lines into a responsive search ad, then pause it once the new ad has a few weeks of data.',
                ]);

            case 'policy':
                if (!self::has($d, 'approval')) {
                    return self::na('The Approval status or Policy column.');
                }
                $bad = self::filter($d->ads, static fn ($a): bool => $a->live && preg_match('/disapproved|not eligible/i', $a->approval) === 1);
                $lim = self::filter($d->ads, static fn ($a): bool => $a->live && stripos($a->approval, 'limited') !== false);
                if ($bad === [] && $lim === []) {
                    return self::s('pass', ['ev' => 'Every live ad is approved.']);
                }

                return self::s($bad !== [] ? 'fail' : 'warn', [
                    'ev' => ($bad !== [] ? self::pl(count($bad), 'ad is', 'ads are') . ' disapproved' : '')
                        . ($bad !== [] && $lim !== [] ? ' and ' : '')
                        . ($lim !== [] ? self::pl(count($lim), 'ad is', 'ads are') . ' approved with limits' : '') . '.',
                    'items' => array_map(static fn ($a): string => self::where($a) . ": {$a->approval}", self::top([...$bad, ...$lim], 10)),
                    'money' => null,
                    'fix' => 'Open the policy detail on each ad, fix the text or the landing page it names, and appeal if you think it’s a mistake.',
                ]);

            case 'paths':
                if (!self::has($d, 'path1')) {
                    return self::na('The Path 1 column (Google Ads Editor).');
                }
                $r = self::filter($d->ads, static fn ($a): bool => $a->live && ($a->type === 'rsa' || $a->type === 'eta'));
                if ($r === []) {
                    return self::skip('No live text ads.');
                }
                $e = self::filter($r, static fn ($a): bool => $a->path1 === '');
                if ($e === []) {
                    return self::s('pass', ['ev' => 'Every live text ad has a display path.']);
                }

                return self::s('warn', [
                    'ev' => self::pl(count($e), 'ad has', 'ads have') . ' no display path.',
                    'items' => array_map([self::class, 'where'], self::top($e, 10)),
                    'money' => null,
                    'fix' => 'Add a path that echoes the search (yoursite.com/roof-repair/same-day). It’s free space that tells people where the click goes.',
                ]);

            case 'urls':
                if (!self::has($d, 'url')) {
                    return self::na('The Final URL column (Google Ads Editor).');
                }
                $r = self::filter($d->ads, static fn ($a): bool => $a->live && ($a->type === 'rsa' || $a->type === 'eta'));
                if ($r === []) {
                    return self::skip('No live text ads.');
                }
                $e = self::filter($r, static fn ($a): bool => $a->url === '');
                $http = self::filter($r, static fn ($a): bool => preg_match('#^http://#i', $a->url) === 1);
                if ($e === [] && $http === []) {
                    return self::s('pass', ['ev' => 'Every live text ad has an https final URL.']);
                }

                return self::s($e !== [] ? 'fail' : 'warn', [
                    'ev' => ($e !== [] ? self::pl(count($e), 'ad has', 'ads have') . ' no final URL' : '')
                        . ($e !== [] && $http !== [] ? ' and ' : '')
                        . ($http !== [] ? self::pl(count($http), 'ad sends', 'ads send') . ' people to an http page' : '') . '.',
                    'items' => array_map(static fn ($a): string => self::where($a) . ($a->url !== '' ? ': ' . $a->url : ''), self::top([...$e, ...$http], 10)),
                    'money' => null,
                    'fix' => 'Give each ad the https address of the page that matches its ad group.',
                ]);

            case 'clutter':
                if ($d->groups === []) {
                    return self::na('Ad groups with their status.');
                }
                $p = count(array_filter($d->groups, static fn ($g): bool => !$g->live));
                $all = count($d->groups);
                if ($all < 6) {
                    return self::skip('Fewer than 6 ad groups.');
                }
                if ($p / $all < 0.5) {
                    return self::s('pass', ['ev' => self::pc($p / $all) . ' of ad groups are paused or removed.']);
                }

                return self::s('warn', [
                    'ev' => self::pc($p / $all) . " of ad groups ($p) are paused or removed.",
                    'money' => null,
                    'fix' => 'Not a cost in itself, but it hides what’s running. Remove what you’ll never restart, or move it to one clearly named paused campaign.',
                ]);

            case 'concentration':
                $c = self::filter($d->campaigns, static fn ($c): bool => $c->live && $c->cost > 0);
                if (count($c) < 2) {
                    return $c !== [] ? self::skip('Only one campaign spends.') : self::na('Cost by campaign.');
                }
                $t = self::sumFinite($c, 'cost');
                $m = $c[0];
                foreach ($c as $x) {
                    if ($x->cost > $m->cost) {
                        $m = $x;
                    }
                }
                if ($m->cost / $t < 0.8) {
                    return self::s('pass', ['ev' => 'The biggest campaign takes ' . self::pc($m->cost / $t) . ' of spend.']);
                }

                return self::s('warn', [
                    'ev' => "{$m->name} takes " . self::pc($m->cost / $t) . ' of all spend.',
                    'money' => null,
                    'fix' => 'Fine if it’s your best campaign. If it mixes brand, generic and competitor searches, split them so each gets a budget and target that suits it.',
                ]);

            case 'brand-split':
                if ($d->campaigns === []) {
                    return self::na('Campaign names.');
                }
                if (!self::has($d, 'ctype') && $d->keywords === []) {
                    return self::na('Campaign type by campaign, or keywords.');
                }
                $s = self::searchCamps($d);
                if ($s === []) {
                    return self::skip('No live Search campaigns.');
                }
                if (self::filter($s, static fn ($c): bool => stripos($c->name, 'brand') !== false) !== []) {
                    return self::s('pass', ['ev' => 'A Search campaign is named for brand searches.']);
                }
                if (count($s) < 2) {
                    return self::skip('Only one Search campaign.');
                }

                return self::s('warn', [
                    'ev' => 'No Search campaign is named for brand searches.',
                    'money' => null,
                    'fix' => 'If people search for your name, keep those searches in their own campaign (and add your brand as a negative elsewhere). Brand clicks are cheap and convert well, so mixed in they flatter every other keyword’s numbers.',
                ]);

            case 'pmax-overlap':
                if (!self::has($d, 'ctype')) {
                    return self::na('Campaign type by campaign.');
                }
                $p = self::filter($d->campaigns, static fn ($c): bool => $c->live && $c->type === 'pmax');
                if ($p === [] || self::searchCamps($d) === []) {
                    return self::skip('Needs both a Performance Max and a Search campaign.');
                }

                return self::na('Which searches Performance Max wins isn’t in an export. In Google Ads, open the Performance Max campaign’s Insights for search term categories, and use brand exclusions if it’s taking your brand searches.');

            case 'auto-apply':
                return self::na('Not in any export. In Google Ads: Recommendations > Auto-apply settings. The Manage tab shows what’s switched on (adding keywords, broad match, budgets and more); the History tab shows what was applied.');

            case 'assets':
                return self::na('An assets report. In Google Ads, open Assets and check each Search campaign has 4 or more sitelinks, callouts and a structured snippet.');

            case 'schedule':
                return self::na('An hour-of-day report (Insights and reports > When ads showed). If leads come in by phone, show ads only when someone can pick up.');

            case 'change-history':
                return self::na('Not in an export. In Google Ads: Change history, filtered to the last 30 days. Look for changes by Google (Recommendations) or users you don’t recognise.');
        }

        throw new \LogicException("No check named $id");
    }

    /**
     * A ZERO_SALES check judged by ZeroSales: the rows that spent with no
     * conversions by more than chance, against the rows counted the same
     * way, and their spend less what it is still likely to be worth. A row
     * whose conversions are unavailable is neither tested nor counted. With
     * doubts, a flagged row Google counted conversions on is one to review
     * first (sureOrReview()), and its spend is the stake, not likely waste.
     *
     * @param list<\stdClass> $rows keywords, search terms or campaigns
     * @param callable(\stdClass): bool $tested whether a row can be flagged (a live keyword, a term not excluded)
     * @return array<string, mixed>
     */
    private function zeroSales(string $id, array $rows, callable $tested): array
    {
        [$one, $many] = ['kw-waste' => ['keyword', 'keywords'], 'st-waste' => ['search term', 'search terms'], 'camp-zero' => ['campaign', 'campaigns']][$id];
        $in = [];
        $add = static function (string $group, int $key, float $cost, float $cover, mixed $sales, bool $test) use (&$in): void {
            $in[$group]['cost'][$key] = $cost;
            $in[$group]['cover'][$key] = $cover;
            $in[$group]['sales'][$key] = is_float($sales) && is_finite($sales) && $sales > 0 ? $sales : 0.0;
            $in[$group]['test'][$key] = $test;
        };
        foreach ($rows as $i => $r) {
            if (!is_finite($r->cost) || $r->cost <= 0 || !is_float($r->conv) || !is_finite($r->conv)) {
                continue;
            }
            $group = is_string($r->countedBy ?? null) ? $r->countedBy : TrackedSales::GOOGLE;
            $add($group, $i, $r->cost, is_float($r->cover ?? null) ? $r->cover : 1.0, $r->conv, $tested($r));
            // Google counts every row: a row judged on Prosper202's count
            // still gives Google's rate its spend and Google's conversions.
            if ($group !== TrackedSales::GOOGLE && is_float($r->googleConv ?? null)) {
                // Untested, so columns() answers nothing under its $i, which
                // keeps each column a list: text keys cost the largest
                // export's peak several MB.
                $add(TrackedSales::GOOGLE, $i, $r->cost, 1.0, $r->googleConv, false);
            }
        }
        $j = ZeroSales::columns($in);
        unset($in);
        if ($j['tested'] === 0) {
            return self::skip('No ' . $one . ' to compare against: the ' . $many . ' counted the same way have no conversions.');
        }
        $flagged = array_keys(array_filter($j['rows'], static fn (array $o): bool => $o['flagged']));
        usort($flagged, static fn (int|string $a, int|string $b): int => $j['rows'][$b]['money'] <=> $j['rows'][$a]['money']);
        $tests = self::pl($j['tested'], $one, $many);
        $fdr = Numbers::text(ZeroSales::FDR * 100) . '%';
        if ($flagged === []) {
            $near = count(array_filter($j['rows'], static fn (array $o): bool => $o['p'] < 1 && $o['expected'] >= 2));

            return self::s('pass', ['ev' => 'No ' . $one . ' has spent with no conversions by more than chance across ' . $tests
                . ($near > 0 ? ' (' . self::pl($near, $one . ' was', $many . ' were') . ' expected 2 or more at the rate of the others and had none, which chance alone gives across that many)' : '')
                . '.']);
        }
        $isReview = fn (int|string $k): bool => $this->doubts !== []
            && is_float($rows[$k]->googleConv ?? null) && is_finite($rows[$k]->googleConv) && $rows[$k]->googleConv > 0;
        $review = array_values(array_filter($flagged, $isReview));
        $sure = array_values(array_filter($flagged, static fn (int|string $k): bool => !$isReview($k)));
        $say = static fn (float $x): string => Numbers::fixed($x, 1);
        $item = function (int|string $k) use ($rows, $j, $id, $say): string {
            $r = $rows[$k];
            $tail = ', 0 conversions where ' . $say($j['rows'][$k]['expected']) . ' were expected';

            return match ($id) {
                'kw-waste' => "{$r->raw} (" . ($r->match !== '' ? $r->match : 'match?') . '): ' . $this->money($r->cost) . $tail . ', ' . self::where($r),
                'st-waste' => "{$r->raw}: " . $this->money($r->cost) . $tail . ', ' . self::where($r),
                default => "{$r->name}: " . $this->money($r->cost) . $tail,
            };
        };
        $reviewItems = array_map(fn (int|string $k): string => $item($k) . self::bothCounts($rows[$k]), self::top($review, 12));
        $range = static function (array $keys) use ($j, $say): string {
            $expected = array_map(static fn (int|string $k): float => $j['rows'][$k]['expected'], $keys);

            return count($keys) === 1 ? $say($expected[0]) : $say(min($expected)) . ' to ' . $say(max($expected));
        };
        $against = ' were expected at the rate of the ' . $many . ' counted the same way: more than chance across ' . $tests
            . ' (Benjamini-Hochberg, ' . $fdr . ' false discovery rate)';
        $them = static fn (int $n): string => $n === 1 ? 'it' : 'them';
        if ($sure === []) {
            return self::s('warn', [
                'ev' => self::pl(count($review), $one . ' has', $many . ' have') . ' spent with no sales Prosper202 tracked where '
                    . $range($review) . $against . ', but Google counted conversions on ' . $them(count($review)) . '.',
                'items' => $reviewItems,
                'money' => array_sum(array_map(static fn (int|string $k): float => $rows[$k]->cost, $review)),
                'kind' => 'stake',
                'fix' => 'Don’t ' . ($id === 'camp-zero' ? 'pause or cut ' : 'pause ') . $them(count($review)) . ' yet: ' . $this->reviewWhy(count($review))
                    . ' Find which count is right first (see “Prosper202 tracks the sales Google counts”), then '
                    . ($id === 'camp-zero' ? 'cut the budget of any that still has no sales.' : 'pause or lower the bids of any that still has no sales.'),
            ]);
        }
        $money = array_sum(array_map(static fn (int|string $k): float => $j['rows'][$k]['money'], $sure));
        $out = [
            'ev' => self::pl(count($sure), $one . ' has', $many . ' have') . ' spent with no conversions where '
                . $range($sure) . $against . '.'
                . ($review === [] ? '' : ' Google counted conversions on ' . self::pl(count($review), 'more ' . $one, 'more ' . $many) . ' with none tracked; ' . (count($review) === 1 ? 'it is' : 'they are') . ' to review first.'),
            'items' => [...array_map($item, self::top($sure, 12)), ...$reviewItems],
            'money' => $money,
            'kind' => 'likely',
        ];
        $note = ' The money is their spend less what their conversions are still likely to be worth at the average cost per conversion.'
            . ($review === [] ? '' : ' Leave the ones marked “review first” as they are for now: ' . $this->reviewWhy(count($review)));

        return self::s('fail', $out + match ($id) {
            'kw-waste' => [
                'copy' => implode("\n", array_map(static fn (int|string $k): string => self::pasteRow([$rows[$k]->campaign, $rows[$k]->adgroup, $rows[$k]->raw, $rows[$k]->match]), $sure)),
                'fix' => 'Pause them, or lower their bids by half and give them two more weeks. Check the search terms each one matched first; the keyword may be fine and the matching too loose.' . $note,
            ],
            'st-waste' => [
                'copy' => implode("\n", array_map(static fn (int|string $k): string => "[{$rows[$k]->text}]", $sure)),
                'copyLabel' => 'Copy as exact match negatives',
                'fix' => 'Add the irrelevant ones as negatives. Exact match negatives (the copied list) block only that search; use phrase for a word that is never right for you.' . $note,
            ],
            default => [
                'fix' => 'Check the campaign’s conversion tracking first (a broken tag looks the same). If it’s tracking, pause it or cut its budget and move the money to campaigns that convert.' . $note,
            ],
        });
    }

    /** @return array<string, mixed> */
    private function qualityPart(AccountExport $d, string $k, string $name, string $fix): array
    {
        if (!self::has($d, $k)) {
            return self::na("The $name column on a keyword report (shown with Quality Score).");
        }
        $q = self::filter($d->keywords, static fn ($x): bool => $x->live && $x->$k !== '' && preg_match('/^(--|-)$/', $x->$k) !== 1);
        if ($q === []) {
            return self::skip('No keyword has a rating yet.');
        }
        $below = self::filter($q, static fn ($x): bool => stripos($x->$k, 'below') !== false);
        $tot = self::sumFinite($q, 'cost');
        $bc = self::sumFinite($below, 'cost');
        $sh = $tot > 0 ? $bc / $tot : count($below) / count($q);
        if ($sh < 0.2) {
            return self::s('pass', ['ev' => $below !== []
                ? "Keywords rated below average for $name take " . self::pc($sh) . ' of keyword spend.'
                : "No keyword is rated below average for $name."]);
        }

        return self::s('warn', [
            'ev' => self::pl(count($below), 'keyword is', 'keywords are') . " rated below average for $name, " . self::pc($sh) . ' of keyword spend.',
            'items' => array_map(fn ($x): string => "{$x->raw}: " . self::where($x) . $this->costNote($x->cost), self::top(self::byCostDesc($below), 8)),
            'money' => null,
            'fix' => $fix,
        ]);
    }

    /**
     * @param callable(\stdClass): bool $bad
     * @param callable(\stdClass): string $say
     * @param callable(int): string $ev
     * @return array<string, mixed>
     */
    private static function rsaCheck(AccountExport $d, callable $bad, callable $say, callable $ev, string $fix, string $passEv, bool $isDesc): array
    {
        $r = self::filter($d->ads, static fn ($a): bool => $a->live && $a->type === 'rsa' && ($isDesc ? ($a->D !== [] || $a->H !== []) : $a->H !== []));
        if ($r === []) {
            return self::na('Responsive ads with their text (Google Ads Editor).');
        }
        $b = self::filter($r, $bad);
        if ($b === []) {
            return self::s('pass', ['ev' => $passEv]);
        }

        return self::s('warn', [
            'ev' => $ev(count($b)),
            'items' => array_map(static fn ($a): string => self::where($a) . ': ' . $say($a), self::top($b, 10)),
            'money' => null,
            'fix' => $fix,
        ]);
    }
}
