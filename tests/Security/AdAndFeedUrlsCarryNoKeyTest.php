<?php

declare(strict_types=1);

namespace Tests\Security;

use PhpToken;
use PHPUnit\Framework\TestCase;

/**
 * Requests to ads.tracking202.com (header logo, Special offers) and to the
 * TV202 feed carry nothing from the account: neither page reads a parameter,
 * and a URL is kept in logs and history. Every such URL is built from string
 * literals and constants alone, so no key (or any other session value) can
 * be appended to it.
 */
final class AdAndFeedUrlsCarryNoKeyTest extends TestCase
{
    private const array MARKERS = ['TRACKING202_ADS_URL', 'ads.tracking202.com', 'api/feeds/tv202'];

    /** Where the URLs are built today; a site that moves must still be read here. */
    private const array SITES = ['202-account/index.php', '202-config/template.php', '202-tv/index.php'];

    public function testEveryAdAndFeedUrlIsBuiltFromLiteralsAndConstantsAlone(): void
    {
        $seen = [];
        $bad = [];
        foreach (self::servedFiles(['php']) as $rel => $path) {
            $tokens = array_values(array_filter(
                PhpToken::tokenize((string) file_get_contents($path)),
                static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
            ));
            foreach ($tokens as $i => $t) {
                if (!self::mentionsMarker($t)) {
                    continue;
                }
                $seen[$rel] = true;
                if ($t->is([T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML])) {
                    $bad[] = "$rel:{$t->line} builds the URL in an interpolated string or inline HTML";
                    continue;
                }
                $why = self::chainProblem($tokens, $i);
                if ($why !== null) {
                    $bad[] = "$rel:{$t->line} $why";
                }
            }
        }

        self::assertSame([], $bad, 'an ads.tracking202.com or TV202 feed URL takes a value from the request, session or database');
        foreach (self::SITES as $site) {
            self::assertArrayHasKey($site, $seen, "$site no longer builds its URL where this test reads it");
        }
    }

    public function testNoServedFileNamesTheOldParameterOrItsSessionCopy(): void
    {
        foreach (self::servedFiles(['php', 'js']) as $rel => $path) {
            $text = (string) file_get_contents($path);
            self::assertStringNotContainsString('t202aid', $text, "$rel sends the old account parameter");
            self::assertStringNotContainsString('user_cirrus_link', $text, "$rel keeps a copy of the API key for third-party URLs");
        }
    }

    public function testNoScriptBuildsAnAdOrFeedUrlWithAKey(): void
    {
        $scripts = self::servedFiles(['js']);
        self::assertNotSame([], $scripts, 'the scripts were found');
        foreach ($scripts as $rel => $path) {
            foreach (file($path) ?: [] as $n => $line) {
                foreach (self::MARKERS as $marker) {
                    if (str_contains($line, $marker)) {
                        self::assertDoesNotMatchRegularExpression('/api_?key|apikey|[?&]\w+=\s*[\'"]?\s*\+/i', $line, "$rel:" . ($n + 1));
                    }
                }
            }
        }
    }

    private static function mentionsMarker(PhpToken $t): bool
    {
        foreach (self::MARKERS as $marker) {
            if (str_contains($t->text, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The concatenation the marker sits in, both ways, may hold only string
     * literals and bare constants.
     *
     * @param list<PhpToken> $tokens
     */
    private static function chainProblem(array $tokens, int $at): ?string
    {
        $operand = static function (int $i) use ($tokens): ?string {
            $t = $tokens[$i] ?? null;
            if ($t === null) {
                return 'ends the file mid-expression';
            }
            if ($t->is(T_CONSTANT_ENCAPSED_STRING)) {
                return null;
            }
            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;
            if ($t->is(T_STRING) && !($next !== null && $next->text === '(')
                && !($prev !== null && $prev->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]))) {
                return null;
            }

            return "joins `{$t->text}` to the URL";
        };

        if (($why = $operand($at)) !== null) {
            return $why;
        }
        for ($i = $at + 1; isset($tokens[$i]) && $tokens[$i]->text === '.'; $i += 2) {
            if (($why = $operand($i + 1)) !== null) {
                return $why;
            }
        }
        for ($i = $at - 1; isset($tokens[$i]) && $tokens[$i]->text === '.'; $i -= 2) {
            if (($why = $operand($i - 1)) !== null) {
                return $why;
            }
        }

        return null;
    }

    /**
     * @param list<string> $extensions
     * @return array<string, string> repo-relative path => absolute path
     */
    private static function servedFiles(array $extensions): array
    {
        $root = dirname(__DIR__, 2);
        $skip = '#^(vendor|tests|node_modules|\.git|go-cli|sdk|docs|documentation|build|scripts)/|\.min\.js$#';
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            $rel = substr($file->getPathname(), strlen($root) + 1);
            if (!in_array($file->getExtension(), $extensions, true) || preg_match($skip, $rel) === 1) {
                continue;
            }
            $files[$rel] = $file->getPathname();
        }
        ksort($files);

        return $files;
    }
}
