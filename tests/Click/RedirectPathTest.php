<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\RedirectPathScan;
use Tests\Support\SourceScan;

/**
 * The redirect path runs no third-party code, waits for no other server and
 * makes no unbounded read (documentation/features/redirect-path.md).
 *
 * The path is worked out, not listed: every file of tracking202/redirect/ is
 * an entry, and ReachableCode follows what each includes and calls. What the
 * reached code does that the rule is about (RedirectPathScan, SqlBounds) is
 * in BREAKS_THE_RULE, which the guide has to name, or in one of the lists of
 * decided places, each with how many it weighs and why it keeps the rule. A
 * new one fails until it is taken off the path or decided.
 *
 * What this does not see:
 *
 * - how long anything takes: a bounded read with a bad plan, a slow regex, a
 *   loop, a lock held by another request, memcache not answering;
 * - what a callback listed in CALLS is given: a parameter typed \Closure can
 *   be handed any closure by a caller that is itself on the path, whose body
 *   is then scanned where it is written, or a stored one, which is not;
 * - code reached by a name built at runtime (`'p202' . $x`), a method called
 *   by an attribute, a PHP extension, a php.ini auto_prepend_file, or the
 *   web server; and what the operator's own 202-config.php does;
 * - the inside of the two libraries, of PHP's own functions, and of an SQL
 *   function, trigger or view;
 * - SQL whose table or conditions are built at runtime (an unread table with
 *   no LIMIT is reported; an unread condition is taken for a value);
 * - the database and memcache, which the path cannot do without, and a URL
 *   opened by an object (SplFileObject, DOMDocument::load());
 * - work the page's script asks for after the redirect, and the endpoints of
 *   tracking202/static/ except the ones a redirect file includes.
 */
final class RedirectPathTest extends TestCase
{
    private const GUIDE = 'documentation/features/redirect-path.md';

    /**
     * What is on the path today and breaks the rule. Not exceptions: each is
     * named in the guide's list of what still breaks it, and this list only
     * shrinks. `how file::function` => how many.
     *
     * @var array<string, int>
     */
    private const BREAKS_THE_RULE = [
        // A redirector rule on the visitor's fraud score asks IPQualityScore while the visitor waits.
        'waits 202-config/Http/FixedHostRoute.php::exec' => 1,
        'waits 202-config/Attribution/WebhookGuard.php::systemResolve' => 2,
        'waits 202-config/Http/DnsLookup.php::askUdp' => 2,
        'waits 202-config/Http/DnsLookup.php::askTcp' => 2,
        // Libraries by other people: the user agent parser and the GeoIP database's reader.
        'foreign tracking202/redirect/offrtr.php::{main}' => 1,
        'foreign tracking202/redirect/rtr.php::{main}' => 1,
        'foreign 202-config/functions-click-visitor.php::parseUserAgentInfo' => 1,
        'foreign 202-config/Click/ClickBotDetector.php::deviceFamily' => 1,
        'foreign 202-config/functions-click-visitor.php::getGeoData' => 1,
        'foreign 202-config/functions-click-visitor.php::getIspData' => 1,
        'foreign 202-config/Http/EuropeanVisitor.php::forMany' => 1,
        // Lookups by a column no index serves: the whole table, when memcache does not have the answer.
        'unbounded 202-config/Rotator/RuleOrder.php::activeRules' => 1,
        'unbounded tracking202/redirect/offrtr.php::{main}' => 3,
        'unbounded tracking202/redirect/rtr.php::{main}' => 2,
        'unbounded 202-config/Repository/Mysql/MysqlDeviceRepository.php::findOrCreateBrowser' => 1,
        'unbounded 202-config/Repository/Mysql/MysqlDeviceRepository.php::findOrCreateDevice' => 1,
        'unbounded 202-config/Repository/Mysql/MysqlDeviceRepository.php::findOrCreatePlatform' => 1,
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateCountry' => 1,
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateIsp' => 1,
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateRegion' => 1,
        // A source's last seven days, summed when the hour's answer is not in memcache.
        'unbounded 202-config/Click/FacebookPixelAssistantScript.php::dynamicEpv' => 1,
        // Every click an address ever made, to find its last one within the day or the month.
        'unbounded 202-config/Click/LastClickFromAddress.php::latest' => 1,
        // The same clicks, to see whether one of them refused tracking.
        'unbounded 202-config/Identity/ConsentRefusal.php::standsAtAddress' => 1,
    ];

    private const OWN = 'Runs a closure its caller, in this tree, writes out.';
    private const LOCAL = 'A file of this server.';
    private const FEW = 'By an index, the rows of one record of the account\'s setup.';
    private const BY_NAME = 'By an index on the value: the rows that hold it, one in all but old data.';

    private const REFUSED = 'By the primary key or an index, the click that refused, and up to 400 of its visitor\'s'
        . ' (VisitorWithdrawal: BATCH times REQUEST_BATCHES); cron takes the rest.';

    /** @var array<string, array{int, string}> `how file::function` => [how many, why it keeps the rule] */
    private const DECIDED = [
        'waits 202-config/Click/UnsavedClickRedirects.php::record' => [3, self::LOCAL . ' Its lock is tried a few'
            . ' times, 5 ms apart, then the count is dropped.'],
        'waits 202-config/Click/UnsavedClickRedirects.php::contents' => [1, self::LOCAL],
        'waits 202-config/Http/DnsLookup.php::system' => [1, self::LOCAL],
        'waits 202-config/Http/DnsLookup.php::hostsEntries' => [1, self::LOCAL],
        'waits 202-config/Http/TrustedProxies.php::logAtMostHourly' => [1, self::LOCAL],
        'waits 202-config/Http/UnlistedProxySighting.php::read' => [1, self::LOCAL],
        'waits 202-config/Http/UnlistedProxySighting.php::write' => [1, self::LOCAL],
        'waits 202-config/connect2.php::p202LogRedirectHit' => [1, self::LOCAL],
        'waits api/v3/Support/ServerStateStore.php::mutateJsonFile' => [1, self::LOCAL],
        'waits api/v3/Support/ServerStateStore.php::readJsonFile' => [1, self::LOCAL],
        'waits api/v3/Support/ServerStateStore.php::unlinkIdleBucket' => [1, self::LOCAL],
        'waits api/v3/Support/ServerStateStore.php::unlinkUnheldLock' => [1, self::LOCAL],
        'waits api/v3/Support/ServerStateStore.php::writeJsonFileAtomic' => [1, self::LOCAL],
        'waits 202-config/Identity/ClickIdentity.php::attach' => [1, 'A link whose write deadlocked is tried again, at'
            . ' most five times, after 1 to 40 ms.'],
        'waits 202-config/connect2.php::p202ClickPathPrimaryOnly' => [1, 'Only when MySQL refuses the connection for'
            . ' having too many: three more tries, 150 ms in all, before the click is not saved.'],
        'waits tracking202/redirect/rtr.php::rtr_record_visit' => [1, 'A re-click whose write deadlocked is tried'
            . ' again, at most three times, after 5 to 90 ms.'],

        'calls a value 202-config/Click/AssistantClaim.php::fromList' => [1, self::OWN],
        'calls a value 202-config-sample.php::__construct' => [1, 'mysqli: P202_DB_CLASS, which names the audited'
            . ' connection, is defined by the pages and the API and not here.'],
        'calls a value 202-config/Click/AssistantClaim.php::judge' => [1, self::OWN],
        'calls a value 202-config/Click/ClickPathReads.php::setupRow' => [1, self::OWN],
        'calls a value 202-config/Click/FacebookPixelAssistantScript.php::bootstrapCache' => [1, self::OWN],
        'calls a value 202-config/Click/FacebookPixelAssistantScript.php::dynamicEpv' => [1, self::OWN],
        'calls a value 202-config/Click/FallbackRedirectUrl.php::refresh' => [2, self::OWN],
        'calls a value 202-config/Click/Filter/ClickFilterDecision.php::decide' => [3, self::OWN],
        'calls a value 202-config/Click/MysqlClickRepository.php::recordClick' => [1, self::OWN],
        'calls a value 202-config/Click/MysqlClickRepository.php::recordExitLocked' => [1, self::OWN],
        'calls a value 202-config/Click/MysqlClickRepository.php::recordReClick' => [2, self::OWN],
        'calls a value 202-config/Click/OpenAiBrowserRef.php::proof' => [1, self::OWN],
        'calls a value 202-config/Click/PageUpdate.php::clickScript' => [1, self::OWN],
        'calls a value 202-config/Click/PurLinkPageview.php::script' => [1, self::OWN],
        'calls a value 202-config/Consent/ConsentProof.php::script' => [1, self::OWN],
        'calls a value 202-config/Consent/Signals/SignalPolicy.php::apply' => [1, self::OWN],
        'calls a value 202-config/Conversion/Ledger/MysqlConversionLedger.php::clickTransaction' => [1, self::OWN],
        'calls a value 202-config/Database/Connection.php::atOneMoment' => [3, self::OWN],
        'calls a value 202-config/Database/Connection.php::bind' => [1, 'mysqli_stmt::bind_param(), with the'
            . ' values by reference.'],
        'calls a value 202-config/Database/Connection.php::number' => [1, self::OWN],
        'calls a value 202-config/Database/Connection.php::runBeforeCommit' => [1, self::OWN],
        'calls a value 202-config/Database/Connection.php::text' => [1, self::OWN],
        'calls a value 202-config/Database/Connection.php::begun' => [1, self::OWN],
        'calls a value 202-config/Database/Connection.php::withSavepoint' => [1, self::OWN],
        'calls a value 202-config/Database/ConnectionFactory.php::adoptPrimary' => [1, 'The DB class of the'
            . ' operator\'s 202-config.php.'],
        'calls a value 202-config/Database/InstallIdCache.php::resolve' => [3, self::OWN],
        'calls a value 202-config/Http/EgressProxy.php::configured' => [1, self::OWN],
        'calls a value 202-config/Http/EuropeanVisitor.php::mayBe' => [1, self::OWN],
        'calls a value 202-config/Http/FixedHostRoute.php::target' => [1, self::OWN],
        'calls a value 202-config/Http/PrivacyMode.php::tracksInFull' => [1, self::OWN],
        'calls a value 202-config/Identity/ClickIdentity.php::writeOwnedClickAgain' => [1, self::OWN],
        'calls a value 202-config/Identity/ConsentRefusal.php::whileLocked' => [2, self::OWN],
        'calls a value 202-config/Identity/VisitorWithdrawal.php::again' => [1, self::OWN],
        'calls a value 202-config/Referral/LinkTokens.php::fill' => [1, self::OWN],
        'calls a value 202-config/Referral/LinkTokens.php::forNewClick' => [1, self::OWN],
        'calls a value 202-config/Integrations/Registry.php::read' => [1, 'The manifests in this tree\'s own folder.'
            . ' Reached by name only: the label() on the path is EgressProxy\'s.'],
        'calls a value 202-config/Repository/Cache/CachedIds.php::remember' => [1, self::OWN],
        'calls a value 202-config/Repository/Cache/MemcacheIdCache.php::get' => [1, self::OWN],
        'calls a value 202-config/Repository/Cache/MemcacheIdCache.php::set' => [1, self::OWN],
        'calls a value 202-config/Repository/Cache/MemcacheRowCache.php::get' => [1, self::OWN],
        'calls a value 202-config/Repository/Cache/MemcacheRowCache.php::set' => [1, self::OWN],
        'calls a value 202-config/Rotator/FraudScore.php::isHigh' => [1, self::OWN],
        'calls a value 202-config/Rotator/RuleOrder.php::activeRules' => [2, self::OWN],
        'calls a value 202-config/Rotator/VisitorFacts.php::filtered' => [1, self::OWN],
        'calls a value 202-config/Rotator/VisitorFacts.php::fraud' => [1, self::OWN],
        'calls a value 202-config/functions-shared.php::p202CachedRead' => [1, self::OWN],
        'calls a value 202-config/functions-shared.php::p202ThroughCache' => [3, self::OWN],
        'calls a value 202-config/functions-shared.php::p202WithHeldCacheWrites' => [1, self::OWN],
        'calls a value 202-config/mysql-error-args.php::p202RecordMysqlErrorRow' => [1, self::OWN],
        'calls a value api/v3/Apps/Android/InstallToken.php::expand' => [1, self::OWN],
        'calls a value api/v3/Apps/Android/InstallTokenGrant.php::forRequest' => [1, self::OWN],
        'calls a value api/v3/Support/ServerStateStore.php::installIdFrom' => [1, self::OWN],
        'calls a value api/v3/Support/ServerStateStore.php::mutateJsonFile' => [1, self::OWN],
        'calls a value tracking202/redirect/offrtr.php::{main}' => [1, self::OWN],
        'calls a value tracking202/redirect/rtr.php::rtr_record_visit' => [3, self::OWN],

        'unbounded 202-config/Click/ClickPathReads.php::accountTracker' => [2, self::FEW],
        'unbounded 202-config/Click/ClickPathReads.php::sourceOfAnotherUser' => [1, self::FEW],
        'unbounded 202-config/Click/ClickPathReads.php::tracker' => [2, self::FEW],
        'unbounded tracking202/redirect/rtr.php::redirect_process' => [2, self::FEW],
        'unbounded 202-config/Click/FacebookPixelAssistantScript.php::pixelId' => [1, self::FEW],
        'unbounded 202-config/Click/OpenAiPixelScript.php::pixelId' => [1, self::FEW],
        'unbounded 202-config/Identity/IdentityGraph.php::keysOf' => [1, 'By the primary key and an index, one'
            . ' visitor and the keys merged into it.'],
        'unbounded 202-config/Identity/IdentityGraph.php::forgetClicks' => [2, self::REFUSED],
        'unbounded 202-config/Identity/IdentityGraph.php::deleteUnusedVisitors' => [3, self::REFUSED],
        'unbounded 202-config/Identity/IdentityGraph.php::merge' => [1, 'By the primary key and an index, one'
            . ' visitor and the keys merged into it.'],
        'unbounded 202-config/Click/PublisherCredit.php::grantingInstall' => [1, self::FEW],
        'unbounded 202-config/Click/UnrecordedSourceVariables.php::oldestSince' => [1, 'By an index, one kind of'
            . ' change-log row, which the caller writes at most once a day for a source.'],
        'unbounded 202-config/Click/StoredAddressIds.php::of' => [2, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateCity' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateIp' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlLocationRepository.php::findOrCreateSiteDomain' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlTrackingRepository.php::findOrCreateDynamic' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlTrackingRepository.php::findOrCreateKeyword' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlTrackingRepository.php::findOrCreateVariable' => [1, self::BY_NAME],
        'unbounded 202-config/Repository/Mysql/MysqlTrackingRepository.php::findOrCreateVariableSet' => [1, self::BY_NAME],
        'unbounded 202-config/Conversion/Ledger/LedgerReportSql.php::countedPredicate' => [1, 'By the primary key: the one'
            . ' row a ledger row reverses.'],
        'unbounded 202-config/Conversion/Ledger/RowCurrency.php::inForceDuring' => [1, 'By an index, the times the'
            . ' account\'s currency was changed since the window began.'],
        'unbounded 202-config/Conversion/Ledger/RowCurrency.php::recorded' => [1, 'By the index it groups by, one'
            . ' entry of it for each currency the account has recorded.'],
        'unbounded 202-config/Edge/ConfigChanges.php::note' => [1, 'FROM DUAL, one row; the edge\'s secret is asked for by'
            . ' its primary key.'],
        'unbounded 202-config/Click/EdgeClickIdRefused.php::__construct' => [1, 'A sentence, not a statement.'],

        'unread 202-config/connect2.php::include' => [2, 'The operator\'s 202-config.php, and Composer\'s autoloader.'],
        'unread 202-config/Click/TrackingBaseUrl.php::include' => [1, 'The base path the installer wrote,'
            . ' 202-config/base-path.php.'],
        'unread tracking202/static/dcs-update.php::include' => [2, 'The same two.'],
        'unread api/v3/Bootstrap.php::include' => [3, 'The same two, and the login helpers it names above.'],
        'unread tracking202/redirect/pt.php::include' => [1, 'One of the two recorders of tracking202/static/ it'
            . ' names above; both are followed.'],
        'unread 202-config/request-https.php::include' => [1, 'Classes of 202-config/Http/ named in the loop above it.'],
    ];

    public function testNothingNewIsOnTheRedirectPath(): void
    {
        $known = self::BREAKS_THE_RULE + self::DECIDED;
        $new = [];
        foreach (self::found() as $at => $places) {
            if (!isset($known[$at])) {
                array_push($new, ...$places);
            }
        }

        self::assertSame([], $new, "The redirect path runs no third-party code, waits for no other server and makes"
            . " no unbounded read (" . self::GUIDE . "). These are new on it:\n  " . implode("\n  ", $new)
            . "\nQueue the work for a cron job, or publish configuration the path reads. What keeps the rule and"
            . ' only looks like this goes in DECIDED with why.');
    }

    public function testEachEntryHoldsWhatItWeighed(): void
    {
        $weighed = self::BREAKS_THE_RULE
            + array_map(static fn (array $entry): int => $entry[0], self::DECIDED);
        $found = array_map('count', array_intersect_key(self::found(), $weighed));
        ksort($weighed);
        ksort($found);

        self::assertSame($weighed, $found, 'A listed place does this a different number of times than its entry'
            . ' weighs: one more is a new one, one gone comes off the list.');
        self::assertSame([], array_intersect_key(self::BREAKS_THE_RULE, self::DECIDED), 'a place breaks the rule or keeps it');
        self::assertLessThanOrEqual(23, count(self::BREAKS_THE_RULE), 'what breaks the rule only shrinks');
    }

    public function testTheGuideNamesWhatStillBreaksTheRule(): void
    {
        $guide = file_get_contents(SourceScan::repoRoot() . '/' . self::GUIDE);
        self::assertIsString($guide);
        $section = explode("\n## ", explode("\n## What still breaks the rule\n", $guide)[1] ?? '')[0];

        foreach (array_keys(self::BREAKS_THE_RULE) as $at) {
            [$file, $function] = explode('::', substr($at, (int) strpos($at, ' ') + 1));
            $name = $function === '{main}' ? basename($file) : $function;
            self::assertStringContainsString("`$name", $section, "$at breaks the rule and the guide does not say so");
        }
    }

    /** The scan is only worth its reach: a path it lost would pass with nothing on it. */
    public function testThePathIsFollowed(): void
    {
        $entries = RedirectPathScan::entries();
        self::assertContains('tracking202/redirect/dl.php', $entries);
        self::assertGreaterThanOrEqual(12, count($entries));
        $files = self::path()['files'];
        foreach (
            [
                '202-config/connect2.php', '202-config/functions-shared.php', '202-config/Click/MysqlClickRepository.php',
                '202-config/Click/ClickPathReads.php', '202-config/Identity/IdentityGraph.php',
                '202-config/Repository/Mysql/MysqlLocationRepository.php', '202-config/Rotator/FraudScore.php',
                'tracking202/static/record_simple.php', 'tracking202/static/record_adv.php', 'tracking202/static/dcs-update.php',
            ] as $reached
        ) {
            self::assertContains($reached, $files);
        }
        self::assertGreaterThanOrEqual(150, count($files));
        self::assertNotContains('202-config/template.php', $files, 'the signed-in page shell is not on the path');
        self::assertNotContains('202-config/functions-upgrade.php', $files);
    }

    /**
     * @dataProvider planted
     * @param array<string, string> $files beside entry.php
     */
    public function testAPlantedShapeIsCaught(string $entry, array $files, string $expected): void
    {
        $files += [
            '202-config/Database/Tables/T.php' => '<?php $s = "CREATE TABLE IF NOT EXISTS `202_hooks` (`id` int, `user_id` int,'
                . ' PRIMARY KEY (`id`), UNIQUE KEY `two` (`user_id`, `name`(20))) ENGINE=InnoDB";',
        ];
        $found = RedirectPathScan::path(['entry.php' => "<?php\n" . $entry] + $files, ['entry.php'])['found'];

        self::assertSame(
            $expected === '' ? [] : explode(', ', $expected),
            array_map(static fn (array $f): string => $f['how'] . ' ' . $f['at'], $found)
        );
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function planted(): iterable
    {
        $here = 'entry.php::{main}';

        // Waits.
        foreach (
            ['curl_exec($c)', '\curl_exec($c)', 'CURL_EXEC($c)', 'curl_multi_exec($m, $n)', 'fsockopen("h", 80)', 'mail("a", "b", "c")',
                'stream_socket_client("tcp://h:1")', 'gethostbyname($h)', 'dns_get_record("h")', 'shell_exec("x")', 'sleep(1)',
                'file_get_contents("https://h/")', 'file_get_contents($url)', 'fopen($url, "r")', 'fopen(filename: $url, mode: "r")',
                'new \SoapClient($w)', 'get_headers($url)', '@readfile($u)'] as $call
        ) {
            yield $call => ["\$x = $call;", [], "waits $here"];
        }
        yield 'a wait named as a callback' => ['array_map(\'curl_exec\', $handles);', [], "waits $here"];
        yield 'backticks' => ['$x = `curl h`;', [], "waits $here, waits $here"];
        yield 'a local file' => ['$x = file_get_contents(__DIR__ . "/a.txt") . file_get_contents(\'php://input\');', [], ''];

        // Code the source does not name.
        foreach (
            ['$hook($click)', '$hooks["click"]($click)', '($this->hook)($click)', '$o->$m($click)', '$o->{$m}($click)', '$c::m($click)',
                '$c::$m($click)', 'new $c($click)', 'call_user_func($hook, $click)', '\call_user_func_array($hook, [])', 'array_map($hook, $a)',
                'usort($a, $hook)', 'eval($code)', 'f()()'] as $call
        ) {
            yield $call => ["function f() {} $call;", [], "calls a value $here"];
        }
        yield 'each registered hook' => ['foreach ($hooks as $hook) { $hook($click); }', [], "calls a value $here"];
        yield 'a hook taken as a parameter' => [
            'fire($h); function fire(callable $hook) { $hook(); }', [], 'calls a value entry.php::fire',
        ];
        yield 'an extension file' => ['include $path;', [], 'unread entry.php::include'];
        yield 'each extension file' => ['foreach (glob("x/*.php") as $f) { require_once $f; }', [], 'unread entry.php::include'];
        yield 'an extension file beside one of the tree\'s' => [
            'include __DIR__ . "/a.php"; foreach ($plugins as $plugin) { include $plugin; }', ['a.php' => '<?php'], 'unread entry.php::include',
        ];
        yield 'a directory in a constant' => ['include PLUGIN_DIR . "/a.php";', ['a.php' => '<?php'], 'unread entry.php::include'];
        yield 'a package' => ['\Vendor\Sdk\Client::send($click);', [], "foreign $here"];
        yield 'a package, made' => ['use Vendor\Sdk\Client; $c = new Client();', [], "foreign $here"];
        yield 'a function nobody defines' => ['wp_do_action("click");', [], "foreign $here"];
        yield 'a closure written here' => ['$f = static fn (int $x): int => $x; echo $f(1); usort($a, fn ($a, $b) => 0);', [], ''];
        yield 'a closure replaced' => ['$f = fn () => 1; $f = $hooks[0]; $f();', [], "calls a value $here"];

        // Reads.
        $read = static fn (string $sql, string $expected): array => ["\$db->query(\"$sql\");", [], $expected];
        yield 'a table' => $read('SELECT * FROM 202_hooks', "unbounded $here");
        yield 'an account\'s rows' => $read('SELECT * FROM 202_hooks WHERE user_id = 1 ORDER BY id', "unbounded $here");
        yield 'a sum' => $read('SELECT SUM(id) FROM 202_hooks h WHERE h.user_id = $u', "unbounded $here");
        yield 'above an id' => $read('SELECT * FROM 202_hooks WHERE id > 5', "unbounded $here");
        yield 'joined on a key' => $read('SELECT 1 FROM 202_hooks a JOIN 202_hooks b ON a.id = b.id', "unbounded $here");
        yield 'a subquery' => $read('SELECT 1 FROM 202_hooks WHERE id = (SELECT MAX(id) FROM 202_hooks)', "unbounded $here");
        yield 'an update' => $read('UPDATE 202_hooks SET id = 1 WHERE user_id = 2', "unbounded $here");
        yield 'what an update sets' => $read('UPDATE 202_hooks SET id = ?', "unbounded $here");
        yield 'a delete' => $read('DELETE FROM 202_hooks WHERE user_id = 2', "unbounded $here");
        yield 'a key or something else' => $read('SELECT * FROM 202_hooks WHERE id = 1 OR user_id = 2', "unbounded $here");
        yield 'a key in one arm of a group' => $read('SELECT * FROM 202_hooks WHERE user_id = 2 AND (id = 1 OR (id = 2))', "unbounded $here");
        yield 'not a key\'s value' => $read('SELECT * FROM 202_hooks WHERE NOT (id = 1)', "unbounded $here");
        yield 'a key in an outer join' => $read('SELECT 1 FROM 202_hooks a LEFT JOIN 202_hooks b ON b.id = 5 WHERE a.user_id = 1', "unbounded $here");
        yield 'a key of a value read after grouping' => $read('SELECT id FROM 202_hooks GROUP BY user_id HAVING id = 5', "unbounded $here");
        yield 'a sum with a limit' => $read('SELECT SUM(id) FROM 202_hooks WHERE user_id = 1 LIMIT 1', "unbounded $here");
        yield 'groups with a limit' => $read('SELECT user_id FROM 202_hooks GROUP BY user_id LIMIT 1', "unbounded $here");
        yield 'a key in a group with no OR' => $read('SELECT * FROM 202_hooks WHERE ((id = 1) AND (user_id = 2 OR name = 3))', '');
        yield 'a key in an inner join' => $read('SELECT 1 FROM 202_hooks a JOIN 202_hooks b ON b.id = 5 AND a.user_id = b.user_id', '');
        yield 'a key\'s list' => $read('SELECT SUM(id) FROM 202_hooks WHERE (id IN (1, 2))', '');
        yield 'a limit' => $read('SELECT * FROM 202_hooks WHERE user_id = 1 LIMIT 5', '');
        yield 'a key' => $read('SELECT * FROM 202_hooks AS h WHERE h.id = ?', '');
        yield 'a key of two' => $read('SELECT * FROM 202_hooks WHERE user_id = ? AND name = ?', '');
        yield 'a click' => $read('SELECT * FROM 202_clicks WHERE click_id = $c', '');
        yield 'a row written' => $read('INSERT INTO 202_hooks (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1', '');

        // Wherever it is reached from.
        $waits = 'curl_exec($c);';
        yield 'included' => ['require __DIR__ . "/a/b.php";', ['a/b.php' => "<?php $waits"], 'waits a/b.php::{main}'];
        yield 'included from the root' => [
            'require __DIR__ . "/a/b.php";',
            ['a/b.php' => "<?php require_once substr(__DIR__, 0, -2) . '/c.php';", 'c.php' => "<?php $waits"],
            'waits c.php::{main}',
        ];
        yield 'one of several files' => [
            '$f = $x ? "a.php" : "b.php"; include __DIR__ . "/" . $f;', ['b.php' => "<?php $waits", 'a.php' => '<?php'],
            'waits b.php::{main}, unread entry.php::include',
        ];
        yield 'a function of another file' => [
            'fire();', ['a.php' => "<?php if (!function_exists('fire')) { function fire() { $waits } }"], 'waits a.php::fire',
        ];
        $class = "<?php namespace N; class C { public function __construct() {} function go() { $waits } static function at() { $waits } }";
        yield 'a method' => ['use N\C; $c = new C(); $c->go();', ['c.php' => $class], 'waits c.php::go'];
        yield 'a method of an object it is handed' => [
            'new N\C; go($o); function go($o) { $o?->go(); }', ['c.php' => $class], 'waits c.php::go',
        ];
        yield 'a static method' => ['N\C::at();', ['c.php' => $class], 'waits c.php::at'];
        yield 'an inherited method' => [
            '(new D())->go();', ['c.php' => $class, 'd.php' => '<?php class D extends \N\C {}'], 'waits c.php::go',
        ];
        yield 'an implementation' => [
            'new D; new U(new D);',
            [
                'i.php' => '<?php interface I { function go(); }',
                'd.php' => "<?php class D implements I { function go() { $waits } }",
                'u.php' => '<?php class U { function __construct(private I $i) { $this->i->go(); } }',
            ],
            'waits d.php::go',
        ];
        yield 'a callback by name' => ['register_shutdown_function("fire");', ['a.php' => "<?php function fire() { $waits }"], 'waits a.php::fire'];
        yield 'a callback on an object' => ['new N\C; set_error_handler([$c, "go"]);', ['c.php' => $class], 'waits c.php::go'];
        yield 'a destructor' => ['new D;', ['d.php' => "<?php class D { function __destruct() { $waits } }"], 'waits d.php::__destruct'];
        yield 'in a closure' => ['p(function () { ' . $waits . ' }); function p() {}', [], "waits $here"];

        // And not where it is not.
        yield 'not called' => ['echo 1;', ['a.php' => "<?php function fire() { $waits }", 'c.php' => $class], ''];
        yield 'asked about, not called' => ['function_exists("fire");', ['a.php' => "<?php function fire() { $waits }"], ''];
        yield 'only off the click path' => [
            '$on = p202OnTheClickPath(); if (!$on) { fire(); }',
            ['a.php' => "<?php function fire() { $waits } function p202OnTheClickPath() {}"], '',
        ];
        yield 'on it as well' => [
            '$on = p202OnTheClickPath(); $on = $x; if (!$on) { fire(); }',
            ['a.php' => "<?php function fire() { $waits } function p202OnTheClickPath() {}"], 'waits a.php::fire',
        ];
    }

    /** @return array<string, list<string>> `how file::function` => each place, with how it is reached */
    private static function found(): array
    {
        $found = [];
        foreach (self::path()['found'] as $place) {
            $found[$place['how'] . ' ' . $place['at']][] = $place['how'] . ' ' . $place['at'] . ':' . $place['line']
                . ' ' . mb_substr($place['text'], 0, 160) . "\n    reached by " . $place['way'];
        }

        return $found;
    }

    /**
     * The scan of this tree, in a PHP of its own: it holds 350 MB of tokens,
     * and the suite is within 100 MB of phpunit.ci.xml's memory limit.
     *
     * @return array{files: list<string>, found: list<array{at: string, line: int, how: string, text: string, way: string}>}
     */
    private static function path(): array
    {
        static $path = null;
        if ($path === null) {
            $code = 'require $argv[1]; echo json_encode(' . RedirectPathScan::class . '::ofTheTree(), JSON_THROW_ON_ERROR);';
            exec(implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'display_errors=stderr', '-r', $code, '--',
                SourceScan::repoRoot() . '/vendor/autoload.php',
            ])), $out, $status);
            self::assertSame(0, $status, 'the scan of the tree did not finish');
            $path = json_decode(implode("\n", $out), true, 512, JSON_THROW_ON_ERROR);
        }

        return $path;
    }
}
