<?php

declare(strict_types=1);

// Run by FatigueInputTest under php -d memory_limit=128M: $argv[1] ads of
// $argv[2] days each, generated and handed to FatigueInput one ad at a time
// (as the controller reads them), analyzed and presented as the API answers.
// Prints one line of JSON: the limit, the peak, the seconds, the ads answered.

use Api\V3\Controllers\FatigueController;
use Prosper202\Report\Fatigue\FatigueInput;
use Prosper202\Report\Fatigue\FatigueModel;
use Tests\Report\Fatigue\FatigueCases;
use Tests\Report\Fatigue\FatigueRandom;

if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$ads = (int) ($argv[1] ?? 0);
$days = (int) ($argv[2] ?? 0);
$started = microtime(true);
$rng = new FatigueRandom(20261214);
$last = FatigueCases::FIRST + $days - 1;
$settled = $last - 3;
$input = new FatigueInput($settled, $settled);
for ($i = 0; $i < $ads; $i++) {
    $ad = FatigueCases::ad(
        $rng,
        "Ad $i",
        $days,
        $i % 5 === 0 ? intdiv($days, 2) : 0,
        2000 + 40 * ($i % 50),
        0.05,
        $i % 3 === 0 ? -0.004 : 0.0,
        1.0,
        150.0,
        0.2,
        $i % 17 === 0 ? 6 : 0
    );
    foreach ($ad['days'] as $j => $day) {
        $ad['days'][$j]['conv'] = $day['clicks'];
        $ad['days'][$j]['revenue'] = 2.5 * $day['clicks'];
        $ad['days'][$j]['mix'] = 0.9 + 0.2 * $rng->next();
    }
    $input->add($ad);
}
$data = $input->data($input->anySpend(), true);
$model = FatigueModel::analyze($data, ['settled' => $settled, 'salesSettled' => $settled, 'events' => 'sales']);
$answer = FatigueController::present($model, $data, [], 'utm_content');
$json = json_encode($answer, JSON_THROW_ON_ERROR);

echo json_encode([
    'limit' => ini_get('memory_limit'),
    'peak_mb' => round(memory_get_peak_usage() / 1048576, 1),
    'seconds' => round(microtime(true) - $started, 2),
    'ads' => count($answer['data']),
    'judged' => $answer['summary']['judged'],
    'days_read' => $input->daysRead(),
    'days_kept' => $input->daysKept(),
    'bytes' => strlen($json),
]), "\n";
