<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * Every visitor address the click path keeps is p202StoredVisitorIp(): the
 * VisitorIp address, masked when the owner's privacy setting holds back for
 * the visitor. Privacy mode used to mask only the $ip_address global, which
 * none of the storage read — dl.php, rtr.php and the landing-page recorders
 * stored the address as it arrived whatever the setting said.
 *
 * What it reads, in every served file: every call to findOrCreateIp() (the
 * address index), whose address is the last argument, the 'ip' entry of the
 * array handed to p202RecordConversion() and p202RecordLegacyConversion(),
 * and the address LastClickFromAddress::find() looks a visitor's last click
 * up by. Each must be exactly `p202StoredVisitorIp()` unless ALLOWED names
 * the site and why — the sign-in's own address, the index's decorator — and
 * an ALLOWED site that is gone fails too, so the list cannot rot. It used
 * to read only tracking202/ and connect2.php, so an address stored anywhere
 * else was never asked about; StoredAddressWritesTest now asks the same
 * question of every SQL write of an address column. And no file in
 * tracking202/ writes its own by-address lookup in SQL: the five that did
 * matched REMOTE_ADDR — a proxy's address, under which no click is stored —
 * and never an IPv6 click.
 *
 * The other direction too: the click filter compares the address a click
 * ARRIVED from with the operator's sign-in address, which is stored as it
 * arrived; comparing the stored, masked one, it matched nobody under privacy
 * and the owner's own clicks were counted. FILTER::verdict() reads the
 * arrived address itself now, and every call passes the three arguments it
 * takes — a call still handing it an address would shift the user id into
 * the address's place.
 */
final class StoredVisitorIpSourceTest extends TestCase
{
    private const STORED = 'p202StoredVisitorIp()';

    /** An address compared in SQL: `202_ips.ip_address = …`, any table alias. */
    private const ADDRESS_MATCH = '/\\bip_address\\s*=/i';

    /** @var array<string, array<string, string>> file => allowed value => why */
    private const ALLOWED = [
        '202-config/PaymentNotification/Processor.php' => [
            '$request->senderAddress' => 'a payment provider\'s notification (PayKickstart\'s IPN, JVZoo\'s'
                . ' JVZIPN, ClickBank\'s INS, Zaxaa\'s ZPN): the address is the provider\'s server, never a visitor\'s'
                . ' (InboundRequest::fromGlobals()), and connect.php, the endpoints\' bootstrap, has no privacy state',
        ],
        '202-config/Conversion/PostbackQueue/PostbackWorker.php' => [
            '(string)($receipt->log[\'ip\']??\'\')' => 'a postback kept before it was answered: the address its'
                . ' endpoint handed to p202RecordConversion(), checked there',
        ],
        '202-config/Privacy/PersonData.php' => [
            '$masked' => 'a deleted person\'s click kept for its app install: its stored address, shortened (StoredVisitorIp::mask())',
        ],
        '202-config/Privacy/AccountRetention.php' => [
            'StoredVisitorIp::mask((string)$address)' => 'the account\'s address window: a stored address, shortened',
        ],
        '202-config/InboundLog/InboundReplay.php' => [
            'self::NO_VISITOR' => 'a refused server postback recorded from the inbound log: the sender was a network\'s'
                . ' server, whose address the log never keeps, so the conversion is stored with none',
        ],
        '202-config/functions-shared.php' => [
            '\Prosper202\Http\VisitorIp::fromServer($_SERVER)' => 'record_mysql_error() off the click path'
                . ' (p202OnTheClickPath()), on connect.php\'s pages: the signed-in pages, the sign-in page and'
                . ' the cron jobs, and ClickBank\'s server; no tracking-link visitor reaches connect.php',
        ],
        '202-config/static-endpoint-helpers.php' => [
            '(string)($opts[\'ip\']??\'\')' => 'p202RecordLegacyConversion() handing its own \'ip\''
                . ' to p202RecordConversion(): checked at its callers',
        ],
        '202-config/User/SignInRecord.php' => [
            '$address' => 'record() handing its argument on: its one caller, 202-login.php, passes $login_ip,'
                . ' the signed-in user\'s own address, an operator\'s record kept as it arrived: the click filter'
                . ' compares a click\'s arrived address with it (FILTER::checkUserIP)'
                . ' (testTheSignInRecordsTheAddressItSignedInFrom)',
        ],
        '202-config/Click/LastClickFromAddress.php' => [
            '$address' => 'find() handing its argument to ConsentRefusal::standsAtAddress(): checked at its callers',
        ],
        '202-config/Repository/Mysql/MysqlLookupBatch.php' => [
            '$address' => 'the ids of a chunk of edge clicks, handing its argument to the repository: its one caller,'
                . ' EdgeVisitReader, passes the draft\'s storedIp, StoredVisitorIp::mask() of the address unless the'
                . ' account tracks in full (EdgeParityIntegrationTest holds it equal to dl.php\'s)',
        ],
        '202-config/Repository/Cached/CachedLocationRepository.php' => [
            '$address' => 'the caching decorator handing its argument to the repository it wraps:'
                . ' checked at its callers',
        ],
    ];

    public function testEveryStoredVisitorAddressIsTheMaskedOne(): void
    {
        $problems = [];
        $read = 0;
        $used = [];
        foreach (self::sites() as [$path, $line, $what, $value]) {
            $read++;
            if ($value === self::STORED) {
                continue;
            }
            if (isset(self::ALLOWED[$path][$value])) {
                $used[$path][$value] = true;
                continue;
            }
            $shown = $value === '' ? '(nothing readable)' : $value;
            $problems[] = sprintf('%s:%d  %s takes %s', $path, $line, $what, $shown);
        }

        // dl.php, rtr.php, the two landing-page recorders and the error log
        // store a click address; gpb, gpx, upx, pb, px and cb202 a
        // conversion's; off.php, rtr.php and the pixels' same-IP fallback
        // (p202SameIpFallbackClick()) look a visitor's last click up by it;
        // the sign-in, the operator pages' error log and the index's
        // decorator are listed.
        self::assertGreaterThanOrEqual(18, $read, 'the scan finds the storage and lookup sites');
        self::assertSame([], $problems, "A visitor address is stored or looked up without the privacy mask:\n  "
            . implode("\n  ", $problems)
            . "\nPass p202StoredVisitorIp(): the VisitorIp address, masked when p202AddressMasked() says so"
            . ' (StoredVisitorIp::forAccount() where connect2.php is not loaded).');

        $stale = [];
        foreach (self::ALLOWED as $path => $values) {
            foreach (array_keys($values) as $value) {
                if (!isset($used[$path][$value])) {
                    $stale[] = $path . '  ' . $value;
                }
            }
        }
        self::assertSame([], $stale, "Listed sites the scan no longer finds; drop them:\n  " . implode("\n  ", $stale));
    }

    /** SignInRecord::record()'s address is listed for its one caller, which hands it the sign-in's own. */
    public function testTheSignInRecordsTheAddressItSignedInFrom(): void
    {
        $callers = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (stripos($source, 'SignInRecord') !== false && $path !== '202-config/User/SignInRecord.php') {
                $callers[] = $path;
            }
        }
        self::assertSame(['202-config/functions-auth.php'], $callers, 'SignInRecord has one caller');

        $source = (string) file_get_contents(SourceScan::repoRoot() . '/202-config/functions-auth.php');
        $records = array_values(array_filter(
            CallArgs::calls($source, ['record']),
            static fn (array $call): bool => $call['operator'] === '->'
        ));
        self::assertCount(1, $records, 'one ->record() call');
        self::assertSame('$login_ip', CallArgs::text($records[0]['args'][1] ?? []), 'the second argument');

        $pages = 0;
        foreach (SourceScan::phpFiles() as $path => $page) {
            foreach (CallArgs::calls($page, ['completeSignIn']) as $call) {
                $pages++;
                self::assertSame('$login_ip', CallArgs::text($call['args'][2] ?? []), "$path:{$call['line']}: the address");
            }
        }
        self::assertSame(2, $pages, 'the password page and the two-factor page');
    }

    public function testTheClickFilterIsCalledWithTheArgumentsItTakes(): void
    {
        $calls = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            foreach (CallArgs::calls($source, ['startFilter', 'verdict']) as $call) {
                // FILTER::verdict(), and the startFilter() it replaced, by any receiver.
                if ($call['name'] === 'startfilter' || strtolower($call['receiver']) === 'filter') {
                    $calls[] = [$path, $call['line'], count($call['args']), $call['name']];
                }
            }
        }

        // dl.php, rtr.php and the two landing-page recorders.
        self::assertGreaterThanOrEqual(4, count($calls), 'the scan finds the click filter\'s callers');
        foreach ($calls as [$path, $line, $count, $name]) {
            self::assertSame('verdict', $name, "$path:$line calls FILTER::startFilter(), which FILTER::verdict() replaced");
            self::assertSame(3, $count, "$path:$line calls FILTER::verdict() with $count arguments. It takes"
                . ' ($db, $ip_id, $user_id) and reads the address the click arrived from itself; an'
                . ' address handed in would land where the user id goes.');
        }
    }

    public function testNoClickPathFileLooksAClickUpByAddressInItsOwnSql(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!str_starts_with($path, 'tracking202/')) {
                continue;
            }
            foreach (token_get_all($source) as $t) {
                if (
                    is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match(self::ADDRESS_MATCH, $t[1]) === 1
                ) {
                    $found[] = $path . ':' . $t[2];
                }
            }
        }

        self::assertSame([], $found, "A click is looked up by address in hand-written SQL:\n  "
            . implode("\n  ", $found)
            . "\nUse LastClickFromAddress::find(\$conn, p202StoredVisitorIp(), \$userId, \$since, p202AddressMasked()).");
    }

    /**
     * The by-address fallback is told whether the address it looks up is
     * masked, by the rule that masked it (p202StoredVisitorIp() masks when
     * p202AddressMasked() is true): a masked address names a block, and is
     * answered only when one click matches it. A call that passed anything
     * else would let the latest neighbour in the block take the sale.
     */
    public function testEveryAddressLookupSaysWhetherTheAddressIsMasked(): void
    {
        $calls = 0;
        $wrong = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            foreach (CallArgs::calls($source, ['find']) as $call) {
                if ($call['operator'] !== '::' || !str_ends_with($call['receiver'], 'LastClickFromAddress')) {
                    continue;
                }
                $calls++;
                $masked = preg_replace('/\s+/', '', CallArgs::text($call['args'][4] ?? []));
                if (!in_array(count($call['args']), [5, 6], true) || $masked !== 'p202AddressMasked()') {
                    $wrong[] = $path . ':' . $call['line'] . ' passes ' . var_export($masked, true);
                }
            }
        }
        // off.php, rtr.php and the pixels' (p202SameIpFallbackClick()).
        self::assertGreaterThanOrEqual(3, $calls, 'the scan found the pixels\' and redirects\' lookups');
        self::assertSame([], $wrong, 'Pass p202AddressMasked() as LastClickFromAddress::find()\'s $masked.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function sqlShapes(): iterable
    {
        yield 'the old pixel lookup' => ["WHERE \t202_ips.ip_address='\" . \$mysql['ip_address'] . \"'", true];
        yield 'with spaces' => ['WHERE 202_ips.ip_address = ?', true];
        yield 'the IPv6 table' => ['WHERE 202_ips_v6.ip_address = ?', true];
        yield 'an alias' => ['WHERE i.ip_address = "x"', true];
        yield 'a join on the id' => ['LEFT JOIN 202_ips AS ips ON (c.ip_id = ips.ip_id)', false];
        yield 'a column read' => ['SELECT ips.ip_address FROM 202_ips AS ips', false];
    }

    /** @dataProvider sqlShapes */
    public function testTheSqlPatternSeesEveryLookupShape(string $sql, bool $expected): void
    {
        self::assertSame($expected, preg_match(self::ADDRESS_MATCH, $sql) === 1);
    }

    /** @return iterable<string, array{string, int}> source, sites expected */
    public static function shapes(): iterable
    {
        yield 'a repository store' => ['<?php $id = $repo->findOrCreateIp($ip);', 1];
        yield 'a store through the factory' => [
            '<?php $id = \\Prosper202\\Repository\\LookupRepositoryFactory::location($db)->findOrCreateIp($ip);',
            1,
        ];
        yield 'a conversion row' => ['<?php p202RecordConversion($db, ["click_id" => 1, "ip" => $ip]);', 1];
        yield 'a legacy conversion row' => ['<?php p202RecordLegacyConversion($db, 1, 2, ["ip" => $ip]);', 1];
        yield 'a conversion row joined to more fields' => [
            '<?php p202RecordLegacyConversion($db, 1, 2, ["ip" => $ip] + $more);',
            1,
        ];
        yield 'a conversion row whose ip cannot be read' => ['<?php p202RecordConversion($db, $fields);', 1];
        yield 'a union whose left side is not the literal' => [
            '<?php p202RecordConversion($db, $fields + ["ip" => p202StoredVisitorIp()]);',
            1,
        ];
        yield 'the definition is not a call' => ['<?php class R { public function findOrCreateIp($a): int {} }', 0];
        yield 'a last-click lookup' => [
            '<?php $r = \\Prosper202\\Click\\LastClickFromAddress::find($conn, $_SERVER["REMOTE_ADDR"], 1, 0);',
            1,
        ];
        yield 'a lookup of a refusal by address' => [
            '<?php $r = \\Prosper202\\Identity\\ConsentRefusal::standsAtAddress($conn, $_SERVER["REMOTE_ADDR"], 1, 0);',
            1,
        ];
        yield 'another class\'s find is not one' => ['<?php $r = Other::find($conn, $ip, 1, 0);', 0];
    }

    /** @dataProvider shapes */
    public function testEveryShapeOfAStoreIsRead(string $source, int $expected): void
    {
        $sites = self::sitesIn('x.php', $source);
        self::assertCount($expected, $sites);
        foreach ($sites as $site) {
            self::assertNotSame(self::STORED, $site[3]);
        }
    }

    /** @return list<array{string, int, string, string}> [file, line, what, value text] */
    private static function sites(): array
    {
        $sites = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            array_push($sites, ...self::sitesIn($path, $source));
        }

        return $sites;
    }

    /** @return list<array{string, int, string, string}> */
    private static function sitesIn(string $path, string $source): array
    {
        $sites = [];
        foreach (CallArgs::calls($source, ['findOrCreateIp']) as $call) {
            $last = $call['args'] === [] ? [] : $call['args'][count($call['args']) - 1];
            $sites[] = [$path, $call['line'], $call['name'] . '()', CallArgs::text($last)];
        }
        foreach (CallArgs::calls($source, ['find']) as $call) {
            if ($call['operator'] === '::' && str_ends_with($call['receiver'], 'LastClickFromAddress')) {
                $address = CallArgs::text($call['args'][1] ?? []);
                $sites[] = [$path, $call['line'], 'LastClickFromAddress::find()', $address];
            }
        }
        foreach (CallArgs::calls($source, ['standsAtAddress']) as $call) {
            $sites[] = [$path, $call['line'], $call['name'] . '()', CallArgs::text($call['args'][1] ?? [])];
        }
        foreach (CallArgs::calls($source, ['p202RecordConversion', 'p202RecordLegacyConversion']) as $call) {
            // The row's fields are an inline array, alone or as the left
            // operand of a union (`[...] + p202ExtractReversal($_GET)`; the
            // left operand's keys win). A call whose 'ip' this cannot read is
            // reported as storing nothing readable, not skipped: an address
            // in a variable array, or a union whose left side is not the
            // literal, would go unread.
            $ip = null;
            foreach ($call['args'] as $arg) {
                $entries = CallArgs::leadingArray($arg);
                if ($entries !== null && array_key_exists('ip', $entries)) {
                    $ip = CallArgs::text($entries['ip']);
                }
            }
            $sites[] = [$path, $call['line'], $call['name'] . '() ip', $ip ?? ''];
        }

        return $sites;
    }
}
