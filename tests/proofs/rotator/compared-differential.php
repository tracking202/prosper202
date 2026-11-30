<?php

/**
 * Differential test of the two implementations of "these two criterion
 * values read as one": Prosper202\Rotator\Criterion::compared() and
 * go-cli's criterionCompared().
 *
 * It generates pairs of values (addresses in every spelling, countries,
 * devices, lists, the bytes each trims), answers each with the PHP code,
 * and writes them in the shape of tests/fixtures/rotator-criterion-values.json's
 * `compared` list. The Go test reads that file when P202_COMPARED_VECTORS
 * names it and fails on any pair it answers differently.
 *
 * Run (CI does not; it is a search, not a proof):
 *
 *   php tests/proofs/rotator/compared-differential.php 20000 > /tmp/compared.json
 *   (cd go-cli && P202_COMPARED_VECTORS=/tmp/compared.json go test ./cmd/ -count=1 \
 *       -run TestCriterionValuesCompareAsThePHPTreeComparesThem)
 *
 * A second argument is the seed; it is printed to stderr.
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\Rotator\Criterion;
use Random\Engine\Mt19937;
use Random\Randomizer;

$count = (int) ($argv[1] ?? 20000);
$seed = (int) ($argv[2] ?? random_int(0, 0x7FFFFFFF));
fwrite(STDERR, "seed $seed\n");
$r = new Randomizer(new Mt19937($seed));
$pick = static fn (array $from): mixed => $from[$r->getInt(0, count($from) - 1)];

$group = static fn (): string => $pick(['0', '1', 'db8', 'DB8', '0db8', 'ffff', 'FFFF', '77', '0077', 'a', '00a', '2001', '102', '304', '0000']);
$v4 = static fn (): string => implode('.', array_map(static fn (): string => $pick(['0', '1', '2', '3', '4', '10', '113', '203', '255', '256', '01', '']), range(1, $pick([4, 4, 4, 4, 3, 5]))));
$v6 = static function () use ($r, $group, $pick, $v4): string {
    $groups = array_map(static fn (): string => $group(), range(1, $r->getInt(1, 8)));
    $text = implode(':', $groups);
    if ($r->getInt(0, 1) === 1) {
        $at = $r->getInt(0, count($groups));
        $text = implode(':', array_slice($groups, 0, $at)) . '::' . implode(':', array_slice($groups, $at));
    }

    return $text . $pick(['', '', '', '', ':' . $v4(), '%eth0', '%1', '/64']);
};
$address = static fn (): string => $pick([$v4, $v6, $v6])();
$space = static fn (): string => $pick(['', '', '', ' ', "\t", "\n", "\x0B", "\0", "\f", "\u{00A0}", "\u{2003}", "\r"]);
$value = static function (string $type) use ($pick, $address, $space): string {
    $one = match ($type) {
        'ip' => $address(),
        'country' => $pick(['US', 'us', 'Us', 'United States(US)', 'USA(us)', 'DE', 'Germany(DE)', 'Germany', 'UK', 'x(DE)y', '(DE)', 'ALL', 'all', 'D', 'DEU', 'É', '']),
        'device' => $pick(['mobile', 'Mobile', 'MOBILE', 'Écran', 'écran', 'İ', 'i', 'ALL', 'aLl', 'bot', '']),
        default => $pick(['a', 'A', 'b', 'ALL', 'All', 'ſ', 's', 'K', "\u{212A}", '']),
    };

    return $space() . $one . $space();
};
$list = static function (string $type) use ($r, $value, $pick): string {
    $values = array_map(static fn (): string => $value($type), range(1, $r->getInt(1, 3)));

    return implode($pick([',', ',', ', ', ' ,']), $values);
};

$pairs = [];
for ($i = 0; $i < $count; $i++) {
    $type = $pick(['ip', 'ip', 'ip', 'country', 'device', 'c1']);
    $a = $list($type);
    // Half the pairs are a value against another spelling of it, where the two can disagree.
    $b = $r->getInt(0, 1) === 1 ? $list($type) : $pick([Criterion::compared($type, $a), strtoupper($a), strtolower($a), " $a ", $a . ',' . $a]);
    $pairs[] = ['type' => $type, 'a' => $a, 'b' => $b, 'same' => Criterion::compared($type, $a) === Criterion::compared($type, $b), 'why' => "generated, seed $seed"];
}

echo json_encode(['compared' => $pairs], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
