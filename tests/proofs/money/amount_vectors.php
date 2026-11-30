<?php

declare(strict_types=1);

/**
 * Writes go-cli/cmd/testdata/amount_vectors.json: amounts as a revenue file
 * or an import file spells them, each with the units
 * RevenueUploadImporter::parseAmount() reads (null: refused).
 *
 * Run from the repository root, after a change to either reader's grammar:
 *   php tests/proofs/money/amount_vectors.php
 *
 * The file is checked on both sides by tests CI runs:
 * Tests\Conversion\GoAndPhpReadAmountsAlikeTest (PHP) and
 * TestImportAmountsReadAsTheServerReadsThem (go-cli/cmd). The seed is fixed,
 * so a run that changes the file means a reader changed.
 */

require __DIR__ . '/../../../vendor/autoload.php';

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\RevenueUploadImporter;
use Random\Engine\Mt19937;
use Random\Randomizer;

$raws = [
    '0', '-0', '0.0', '-0.00000', '1', '-1', '12.5', '12.50', '0.1', '0.00001', '0.000005', '0.000004', '-0.000005',
    '-0.000004', '0.000015', '1.999995', '1.9999949999', '999999.99999', '-999999.99999', '999999.999994',
    '0000012.5', '007', '$12.50', '-$3', '$-3', ' 12.50 ', "12.50\n", "\t7", "12\u{00A0}000", "1\u{00A0}234.5",
    '1,234.56', '100,000', '-1,234', '12,345.678905', '999,999.99999', '123,456.1',
    // Refused by both readers.
    '', ' ', '-', '.', '.5', '5.', '+1', '1e5', '1E2', '0x10', 'abc', '12abc', '1.2.3', '--1', '1-', '12,50', '1.234,56',
    '0,125', '1,23', '1,2345', ',123', '1,,234', '1,234,56', '01,234', '1,234.5,6', '1 000,5', '€5', '5%', 'NaN', 'INF',
    "1\t2", '١٢', '１２', '1_000', '(5)',
];
$r = new Randomizer(new Mt19937(20261130));
for ($i = 0; $i < 400; $i++) {
    $whole = match ($r->getInt(0, 4)) {
        0 => '0',
        1 => (string) $r->getInt(0, 9),
        2 => str_repeat('0', $r->getInt(0, 3)) . $r->getInt(0, 999999),
        default => (string) $r->getInt(0, 999998),
    };
    $fraction = '';
    for ($n = $r->getInt(0, 9), $j = 0; $j < $n; $j++) {
        $fraction .= (string) ($r->getInt(0, 2) === 0 ? [4, 5, 9, 0][$r->getInt(0, 3)] : $r->getInt(0, 9));
    }
    $text = $whole . ($fraction === '' ? '' : '.' . $fraction);
    if ($r->getInt(0, 5) === 0 && (int) $whole >= 1000 && $whole[0] !== '0') {
        $text = number_format((int) $whole) . ($fraction === '' ? '' : '.' . $fraction);
    }
    $raws[] = ($r->getInt(0, 3) === 0 ? '-' : '') . ($r->getInt(0, 9) === 0 ? '$' : '') . $text;
}

/** Whether $raw is a number parseAmount() refuses only for its size. */
function self_reads_past_a_row(string $raw): bool
{
    $clean = str_replace(['$', ' ', "\u{00A0}", ','], '', trim($raw));
    try {
        return preg_match('/^-?\d+(\.\d+)?$/D', $clean) === 1 && abs(Amount::toUnits($clean)) > Amount::columnMaxUnits();
    } catch (InvalidArgumentException) {
        return true;
    }
}

$vectors = [];
foreach (array_values(array_unique($raws)) as $raw) {
    $read = RevenueUploadImporter::parseAmount($raw);
    if ($read === null && self_reads_past_a_row($raw)) {
        // Past what a conversion row holds: the server's refusal, which the
        // Go reader leaves to the server (it knows no column).
        continue;
    }
    $vectors[] = ['raw' => $raw, 'units' => $read === null ? null : Amount::toUnits($read)];
}
$json = json_encode($vectors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$path = __DIR__ . '/../../../go-cli/cmd/testdata/amount_vectors.json';
if (file_put_contents($path, $json . "\n") === false) {
    fwrite(STDERR, "could not write $path\n");
    exit(1);
}
echo count($vectors), " vectors written\n";
