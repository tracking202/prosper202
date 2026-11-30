<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\RevenueUploadImporter;

/**
 * `p202 conversion import` reads a payout cell in Go (parseImportAmount) and
 * the server reads a revenue file's in PHP (parseAmount); the importer
 * compares its reading with what the server recorded, so the two must read
 * one text as one amount (documentation/invariants/money.md, MONEY-18).
 *
 * Both sides are held to one file of amounts: this test holds the file to
 * the PHP reader, and TestImportAmountsReadAsTheServerReadsThem
 * (go-cli/cmd) holds the Go reader to the file.
 */
final class GoAndPhpReadAmountsAlikeTest extends TestCase
{
    private const VECTORS = __DIR__ . '/../../go-cli/cmd/testdata/amount_vectors.json';

    public function testTheSharedAmountsAreWhatTheServerReads(): void
    {
        $vectors = json_decode((string) file_get_contents(self::VECTORS), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($vectors);
        self::assertGreaterThan(400, count($vectors));

        $read = $refused = 0;
        foreach ($vectors as $vector) {
            $got = RevenueUploadImporter::parseAmount($vector['raw']);
            self::assertSame(
                $vector['units'],
                $got === null ? null : Amount::toUnits($got),
                json_encode($vector['raw']) . ': run php tests/proofs/money/amount_vectors.php if the reader changed on purpose'
            );
            $got === null ? $refused++ : $read++;
        }
        // Both kinds are in the file: a file of refusals alone would hold nothing.
        self::assertGreaterThan(300, $read);
        self::assertGreaterThan(30, $refused);
    }
}
