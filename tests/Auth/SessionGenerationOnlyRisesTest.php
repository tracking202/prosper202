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
        $root = dirname(__DIR__, 2);
        $named = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f): bool => !in_array($f->getFilename(), ['vendor', 'tests', 'node_modules', '.git', 'go-cli'], true)
        ));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, 'user_session_generation')) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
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
