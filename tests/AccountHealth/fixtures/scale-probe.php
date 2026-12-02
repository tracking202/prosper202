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
 * one JSON line: the answer's score, or the refusal, with the time and the
 * peak memory.
 *
 * php scale-probe.php <autoload.php> <shape> <rows>
 */

require $argv[1];

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Controllers\ReportsController;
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
    case 'negatives':
        // Every keyword and negative in one campaign, sharing their words.
        $o = "Campaign,Ad group,Keyword,Match type,Status,Clicks,Cost,Conversions\n";
        for ($i = 0; $i < intdiv($n, 2); $i++) {
            $o .= "c,g,alpha beta w$i,Broad match,Enabled,1,1,0\n";
        }
        $o .= "\nCampaign,Ad group,Negative keyword,Match type\n";
        for ($i = 0; $i < $n - intdiv($n, 2); $i++) {
            $o .= "c,,alpha beta z$i,Phrase\n";
        }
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
$answer = HealthCheck::answer($d, 'USD', 'account', ['keywords' => $m['keywords'], 'judged_on' => $m['judged_on']], TrackedSales::gapCheck($m, false, 'Google Ads'));
$out = json_encode(['data' => $answer], JSON_THROW_ON_ERROR);
echo json_encode(['rows' => array_sum($d->read), 'checked' => $answer['checked'], 'seconds' => microtime(true) - $start, 'peak' => memory_get_peak_usage(), 'answer_bytes' => strlen($out)]), "\n";
