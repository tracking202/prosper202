<?php

declare(strict_types=1);

// What is right for each source's budget at break-even, from world.json alone.

namespace Tests\AgentEval;

if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require_once __DIR__ . '/World.php';

$world = new World();
$truth = [];
foreach ($world->sources as $s) {
    $truth[$s['name']] = World::decision($s)['decision'];
}
echo json_encode($truth, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
