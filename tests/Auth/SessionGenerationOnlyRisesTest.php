<?php

declare(strict_types=1);

namespace Tests\Auth;

use PHPUnit\Framework\TestCase;

/**
 * A user's session generation only rises (documentation/invariants/auth.md,
 * AUTH-06): connect.php ends a session whose generation is not the row's, so
 * a write that set the counter back to a value an ended session holds would
 * sign that session in again.
 *
 * Every PHP file of the served tree is read: wherever SQL assigns
 * user_session_generation, it assigns `user_session_generation + 1`. A write
 * built from parts this cannot join is not seen; the column's name appears
 * in the tree only in the files listed here, so a new writer shows up as a
 * new file to read.
 */
final class SessionGenerationOnlyRisesTest extends TestCase
{
    /** Files that name the column, and whether each writes it. */
    private const NAMED_IN = [
        '202-config/Database/Tables/UserTables.php' => false,
        '202-config/User/SessionGeneration.php' => true,
        '202-config/User/UserDataPurge.php' => true,
        '202-config/User/UserStanding.php' => false,
        '202-config/functions-auth.php' => false,
        '202-config/functions-upgrade.php' => false,
    ];

    public function testEveryWriteOfTheGenerationCountsItUpByOne(): void
    {
        $named = [];
        foreach (\Tests\Support\SourceScan::phpFiles() as $relative => $source) {
            if (str_starts_with($relative, 'go-cli/') || !str_contains($source, 'user_session_generation')) {
                continue;
            }
            // An assignment in SQL: the column, `=`, and not a comparison's `==`, `= ?` in a WHERE, or `=>`.
            preg_match_all('/user_session_generation`?\s*=(?![=>])\s*([^,\'"]*)/', $source, $writes);
            $counts = 0;
            foreach ($writes[1] as $assigned) {
                self::assertMatchesRegularExpression(
                    '/^`?user_session_generation`?\s*\+\s*1\b/',
                    trim($assigned),
                    "$relative assigns the generation something other than itself plus one"
                );
                $counts++;
            }
            $named[$relative] = $counts > 0;
        }
        ksort($named);
        self::assertSame(self::NAMED_IN, $named);
    }
}
