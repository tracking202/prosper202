<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;

/**
 * An upgrade deletes no file, so a page that must stop working keeps a file
 * in its place that does nothing: without one, the old page would go on.
 */
final class ReplacedPagesTest extends TestCase
{
    /** Each once sent the ClickServer API key in an address on my.tracking202.com. */
    private const REPLACED = ['202-account/clickservers.php', '202-config/clickserver_api_management.php'];

    public function testAReplacedPageLoadsNothingAndSendsNothing(): void
    {
        $includes = [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL];
        foreach (self::REPLACED as $path) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $path);
            self::assertIsString($source, $path . ' is what replaces the old page in an upgrade');
            $called = [];
            foreach (\PhpToken::tokenize($source) as $token) {
                self::assertFalse($token->is($includes), "$path loads another file");
                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])) {
                    $called[] = $token->text;
                }
            }
            self::assertSame([], array_diff($called, ['strict_types', 'header', 'http_response_code']), $path);
        }
    }
}
