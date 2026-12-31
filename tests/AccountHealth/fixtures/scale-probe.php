<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * ExportScaleTest's child process: one export of the shape named, run the
 * way POST /reports/account-health runs it with a traffic source named
 * (the body decoded, the export read, the most breakdown rows the
 * controller reads matched, the checks run, the answer encoded). Prints
 * one JSON line: the answer's score, or the refusal, with the time, the
 * peak memory and what PHP took from the system for it (held, which is what
 * the memory limit counts).
 *
 * php scale-probe.php <autoload.php> <shape> <rows>
 */

require $argv[1];

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Controllers\ReportsController;
use Prosper202\AccountHealth\AccountAudit;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\HealthCheck;
use Prosper202\AccountHealth\TrackedSales;

$shape = $argv[2];
$n = (int) $argv[3];
$o = '';
switch ($shape) {
    case 'keyword-per-campaign':
        // No campaign report: each campaign's spend comes from its keyword.
        $o = "Campaign,Ad group,Keyword,Clicks,Cost,Conversions,Conv. value\n";
        for ($i = 0; $i < $n; $i++) {
            $o .= "c$i,g,k$i,9,1,0,0\n";
        }
        break;
    case 'ads':
        $h = '';
        for ($j = 1; $j <= 15; $j++) {
            $h .= "Headline $j,Headline $j position,";
        }
        $o = "Campaign,Ad group,{$h}Description 1,Description 2,Description 3,Description 4,Clicks,Cost\n";
        for ($i = 0; $i < $n; $i++) {
            $o .= "c,g$i," . str_repeat('h,,', 15) . "d1,d2,d3,d4,1,1\n";
        }
        break;
    case 'groups':
        $o = "Campaign,Ad group,Ad group status\n";
        for ($i = 0; $i < $n; $i++) {
            $o .= "c$i,g,on\n";
        }
        break;
    case 'terms':
        $o = "Search term,Campaign,Ad group,Keyword,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < $n; $i++) {
            $o .= "t$i,c,g,k,1,1,0\n";
        }
        break;
    case 'sculpt':
        // One exact keyword per ad group, and an exact negative of the same
        // text in each of as many other ad groups: none of them blocks.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= "c,g$i,alpha,Exact match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            $o .= "c,n$i,alpha,Exact\n";
        }
        break;
    case 'phrasemiss':
        // Every keyword holds both words of every negative, out of order.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= "c,g,alpha beta w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            $o .= "c,,beta alpha,Phrase\n";
        }
        break;
    case 'phrase-distinct':
        // Every keyword holds alpha, beta and gamma; each negative is a
        // different phrase of 8 or 9 of those words, so none blocks.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= "c,g,alpha beta gamma w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            [$x, $digits] = $i < 3 ** 8 ? [$i, 8] : [$i - 3 ** 8, 9];
            $words = [];
            for ($j = 0; $j < $digits; $j++, $x = intdiv($x, 3)) {
                $words[] = ['alpha', 'beta', 'gamma'][$x % 3];
            }
            $o .= 'c,,' . implode(' ', $words) . ",Phrase\n";
        }
        break;
    case 'broad-shared':
        // Half the keywords hold alpha and beta, half gamma; each negative is a
        // different broad of 8 or 9 of alpha, beta and gamma, so none blocks.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= 'c,g,' . ($i % 2 === 0 ? 'alpha beta' : 'gamma') . " w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            [$x, $digits] = $i < 3 ** 8 ? [$i, 8] : [$i - 3 ** 8, 9];
            $words = [];
            for ($j = 0; $j < $digits; $j++, $x = intdiv($x, 3)) {
                $words[] = ['alpha', 'beta', 'gamma'][$x % 3];
            }
            $o .= 'c,,' . implode(' ', $words) . ",Broad\n";
        }
        break;
    case 'broad-subsets':
        // Each keyword holds 10 of 20 shared words; each negative is a broad of
        // 11 of them, a different set each, so none blocks and none is merged.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        $twenty = array_map(static fn (int $j): string => "v$j", range(0, 19));
        $pick = static function (int $seed, int $count) use ($twenty): string {
            mt_srand($seed);
            $words = $twenty;
            shuffle($words);

            return implode(' ', array_slice($words, 0, $count));
        };
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= 'c,g,' . $pick($i, 10) . " w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            $o .= 'c,,' . $pick(5_000_000 + $i, 11) . ",Broad\n";
        }
        break;
    case 'phrase-long':
        // The same with 40 words of a, b and c in each keyword and
        // each negative: more phrase words than the automaton holds.
        $forty = static function (int $seed): string {
            mt_srand($seed);
            $words = [];
            for ($j = 0; $j < 40; $j++) {
                $words[] = ['a', 'b', 'c'][mt_rand(0, 2)];
            }

            return implode(' ', $words);
        };
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= 'c,g,' . $forty($i) . " w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            $o .= 'c,,' . $forty(5_000_000 + $i) . ",Phrase\n";
        }
        break;
    case 'phrase-run':
        // One keyword of one word over and over, as long as the byte cap
        // allows, and a phrase negative of that word as many times as the
        // phrase automaton holds, then a word that never follows it.
        $negative = str_repeat('a ', AccountAudit::PHRASE_NODES - 1) . 'b';
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\nc,g,b,Broad match,Enabled,1,1,0\nc,g,";
        $tail = ",Broad match,Enabled,1,1,0\n\nCampaign,Ad group,Negative keyword,Match type\nc,,$negative,Phrase\n";
        $o .= rtrim(str_repeat('a ', intdiv(AccountHealthController::MAX_EXPORT_BYTES - strlen($o) - strlen($tail) - 100, 2))) . $tail;
        break;
    case 'quote-cell':
        // One row whose keyword is a word and then quotes, up to the byte cap.
        $o = "Campaign,Ad group,Keyword,Clicks,Cost\nc,g,x";
        $o .= str_repeat('"', AccountHealthController::MAX_EXPORT_BYTES - strlen($o) - 5) . ",1,1\n";
        break;
    default:
        fwrite(STDERR, "unknown shape $shape\n");
        exit(2);
}
if (strlen($o) > AccountHealthController::MAX_EXPORT_BYTES) {
    fwrite(STDERR, "the $shape export is over the byte cap\n");
    exit(2);
}
$raw = json_encode(['export' => $o, 'ppc_network_id' => 3], JSON_THROW_ON_ERROR);
unset($o);
$payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
$start = microtime(true);
try {
    $d = ExportReader::read($payload['export']);
} catch (\InvalidArgumentException $e) {
    echo json_encode(['refused' => $e->getMessage(), 'peak' => memory_get_peak_usage()]), "\n";
    exit(0);
}
$keywords = [];
for ($i = 0; $i < AccountHealthController::KEYWORD_PAGES * ReportsController::BREAKDOWN_MAX_LIMIT; $i++) {
    $keywords[] = ['name' => "k$i", 'clicks' => 9, 'conversions' => $i % 2, 'revenue' => 1.0];
}
$campaigns = [];
for ($i = 0; $i < AccountHealthController::CAMPAIGN_PAGES * ReportsController::BREAKDOWN_MAX_LIMIT; $i++) {
    $campaigns[] = ['name' => "c$i", 'clicks' => 9, 'conversions' => 1, 'revenue' => 1.0];
}
$m = TrackedSales::apply($d, $keywords, $campaigns, static fn (string $s): string => $s);
$answer = HealthCheck::answer($d, 'USD', 'account', ['keywords' => $m['keywords'], 'judged_on' => $m['judged_on']], TrackedSales::gapCheck($m, 'Google Ads'));
$out = json_encode(['data' => $answer], JSON_THROW_ON_ERROR);
echo json_encode(['rows' => array_sum($d->read), 'longest' => array_reduce($d->keywords, static fn (int $m, object $k): int => max($m, strlen((string) $k->raw)), 0), 'checked' => $answer['checked'], 'seconds' => microtime(true) - $start, 'peak' => memory_get_peak_usage(), 'held' => memory_get_peak_usage(true), 'answer_bytes' => strlen($out)]), "\n";
