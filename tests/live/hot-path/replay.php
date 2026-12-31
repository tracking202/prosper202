<?php

declare(strict_types=1);

/**
 * The same requests to two copies of the code, answer by answer and row by
 * row. Run by tests/live/hot-path.sh; tests/live/README.md says what it shows.
 *
 *   php replay.php --base=REF|DIR --candidate=DIR|REF [--requests=N] [--seed=N] [--prove]
 *
 * 0: no difference but declared ones. 1: a difference. 2: it did not run, or
 * did not exercise what it is for.
 */

namespace HotPath;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require __DIR__ . '/lib.php';
require __DIR__ . '/traffic.php';
require __DIR__ . '/compare.php';
require __DIR__ . '/plants.php';

$options = getopt('', ['base:', 'candidate:', 'requests:', 'seed:', 'repo:', 'work:', 'prove']);
$work = (string) $options['work'];
$repo = (string) $options['repo'];
$requests = (int) ($options['requests'] ?? 10_000);
$seed = (int) ($options['seed'] ?? 202);
$trees = [];

/**
 * The differences the candidate declares and the base does not: a line that
 * was merged is spent, so a declaration never outlives its pull request.
 *
 * @return array<string, string>
 */
$declared = static function (Tree $base, Tree $candidate): array {
    $read = static function (string $file): array {
        $lines = [];
        foreach (is_file($file) ? (array) file($file, FILE_IGNORE_NEW_LINES) : [] as $n => $line) {
            if (trim((string) $line) === '' || str_starts_with((string) $line, '#')) {
                continue;
            }
            if (preg_match('/^(\S+\.php|\*|\(at the end\)) (\S+(?: row| \(removed\)\S*| \(removed\) row)?)\s+-- (\S.*)$/', (string) $line, $m) !== 1) {
                throw new CannotRun("$file:" . ($n + 1) . ': not "SCRIPT FIELD -- REASON": ' . $line);
            }
            $lines["$m[1] $m[2]"] = $m[3];
        }

        return $lines;
    };

    return array_diff_assoc($read("$candidate->dir/" . Tree::ALLOWED), $read("$base->dir/" . Tree::ALLOWED));
};

/** @param list<Tree> $trees what was made, for the caller to stop */
$main = static function () use (&$trees, $options, $work, $repo, $requests, $seed, $declared): int {
    $base = $trees[] = (new Tree($work, 'a'))->copyCode((string) $options['base'], $repo);
    $candidate = $trees[] = (new Tree($work, 'b'))->copyCode((string) $options[isset($options['prove']) ? 'base' : 'candidate'], $repo);

    if (isset($options['prove'])) {
        return Plants::prove($base, $candidate, $seed);
    }

    $details = "$work/differences.ndjson";
    @unlink($details);
    $replay = new Replay(new Side($base), new Side($candidate), new Traffic($seed), $declared($base, $candidate), $details);
    say("Replaying $requests requests (seed $seed)");
    $started = hrtime(true);
    $replay->run($requests, null, static function (int $done) use ($requests, $replay, $started): void {
        if ($done % 1000 === 0 && $done < $requests) {
            say(sprintf('  %d sent, %d with a difference, %d s', $done, $replay->differing, (hrtime(true) - $started) / 1e9));
        }
    });
    $replay->compareWhatIsStored();

    say(sprintf("\n%-18s %8s %8s  %s", 'script', 'requests', 'wrote', 'answered'));
    $idle = [];
    foreach (Traffic::MIX as $script => $_) {
        $seen = $replay->coverage[$script] ?? ['requests' => 0, 'wrote' => 0, 'statuses' => []];
        ksort($seen['statuses']);
        $statuses = implode(' ', array_map(static fn (int $s, int $n): string => "$s:$n", array_keys($seen['statuses']), $seen['statuses']));
        say(sprintf('%-18s %8d %8d  %s', $script, $seen['requests'], $seen['wrote'], $statuses));
        // cl.php only reads.
        if ($seen['requests'] === 0 || ($seen['wrote'] === 0 && $script !== 'cl.php')) {
            $idle[] = $script;
        }
    }
    $tables = array_keys(array_merge(...array_column($replay->coverage, 'tables')));
    sort($tables);
    say("\n" . count($tables) . ' tables written: ' . implode(' ', $tables));
    foreach ($replay->logs as $script => $count) {
        say("Note: $script logged something else in $count requests (not a difference; compare $base->log and $candidate->log)");
    }

    foreach ($replay->differences as $key => ['count' => $count, 'first' => $first, 'allowed' => $allowed]) {
        say(sprintf("\n%s %s: %d request%s\n    %s", $allowed === null ? 'DIFFERS' : 'declared', $key, $count, $count === 1 ? '' : 's', $first)
            . ($allowed === null ? '' : "\n    declared: $allowed"));
    }
    $undeclared = $replay->undeclared();
    say(sprintf("\n%d requests, %d with a difference; %d kinds of difference, %d not declared", $replay->requests, $replay->differing,
        count($replay->differences), count($undeclared)));
    if ($undeclared !== []) {
        say("Every difference, with its request: $details");
        return 1;
    }
    if ($idle !== []) {
        say('Not exercised, so nothing is shown for: ' . implode(' ', $idle) . '. Send more requests.');

        return 2;
    }
    say('The candidate answers and stores what the base does' . ($replay->differences === [] ? '.' : ', but for the differences declared.'));

    return 0;
};

// Not exit() inside the try: it would leave the servers and databases behind.
try {
    $claimed = claim();
    $code = $main();
} catch (CannotRun | \mysqli_sql_exception $e) {
    fwrite(STDERR, 'The replay did not run: ' . $e->getMessage() . "\n");
    $code = 2;
} finally {
    foreach ($trees as $tree) {
        $tree->stop();
    }
}
exit($code);
