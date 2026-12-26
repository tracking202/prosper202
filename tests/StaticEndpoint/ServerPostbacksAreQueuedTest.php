<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;

/**
 * No request path sends a traffic source's server postback (pixel type 4)
 * itself; every one is queued in the notification outbox with the
 * conversion it announces and sent from there (Codex P1 on PR #157).
 *
 * gpb.php sent type 4 synchronously after the conversion committed, and only
 * while the row was new: a send that threw after the commit answered an
 * error, the network's retry was a duplicate, and the postback was never
 * sent. Queued in the row's transaction, the worker retries it.
 *
 * What this holds, over every PHP file under tracking202/, api/ and
 * 202-config/: each call of p202FireTrafficSourcePixels() passes a literal
 * `false` as its fifth argument ($server), and each call of
 * TrafficSourcePixels::fire() passes a literal `false` as its sixth. A file
 * that renders the markup types that way and records its own conversion
 * also asks the writer to queue (`'notify_traffic_source' => true`). The goal
 * notifier queues through the engine, so it is held only to the first rule.
 *
 * And none of them sends the queue before answering (66H8): gpb.php and
 * upx.php did, up to 20 URLs at 10 seconds each, so a slow traffic source held
 * the network's postback open. Outside the outbox and the cron worker, only
 * p202SendQueuedPostbacksAfterAnswer() calls sendDue(), after releasing the
 * client, and both endpoints call it last.
 */
final class ServerPostbacksAreQueuedTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    /** The two definitions, which pass the flag through rather than choose it. */
    private const DEFINITIONS = [
        '202-config/static-endpoint-helpers.php',
        '202-config/Conversion/TrafficSourcePixels.php',
    ];

    /** @return list<string> */
    private static function files(): array
    {
        $out = [];
        foreach (['tracking202', 'api', '202-config'] as $dir) {
            $it = new \RecursiveIteratorIterator(\Tests\Support\SourceScan::tree(self::ROOT . $dir));
            foreach ($it as $file) {
                if ($file->getExtension() === 'php') {
                    $out[] = substr($file->getPathname(), strlen(self::ROOT));
                }
            }
        }
        sort($out);

        return $out;
    }

    /** @return list<array{0: int, 1: string, 2: int}> significant tokens */
    private static function tokens(string $src): array
    {
        $out = [];
        foreach (token_get_all($src) as $t) {
            if (is_array($t)) {
                if (!in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $out[] = [$t[0], $t[1], $t[2]];
                }
            } else {
                $out[] = [0, $t, 0];
            }
        }

        return $out;
    }

    /**
     * The calls in $src of the function `$name` (bare or `\`-qualified,
     * not a method) or of the static `Class::$name` when $class is given,
     * each as [line, list of argument token-texts].
     *
     * @return list<array{0: int, 1: list<string>}>
     */
    private static function calls(string $src, string $name, ?string $class = null): array
    {
        $t = self::tokens($src);
        $n = count($t);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if (strcasecmp(ltrim($t[$i][1], '\\'), $name) !== 0 || ($t[$i + 1][1] ?? null) !== '(') {
                continue;
            }
            $prev = $t[$i - 1] ?? [0, '', 0];
            if ($class === null) {
                if (in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                    continue;
                }
            } else {
                $owner = $t[$i - 2][1] ?? '';
                $isOwner = strcasecmp(substr(ltrim($owner, '\\'), -strlen($class)), $class) === 0;
                if ($prev[0] !== T_DOUBLE_COLON || !$isOwner) {
                    continue;
                }
            }
            $args = [];
            $current = '';
            $depth = 0;
            for ($k = $i + 1; $k < $n; $k++) {
                $text = $t[$k][1];
                if (in_array($text, ['(', '[', '{'], true)) {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        if (trim($current) !== '') {
                            $args[] = trim($current);
                        }
                        break;
                    }
                } elseif ($text === ',' && $depth === 1) {
                    $args[] = trim($current);
                    $current = '';
                    continue;
                }
                $current .= $text . ' ';
            }
            $out[] = [$t[$i][2], $args];
        }

        return $out;
    }

    public function testNoRequestPathSendsAServerPostbackItself(): void
    {
        $firing = [];
        foreach (self::files() as $file) {
            if (in_array($file, self::DEFINITIONS, true)) {
                continue;
            }
            $src = (string) file_get_contents(self::ROOT . $file);
            foreach (self::calls($src, 'p202FireTrafficSourcePixels') as [$line, $args]) {
                self::assertSame(
                    'false',
                    strtolower($args[4] ?? '(omitted)'),
                    "$file:$line calls p202FireTrafficSourcePixels() without \$server = false, so it sends the type-4 postbacks "
                    . 'itself; queue them with the conversion (notify_traffic_source); the worker sends them'
                );
                $firing[$file] = true;
            }
            foreach (self::calls($src, 'fire', 'TrafficSourcePixels') as [$line, $args]) {
                self::assertSame(
                    'false',
                    strtolower($args[5] ?? '(omitted)'),
                    "$file:$line calls TrafficSourcePixels::fire() without \$server = false"
                );
            }
        }
        self::assertArrayHasKey('tracking202/static/gpb.php', $firing, 'the scan found the postback endpoint');
        self::assertArrayHasKey('tracking202/static/upx.php', $firing, 'and the universal pixel');

        foreach (array_keys($firing) as $file) {
            $src = (string) file_get_contents(self::ROOT . $file);
            $queues = false;
            foreach (self::calls($src, 'p202RecordConversion') as [, $args]) {
                $queues = $queues || preg_match("/'notify_traffic_source'\s*=>\s*true\b/i", $args[1] ?? '') === 1;
            }
            self::assertTrue($queues, "$file renders the traffic source's pixels but never asks p202RecordConversion() to queue its server postbacks");
        }
    }

    /**
     * Every caller says whether the visitor consented (AdPlatformConsent):
     * fire() sends nothing without the answer, so a call that leaves it out
     * would hold back every pixel, and one that passes null would too.
     */
    public function testEveryCallerPassesTheVisitorsConsent(): void
    {
        $arg = static function (array $args, int $position): string {
            foreach ($args as $a) {
                if (preg_match('/\Aconsent :\s*(.*)\z/s', $a, $m) === 1) {
                    return trim($m[1]);
                }
            }

            return $args[$position] ?? '(omitted)';
        };
        $seen = [];
        foreach (self::files() as $file) {
            if ($file === '202-config/Conversion/TrafficSourcePixels.php') {
                continue;
            }
            $src = (string) file_get_contents(self::ROOT . $file);
            foreach ([['p202FireTrafficSourcePixels', null, 6], ['fire', 'TrafficSourcePixels', 7]] as [$name, $class, $position]) {
                foreach (self::calls($src, $name, $class) as [$line, $args]) {
                    $consent = $arg($args, $position);
                    self::assertNotContains(strtolower($consent), ['(omitted)', 'null'], "$file:$line calls $name() without the visitor's consent: pass AdPlatformConsent::ofConversion() (or ofClick(), or the answer already read)");
                    $seen[] = "$file $name";
                }
            }
        }
        foreach (['tracking202/static/gpb.php p202FireTrafficSourcePixels', 'tracking202/static/upx.php p202FireTrafficSourcePixels',
            '202-config/Click/PurLinkPixels.php fire', '202-config/Goals/TrafficSourceNotifier.php fire',
            '202-config/static-endpoint-helpers.php fire'] as $caller) {
            self::assertContains($caller, $seen, 'the scan found ' . $caller);
        }
    }

    public function testNoRequestPathSendsTheQueue(): void
    {
        $sending = [];
        $read = 0;
        foreach (self::files() as $file) {
            // The queues' definitions; DestinationQueue::sendDue() is called only by the cron worker, which the scan does not read.
            $senders = [
                '202-config/Notifications/NotificationOutbox.php',
                '202-config/Destinations/DestinationQueue.php',
                '202-config/static-endpoint-helpers.php',
                // Slack's and Telegram's notices: sent by the cron job, or at the request's end once its answer has gone (below).
                '202-config/Notifications/NoticeQueue.php',
                // Attribution exports' files: sent by the export runner, which nothing here makes (below).
                '202-config/Attribution/ExportDeliveries.php',
                '202-config/Attribution/ExportRunner.php',
            ];
            if (in_array($file, $senders, true)) {
                continue;
            }
            $read++;
            $t = self::tokens((string) file_get_contents(self::ROOT . $file));
            foreach ($t as $i => $token) {
                if (strcasecmp($token[1], 'sendDue') === 0 && ($t[$i + 1][1] ?? null) === '(' && strcasecmp($t[$i - 1][1] ?? '', 'function') !== 0) {
                    $sending[] = $file . ':' . $token[2];
                }
                $made = strrchr('\\' . $token[1], '\\');
                if (in_array(strtolower($made), ['\\exportrunner', '\\exportdeliveries'], true) && ($t[$i - 1][0] ?? null) === T_NEW) {
                    $sending[] = $file . ':' . $token[2];
                }
            }
        }
        self::assertGreaterThan(100, $read, 'the scan read the tree');
        self::assertSame([], $sending, 'a request path sends queued postbacks before it answers');

        $helpers = (string) file_get_contents(self::ROOT . '202-config/static-endpoint-helpers.php');
        self::assertSame(2, substr_count($helpers, '->sendDue('), 'the helpers send in two places');
        $body = substr($helpers, (int) strpos($helpers, 'function p202ReleaseSender('));
        $body = substr($body, 0, (int) strpos($body, "\nif (!function_exists("));
        self::assertStringContainsString('$released = fastcgi_finish_request();', $body, 'by releasing the client');
        self::assertStringContainsString("if (\$released !== true) {\n            return false;", $body, 'and saying whether it did');
        foreach (['p202SendQueuedPostbacksAfterAnswer' => 'if (!p202ReleaseSender()) {', 'p202WorkPostbacksAfterAnswer' => 'if (!$released) {'] as $name => $gate) {
            $body = substr($helpers, (int) strpos($helpers, 'function ' . $name . '('));
            $body = substr($body, 0, (int) strpos($body, '->sendDue('));
            self::assertStringContainsString($gate . "\n            return;", $body, "$name() sends after releasing the client, and only then");
            self::assertSame(1, substr_count($body, 'function '), "$name() was read alone");
        }
        self::assertStringContainsString("\n        \$released = p202ReleaseSender();\n", $body);

        // The notice queues send a request's notices in one place, after
        // the answer: FPM's finish (false there is a request already finished),
        // or LiteSpeed's when it says it finished; anywhere else, not at all.
        $notices = (string) file_get_contents(self::ROOT . '202-config/Notifications/NoticeQueue.php');
        self::assertSame(2, substr_count($notices, 'sendDue('), 'its definition and one call');
        $body = substr($notices, (int) strpos($notices, 'private static function sendQueuedHere('));
        $body = substr($body, 0, (int) strpos($body, '->sendDue('));
        self::assertMatchesRegularExpression(
            "/if \\(PHP_SAPI === 'fpm-fcgi' && function_exists\\('fastcgi_finish_request'\\)\\) \\{"
                . "[^}]*fastcgi_finish_request\\(\\);\\s*\\} elseif \\(!function_exists\\('litespeed_finish_request'\\)"
                . " \\|\\| litespeed_finish_request\\(\\) !== true\\) \\{\\s*return;/",
            $body,
            'after releasing the client'
        );

        // pb.php and the payment notifications queue too since QZ3M, px.php and gpx.php since TX4Z, and send after their answer the same way.
        $after = ['tracking202/static/gpb.php', 'tracking202/static/upx.php', 'tracking202/static/pb.php',
            'tracking202/static/px.php', 'tracking202/static/gpx.php',
            'tracking202/static/cb202.php', 'tracking202/static/jvzoo.php', 'tracking202/static/paykickstart.php',
            'tracking202/static/shopify.php', 'tracking202/static/zpn.php'];
        foreach ($after as $file) {
            $t = self::tokens((string) file_get_contents(self::ROOT . $file));
            $last = null;
            foreach ($t as $i => $token) {
                if ($token[0] === T_STRING && ($t[$i + 1][1] ?? null) === '(') {
                    $last = $token[1];
                }
            }
            self::assertSame('p202SendQueuedPostbacksAfterAnswer', $last, "$file sends after its last output");
        }
    }

    public function testTheCallReaderReadsArgumentsNotText(): void
    {
        $src = '<?php p202FireTrafficSourcePixels($db, f($a, $b), [1, 2], null, false); '
            . '$o->p202FireTrafficSourcePixels($x); '
            . "p202RecordConversion(\$db, ['a' => g(1, 2), 'notify_traffic_source' => true], 'x'); "
            . 'X\\TrafficSourcePixels::fire($c, 1, [], null, true, false); Other::fire(1, 2, 3, 4, 5, 6);';
        $fire = self::calls($src, 'p202FireTrafficSourcePixels');
        self::assertCount(1, $fire, 'a method of the same name is not the function');
        self::assertSame(['$db', 'f ( $a , $b )', '[ 1 , 2 ]', 'null', 'false'], $fire[0][1]);
        self::assertCount(1, self::calls($src, 'fire', 'TrafficSourcePixels'), 'another class\'s fire() is not this one');
        self::assertSame('false', self::calls($src, 'fire', 'TrafficSourcePixels')[0][1][5]);
        self::assertMatchesRegularExpression(
            "/'notify_traffic_source'\s*=>\s*true\b/",
            self::calls($src, 'p202RecordConversion')[0][1][1]
        );
    }
}
