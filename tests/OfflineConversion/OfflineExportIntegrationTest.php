<?php

declare(strict_types=1);

namespace Tests\OfflineConversion;

use Api\V3\Controllers\ClicksController;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\BotHold;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\Database\SchemaInstaller;
use Prosper202\OfflineConversion\Consent;
use Prosper202\OfflineConversion\ConversionNames;
use Prosper202\OfflineConversion\ExportOptions;
use Prosper202\OfflineConversion\FeedStore;
use Prosper202\OfflineConversion\Format;
use Prosper202\OfflineConversion\OfflineExport;
use Prosper202\OfflineConversion\OfflineFile;

/**
 * The offline conversion files over a real server: conversions recorded by
 * the ledger's own writer, each in a shape a file must send or leave out,
 * read back through the one read every surface uses (OfflineExport), and
 * the fetch URLs' keys.
 *
 * Skips unless P202_TEST_DB_HOST (and friends) name a scratch database.
 *
 * @group integration
 */
final class OfflineExportIntegrationTest extends TestCase
{
    private const USER = 1;
    private const OTHER = 2;

    private static ?\mysqli $db = null;
    private MysqlConversionRepository $repo;
    private int $now;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} public function getSummary($s,$e,$p,$u=1,$up=false,$n=false){ return ""; } }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $seeder = new DataSeeder($db);
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::$db) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        $tables = ['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_click_latest_visits', '202_aff_campaigns',
            '202_attribution_pending', '202_dataengine', '202_google', '202_offline_conversion_names',
            '202_offline_conversion_feeds', '202_notification_pending', '202_click_consent_refusals', '202_consent_records', '202_clicks_advance', '202_ips',
            '202_ips_v6', '202_clicks_filter_reason'];
        foreach ($tables as $t) {
            self::assertTrue(self::$db->query('TRUNCATE TABLE ' . $t), $t . ': ' . self::$db->error);
        }
        // 202_users is referenced by a foreign key, which TRUNCATE refuses.
        foreach (['202_user_role', '202_users_pref', '202_users'] as $t) {
            self::assertTrue(self::$db->query('DELETE FROM ' . $t . ' WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')'), $t . ': ' . self::$db->error);
        }
        $this->repo = new MysqlConversionRepository(new Connection(self::$db));
        $this->now = time();
        self::user(self::USER, 'America/New_York', 'EUR');
        self::user(self::OTHER, 'UTC', 'USD');
        $this->campaign(7);
        $this->campaign(8, 'accumulate');
        $this->campaign(9, 'replace', self::OTHER);
    }

    private static function fixture(string $sql): void
    {
        self::$db->query("SET SESSION sql_mode=''");
        try {
            if (self::$db->query($sql) !== true) {
                throw new \RuntimeException('fixture failed: ' . self::$db->error);
            }
        } finally {
            self::$db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        }
    }

    private static function user(int $id, string $zone, string $currency, int $role = 1): void
    {
        self::fixture("INSERT INTO 202_users SET user_id=$id, user_name='u$id', user_timezone='$zone', user_active=1, user_deleted=0");
        self::fixture("INSERT INTO 202_users_pref SET user_id=$id, user_account_currency='$currency'");
        self::fixture("INSERT INTO 202_user_role SET user_id=$id, role_id=$role");
    }

    private function campaign(int $id, string $mode = 'replace', int $user = self::USER): void
    {
        self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$id, user_id=$user, aff_network_id=1, aff_campaign_name='Camp $id',
            aff_campaign_url='http://x', aff_campaign_payout=10, aff_campaign_time=1, aff_campaign_foreign_payout=0, payout_mode='$mode'");
    }

    /** @param array<string, string> $ids 202_google's columns */
    private function click(int $id, int $campaign, array $ids, int $age = 2 * 86400, int $user = self::USER): void
    {
        $time = $this->now - $age;
        foreach (['202_clicks', '202_clicks_spy'] as $t) {
            self::fixture("INSERT INTO $t SET click_id=$id, user_id=$user, aff_campaign_id=$campaign, click_payout=0, click_cpc=0,"
                . " click_lead=0, click_time=$time");
        }
        $ids += ['gclid' => '', 'gbraid' => '', 'wbraid' => '', 'ttclid' => '', 'msclkid' => '', 'fbclid' => ''];
        $set = [];
        foreach ($ids as $column => $value) {
            $set[] = $column . " = '" . self::$db->real_escape_string($value) . "'";
        }
        self::fixture("INSERT INTO 202_google SET click_id=$id, utm_source_id=0, utm_medium_id=0, utm_campaign_id=0,"
            . ' utm_term_id=0, utm_content_id=0, ' . implode(', ', $set));
    }

    /** @param array<string, mixed> $data */
    private function record(int $clickId, MatchMethod $method, array $data = []): int
    {
        $r = $this->repo->record(self::USER, ['click_id' => $clickId] + $data + ['source' => 'postback'], $method);
        self::assertTrue((bool) $r['clickFound'], 'click ' . $clickId . ' is the account\'s');
        self::assertFalse((bool) $r['duplicate'], 'fixture rows are new');

        return (int) $r['convId'];
    }

    /** @return array{0: list<string>, 1: \Prosper202\OfflineConversion\ExportSummary} the file's lines and its summary */
    private function file(ExportOptions $options, int $user = self::USER, ?callable $mayBeEuropean = null): array
    {
        // Outside Europe unless the test is about who may be in it.
        $region = $mayBeEuropean ?? static fn (string $ip): bool => false;
        [$handle, $summary] = OfflineFile::write(new Connection(self::$db), $user, $options, $region);
        rewind($handle);
        $text = (string) stream_get_contents($handle);
        fclose($handle);
        self::assertStringEndsWith("\r\n", $text);

        return [explode("\r\n", substr($text, 0, -2)), $summary];
    }

    private function names(): void
    {
        (new ConversionNames(new Connection(self::$db)))->save(self::USER, [
            ConversionNames::GOOGLE => [0 => 'Sale', 8 => 'Accumulated, "8"'],
            ConversionNames::MICROSOFT => [8 => 'MS Sale'],
        ], $this->now);
    }

    /**
     * A line names the currency its conversion recorded, whatever the
     * account counts in now, and a conversion with none recorded is left
     * out, never sent under the account's.
     */
    public function testALineNamesTheCurrencyItsConversionRecorded(): void
    {
        $this->click(100, 7, ['gclid' => 'EAIaIQ_100']);
        $this->click(101, 7, ['gclid' => 'EAIaIQ_101']);
        $this->click(102, 7, ['gclid' => 'EAIaIQ_102']);
        $this->names();
        $before = $this->record(100, MatchMethod::CLICK_ID, ['payout' => '12.50', 'conv_time' => $this->now - 86400]);
        self::fixture("UPDATE 202_users_pref SET user_account_currency='GBP' WHERE user_id=" . self::USER);
        $after = $this->record(101, MatchMethod::CLICK_ID, ['payout' => '8', 'conv_time' => $this->now - 86399]);
        $unrecorded = $this->record(102, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $this->now - 86398]);
        self::fixture("UPDATE 202_conversion_logs SET currency='' WHERE conv_id=$unrecorded");

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now));

        $currencies = [];
        foreach (array_slice($lines, 1) as $line) {
            $cells = explode(',', $line);
            $currencies[$cells[7]] = $cells[6];
        }
        self::assertSame(['P202-' . $after => 'GBP', 'P202-' . $before => 'EUR'], $currencies);
        self::assertSame(1, $summary->leftOut['no_currency']);
        self::assertSame('GBP', $summary->currency, 'the summary states the account\'s currency now');
    }

    /**
     * A visitor who refused consent goes to no ad platform, the offline
     * file included, by the rule the destinations follow
     * (ConsentWithheld::refusedSql()): a conversion whose own request
     * refused, one on a visit that refused, one on a later visit of a
     * refused click that did not refuse, and one that replaced a refused
     * conversion are left out and counted under refused_consent, in every
     * format and in the file a fetch URL serves; a consenting one is a line.
     */
    public function testAVisitorWhoRefusedConsentIsInNoFile(): void
    {
        $msclkid = static fn (int $n): string => str_pad(dechex($n), 32, '0', STR_PAD_LEFT);
        foreach ([600, 601, 602, 604, 605] as $click) {
            $this->click($click, 8, ['gclid' => 'EAIaIQ_' . $click, 'msclkid' => $msclkid($click)]);
        }
        $this->click(603, 7, ['gclid' => 'EAIaIQ_603', 'msclkid' => $msclkid(603)]);
        $this->names();
        $at = $this->now - 86400;
        $request = $this->record(600, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-600',
            'conv_time' => $at, 'consent_withheld' => true]);
        $visit = $this->record(601, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-601',
            'conv_time' => $at]);
        $clickTime = (int) self::$db->query('SELECT click_time FROM 202_clicks WHERE click_id = 601')->fetch_row()[0];
        self::fixture("INSERT INTO 202_click_consent_refusals SET click_id = 601, refused_at = $clickTime");
        // 604 refused on its first visit; the conversion credits a later visit of the click that did not.
        $refusedAt = (int) self::$db->query('SELECT click_time FROM 202_clicks WHERE click_id = 604')->fetch_row()[0];
        self::fixture("INSERT INTO 202_click_consent_refusals SET click_id = 604, refused_at = $refusedAt");
        self::fixture('INSERT INTO 202_clicks SET click_id=604, user_id=' . self::USER . ', aff_campaign_id=8,'
            . ' click_payout=0, click_cpc=0, click_lead=0, click_time=' . ($refusedAt + 100));
        $laterVisit = $this->record(604, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-604',
            'conv_time' => $at, 'click_time' => $refusedAt + 100]);
        $credited = self::$db->query("SELECT click_time FROM 202_conversion_logs WHERE conv_id = $laterVisit")
            ->fetch_row();
        self::assertSame([(string) ($refusedAt + 100)], $credited, 'the conversion credits the later visit');
        $given = $this->record(602, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-602',
            'conv_time' => $at]);
        $this->record(603, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-603a', 'conv_time' => $at,
            'consent_withheld' => true]);
        $replacing = $this->record(603, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'C-603b',
            'conv_time' => $at + 1]);
        // 605: a consenting sale, then one whose own request refuses, then a later one naming no
        // p202_consent. The refusing request refuses the click: none of the three is in a file.
        $byClick = [];
        foreach (['C-605a' => [], 'C-605b' => ['consent_withheld' => true], 'C-605c' => []] as $tx => $more) {
            $byClick[] = $this->record(605, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => $tx,
                'conv_time' => $at + count($byClick)] + $more);
        }
        $stored = self::$db->query('SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = 605')->fetch_row();
        self::assertSame(['1'], $stored, 'the refusing request refused its click');
        // Each click by its ids: a line names its gclid, or its msclkid in a Microsoft file.
        $refused = [600 => $request, 601 => $visit, 603 => $replacing, 604 => $laterVisit, 605 => $byClick[0]];
        $named = static fn (string $text, int $click): bool
            => str_contains($text, 'EAIaIQ_' . $click) || str_contains(strtolower($text), $msclkid($click));

        $check = static function (array $lines, $summary, string $what) use ($refused, $named): void {
            $text = implode("\n", $lines);
            self::assertTrue($named($text, 602), "$what: the positive control, a consenting conversion, is a line");
            foreach ($refused as $click => $convId) {
                self::assertFalse($named($text, $click), "$what: conversion $convId is not in the file");
            }
            $refusedCount = $summary->leftOut['refused_consent'];
            self::assertSame(7, $refusedCount, "$what: each is counted as refused, 605's three too");
            $counted = $summary->rows + array_sum($summary->leftOut);
            self::assertSame($summary->conversions, $counted, "$what: the counts add up");
        };
        foreach (Format::cases() as $format) {
            // Microsoft names campaign 8 only: 603's replacement is refused before it is unnamed.
            [$lines, $summary] = $this->file(new ExportOptions($format, 30, $this->now));
            $check($lines, $summary, $format->value);
        }
        $store = new FeedStore(new Connection(self::$db));
        [$settings] = FeedStore::settings(['format' => 'google', 'days' => '30', 'conversion_name' => '',
            'ad_user_data' => '', 'ad_personalization' => '']);
        self::assertNotNull($settings);
        [, $key] = $store->create(self::USER, $settings, $this->now);
        $feed = $store->findByKey($key);
        self::assertNotNull($feed);
        [$lines, $summary] = $this->file($feed->options($this->now));
        $check($lines, $summary, 'a fetch URL\'s file');
        self::assertNotSame(0, $given);
    }

    /**
     * A refusal that cannot be read (its table missing, as before the 1.9.80
     * upgrade) makes no file at all, rather than one that could hold a
     * visitor who refused (CLAUDE.md #11).
     */
    public function testAGoogleFileHoldsAPossiblyEuropeanVisitorOnlyOnTheirRecordedYes(): void
    {
        // 100 no record, 101 a yes, 102 a yes and a withdrawal, 103 another account's yes, 104 an IPv6 visitor's yes,
        // 105 outside Europe, 106 no address stored.
        // Google Consent Mode: 107 ad_storage alone, 108 ad_user_data too, 109 that taken back.
        foreach (range(100, 109) as $id) {
            $this->click($id, 7, ['gclid' => 'EAIaIQ_' . $id, 'msclkid' => str_pad((string) $id, 32, '0')]);
            $this->record($id, MatchMethod::CLICK_ID, ['payout' => (string) $id, 'conv_time' => $this->now - 86400 + $id]);
        }
        self::fixture("INSERT INTO 202_ips_v6 SET ip_id = 3, ip_address = INET6_ATON('2001:db8::7')");
        self::fixture("INSERT INTO 202_ips (ip_id, ip_address) VALUES (1, '198.51.100.7'), (2, '203.0.113.5'), (4, '3')");
        self::fixture('INSERT INTO 202_clicks_advance (click_id, ip_id) VALUES (100, 1), (101, 1), (102, 1), (103, 1), (104, 4), (105, 2), (107, 1), (108, 1), (109, 1)');
        self::fixture("INSERT INTO 202_consent_records (user_id, click_id, landing_page_id, choice, source, created_at) VALUES
            (1, 101, 1, 'granted', 'page', 1), (1, 102, 1, 'granted', 'page', 1), (1, 102, 1, 'withdrawn', 'page', 2),
            (2, 103, 1, 'granted', 'page', 1), (1, 104, 1, 'granted', 'page', 1), (1, 107, 1, 'granted', 'consent_mode', 1),
            (1, 108, 1, 'granted', 'consent_mode_ads', 1),
            (1, 109, 1, 'granted', 'consent_mode_ads', 1), (1, 109, 1, 'granted', 'consent_mode', 2)");
        $this->names();
        $asked = [];
        $region = static function (string $ip) use (&$asked): bool {
            $asked[$ip] = true;

            return $ip !== '203.0.113.5';
        };
        $consent = function (Format $format, ?Consent $userData, ?Consent $personalization) use ($region): array {
            [$lines, $summary] = $this->file(new ExportOptions($format, 30, $this->now, null, null, null, $userData, $personalization), self::USER, $region);
            $cells = [];
            foreach ($lines as $line) {
                $line = explode(',', $line);
                if (str_starts_with($line[0], 'EAIaIQ_')) {
                    $cells[(int) substr($line[0], 7)] = implode('/', array_slice($line, -2));
                }
            }
            ksort($cells);

            return [$cells, $summary->leftOut['no_recorded_yes']];
        };
        foreach ([Format::GOOGLE, Format::GOOGLE_UPLOADS] as $format) {
            self::assertSame([[101 => 'Granted/', 104 => 'Granted/', 105 => 'Granted/Granted', 108 => 'Granted/'], 6], $consent($format, Consent::GRANTED, Consent::GRANTED), $format->value);
            self::assertSame([[101 => 'Granted/', 104 => 'Granted/', 105 => '/', 108 => 'Granted/'], 6], $consent($format, null, null), $format->value);
            self::assertSame([[101 => 'Granted/Denied', 104 => 'Granted/Denied', 105 => '/Denied', 108 => 'Granted/Denied'], 6], $consent($format, null, Consent::DENIED), $format->value);
            self::assertSame([[105 => 'Denied/'], 9], $consent($format, Consent::DENIED, null), $format->value);
        }
        self::assertEqualsCanonicalizing(['198.51.100.7', '203.0.113.5', '2001:db8::7', ''], array_map('strval', array_keys($asked)));

        $asked = [];
        [$lines, $summary] = $this->file(new ExportOptions(Format::MICROSOFT, 30, $this->now, null, 'Sale'), self::USER, $region);
        self::assertSame([10, 0], [$summary->rows, $summary->leftOut['no_recorded_yes']], 'Microsoft\'s file has no consent column and no such rule');
        self::assertSame([], $asked);
    }

    public function testAnExportThatCannotReadTheRefusalsMakesNoFile(): void
    {
        $this->click(610, 8, ['gclid' => 'EAIaIQ_610']);
        $this->names();
        $this->record(610, MatchMethod::CLICK_ID, ['payout' => '10', 'conv_time' => $this->now - 86400]);
        self::fixture('RENAME TABLE 202_click_consent_refusals TO 202_click_consent_refusals_away');
        $thrown = null;
        try {
            $options = new ExportOptions(Format::GOOGLE, 30, $this->now);
            (new OfflineExport(new Connection(self::$db)))->write(self::USER, $options, null);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            self::fixture('RENAME TABLE 202_click_consent_refusals_away TO 202_click_consent_refusals');
        }
        self::assertNotNull($thrown, 'the export fails');
        $what = 'naming what it could not read';
        self::assertStringContainsString('202_click_consent_refusals', $thrown->getMessage(), $what);
    }

    /** Every shape a conversion takes, and each line the files send or the reason they leave it out. */
    public function testEachFileSendsTheConversionsThatNamedAnAdClickAndCountsTheRest(): void
    {
        $t = fn (int $daysAgo, int $s = 0): int => $this->now - $daysAgo * 86400 + $s;
        $this->click(100, 7, ['gclid' => 'EAIaIQ_100']);
        $this->click(101, 7, ['gbraid' => '0AAAA_101']);
        $this->click(102, 7, ['wbraid' => 'CkIK_102']);
        $this->click(103, 7, ['gclid' => 'EAIaIQ_103']);
        $this->click(104, 7, []);
        $this->click(105, 8, ['gclid' => 'EAIaIQ_105', 'gbraid' => '0AAAA_105', 'msclkid' => '0123456789abcdef0123456789abcdef']);
        $this->click(106, 7, ['gclid' => 'EAIaIQ_106']);
        $this->click(107, 7, ['gclid' => 'EAIaIQ_107']);
        $this->click(108, 7, ['gclid' => 'EAIaIQ_108']);
        $this->click(109, 9, ['gclid' => 'EAIaIQ_other'], 2 * 86400, self::OTHER);
        $this->click(110, 7, ['gclid' => 'a b']);
        $this->click(111, 7, ['gclid' => 'EAIaIQ_111'], 100 * 86400);
        $this->click(112, 7, ['gclid' => 'EAIaIQ_112'], 3600);
        $this->click(113, 7, ['gclid' => 'EAIaIQ_113']);

        $sale = $this->record(100, MatchMethod::CLICK_ID, ['payout' => '12.50', 'conv_time' => $t(1)]);
        $braid = $this->record(101, MatchMethod::COOKIE, ['payout' => '3', 'conv_time' => $t(1, 1)]);
        $this->record(102, MatchMethod::VISITOR_ID, ['payout' => '3', 'conv_time' => $t(1, 2)]);
        $this->record(103, MatchMethod::SAME_IP, ['payout' => '3', 'conv_time' => $t(1, 3)]);
        $this->record(104, MatchMethod::CLICK_ID, ['payout' => '3', 'conv_time' => $t(1, 4)]);
        $netted = $this->record(105, MatchMethod::CLICK_ID, ['payout' => '10', 'transaction_id' => 'A', 'conv_time' => $t(1, 5)]);
        $this->record(105, MatchMethod::CLICK_ID, ['payout' => '-4', 'transaction_id' => 'A', 'conv_time' => $t(1, 6)]);
        $this->record(106, MatchMethod::CLICK_ID, ['payout' => '5', 'transaction_id' => 'B', 'conv_time' => $t(1, 7)]);
        $this->record(106, MatchMethod::CLICK_ID, ['transaction_id' => 'B', 'reversal' => true, 'conv_time' => $t(1, 8)]);
        $this->record(107, MatchMethod::CLICK_ID, ['payout' => '5', 'transaction_id' => 'C1', 'conv_time' => $t(1, 9)]);
        $latest = $this->record(107, MatchMethod::CLICK_ID, ['payout' => '7', 'transaction_id' => 'C2', 'conv_time' => $t(1, 10)]);
        $gone = $this->record(108, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $t(1, 11)]);
        $this->repo->softDelete($gone, self::USER);
        // A row written before the ledger checked the click's owner: this
        // account's conversion naming the other account's click.
        self::fixture('INSERT INTO 202_conversion_logs SET click_id=109, campaign_id=7, click_payout=5, user_id=' . self::USER
            . ', click_time=' . $t(2) . ', conv_time=' . $t(1, 12) . ", time_difference='', ip='', pixel_type=0, user_agent='',"
            . " deleted=0, source='api', payable=1, dedupe_key='forged', match_method='click_id'");
        $this->record(110, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $t(1, 13)]);
        $this->record(111, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $t(1, 14)]);
        $this->record(112, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $this->now - 60]);
        $unnamed = $this->record(113, MatchMethod::CLICK_ID, ['payout' => '0', 'conv_time' => $t(1, 15)]);
        $this->names();

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now, null, null, null, Consent::GRANTED));
        $zone = new \DateTimeZone('America/New_York');
        $time = static fn (int $ts): string => (new \DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('Y-m-d\TH:i:sP');
        self::assertSame([
            'Google Click ID,GBRAID,WBRAID,Conversion Name,Conversion Time,Conversion Value,Conversion Currency,Order ID,Ad User Data,Ad Personalization',
            'EAIaIQ_113,,,Sale,' . $time($t(1, 15)) . ',0,EUR,P202-' . $unnamed . ',Granted,',
            'EAIaIQ_107,,,Sale,' . $time($t(1, 10)) . ',7,EUR,P202-' . $latest . ',Granted,',
            'EAIaIQ_105,0AAAA_105,,"Accumulated, ""8""",' . $time($t(1, 5)) . ',6,EUR,P202-' . $netted . ',Granted,',
            ',0AAAA_101,,Sale,' . $time($t(1, 1)) . ',3,EUR,P202-' . $braid . ',Granted,',
            'EAIaIQ_100,,,Sale,' . $time($t(1)) . ',12.5,EUR,P202-' . $sale . ',Granted,',
        ], $lines);
        self::assertSame(15, $summary->conversions, 'every conversion but the two reversals');
        self::assertSame(5, $summary->rows);
        self::assertSame([
            'not_counted' => 3, 'refused_consent' => 0,
            'visitor_id' => 1, 'visitor_cookie' => 0, 'same_ip' => 1, 'match_unknown' => 0, 'no_click_id' => 1,
            'gbraid_wbraid_only' => 0, 'malformed_click_id' => 1, 'click_too_old' => 1, 'before_click' => 0,
            'not_accounts_click' => 1, 'bot_click' => 0, 'click_too_recent' => 1, 'negative_value' => 0, 'no_currency' => 0,
            'no_conversion_name' => 0, 'no_recorded_yes' => 0, 'over_row_limit' => 0,
        ], $summary->leftOut);
        self::assertSame(['EUR', 'America/New_York'], [$summary->currency, $summary->zone]);

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE_UPLOADS, 30, $this->now));
        self::assertSame('Parameters:TimeZone=America/New_York,,,,,,,', $lines[0]);
        self::assertSame(['EAIaIQ_113', 'EAIaIQ_107', 'EAIaIQ_105', 'EAIaIQ_100'], array_map(
            static fn (string $line): string => explode(',', $line)[0],
            array_slice($lines, 2)
        ));
        self::assertSame(1, $summary->leftOut['gbraid_wbraid_only'], 'click 101 has a gbraid and no gclid');
        self::assertSame(1, $summary->leftOut['no_click_id'], 'click 104 has none');

        [$lines, $summary] = $this->file(new ExportOptions(Format::MICROSOFT, 30, $this->now));
        $utc = gmdate('Y-m-d\TH:i:s', $t(1, 5)) . '+0000';
        self::assertSame([
            'Parameters:TimeZone=+0000,,,,,,',
            'Conversion Name,Conversion Time,Conversion Value,Conversion Currency,Microsoft Click ID,Hashed Email Address,Hashed Phone Number',
            'MS Sale,' . $utc . ',6,EUR,0123456789abcdef0123456789abcdef,,',
        ], $lines);
        self::assertSame(1, $summary->rows);
        self::assertSame(0, $summary->leftOut['no_conversion_name'], 'only click 105 has an msclkid, and its campaign is named');

        // With the account's Google name gone, the campaigns without their own are left out.
        (new ConversionNames(new Connection(self::$db)))->save(self::USER, [ConversionNames::GOOGLE => [0 => '']], $this->now);
        [, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now));
        self::assertSame([1, 4], [$summary->rows, $summary->leftOut['no_conversion_name']]);
    }

    /**
     * A conversion on a click with a bot or fraud verdict is in no file
     * unless something authenticated confirmed it (BotHold); a click
     * filtered for another reason is no bot, and one filtered for a reason
     * nothing recorded may be.
     */
    public function testABotsConversionIsInAFileOnlyWhenItWasConfirmed(): void
    {
        $this->names();
        $filter = static function (int $click, int $bot, ?string $reason): void {
            self::fixture("UPDATE 202_clicks SET click_filtered = 1, click_bot = $bot WHERE click_id = $click");
            if ($reason !== null) {
                self::fixture("INSERT INTO 202_clicks_filter_reason SET click_id = $click, filter_reason = '$reason', entry_id = 0");
            }
        };
        $cases = [
            // click => [bot, reason, what proved the sale, sent]
            300 => [1, null, ConfirmedBy::NOTHING, false],
            301 => [0, 'crawler_range', ConfirmedBy::NOTHING, false],
            302 => [0, 'fraud_score', ConfirmedBy::NOTHING, false],
            303 => [0, null, ConfirmedBy::NOTHING, false],
            304 => [1, null, ConfirmedBy::NOT_RECORDED, false],
            305 => [0, 'not_recorded', ConfirmedBy::NOTHING, false],
            306 => [0, 'repeat_visit', ConfirmedBy::NOTHING, true],
            307 => [0, 'filter_list', ConfirmedBy::NOT_RECORDED, true],
            308 => [1, null, ConfirmedBy::TOKEN, true],
            309 => [0, 'fraud_score', ConfirmedBy::OPERATOR, true],
        ];
        $sent = $held = [];
        foreach ($cases as $click => [$bot, $reason, $by, $goes]) {
            $this->click($click, 7, ['gclid' => 'EAIaIQ_' . $click]);
            $filter($click, $bot, $reason);
            $conv = $this->record($click, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $this->now - 86400 + $click, 'confirmed_by' => $by]);
            $goes ? $sent[] = 'EAIaIQ_' . $click : $held[$click] = $conv;
        }
        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now));
        $ids = array_map(static fn (string $line): string => explode(',', $line)[0], array_slice($lines, 1));
        sort($ids);
        self::assertSame($sent, $ids);
        self::assertSame(count($held), $summary->leftOut['bot_click']);

        // The destinations ask the same rule of one conversion.
        foreach ($cases as $click => [, , $by, $goes]) {
            self::assertSame($goes, BotHold::reasonFor(new Connection(self::$db), self::USER, $click, $by) === null, (string) $click);
        }
    }

    /**
     * A global postback whose SubID was not filled in finds its click by the
     * ad click id it sends back (MatchMethod::AD_CLICK_ID). The conversion
     * named that click, so each file sends it as it would one matched by
     * SubID; it is still left out when the click is another account's.
     */
    public function testAConversionFoundByItsAdClickIdIsSent(): void
    {
        $msclkid = '0123456789abcdef0123456789abc150';
        $this->click(150, 7, ['gclid' => 'EAIaIQ_150', 'msclkid' => $msclkid]);
        $this->click(151, 9, ['gclid' => 'EAIaIQ_151'], 2 * 86400, self::OTHER);
        $conv = $this->record(150, MatchMethod::AD_CLICK_ID, ['payout' => '9', 'conv_time' => $this->now - 86400]);
        self::fixture('INSERT INTO 202_conversion_logs SET click_id=151, campaign_id=7, click_payout=5,'
            . ' user_id=' . self::USER . ', click_time=' . ($this->now - 2 * 86400)
            . ', conv_time=' . ($this->now - 86400 + 1) . ", time_difference='',"
            . " ip='', pixel_type=0, user_agent='', deleted=0, source='postback', payable=1, dedupe_key='other',"
            . " match_method='ad_click_id'");
        $this->names();

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now));
        self::assertSame(2, $summary->conversions);
        self::assertSame(1, $summary->rows, implode("\n", $lines));
        self::assertStringStartsWith('EAIaIQ_150,,,Sale,', $lines[1]);
        self::assertStringContainsString(',9,EUR,P202-' . $conv . ',', $lines[1]);
        self::assertSame(1, $summary->leftOut['not_accounts_click'], 'click 151 is the other account\'s');

        [$lines, $summary] = $this->file(new ExportOptions(Format::MICROSOFT, 30, $this->now, null, 'Sale'));
        self::assertSame(1, $summary->rows, implode("\n", $lines));
        self::assertSame($msclkid, explode(',', $lines[2])[4]);
    }

    public function testTheWindowAndTheNameOptionsChooseTheLines(): void
    {
        $this->click(100, 7, ['gclid' => 'EAIaIQ_100'], 20 * 86400);
        $this->click(101, 8, ['gclid' => 'EAIaIQ_101'], 3 * 86400);
        $this->record(100, MatchMethod::CLICK_ID, ['payout' => '1', 'conv_time' => $this->now - 15 * 86400]);
        $this->record(101, MatchMethod::CLICK_ID, ['payout' => '2', 'conv_time' => $this->now - 2 * 86400]);
        $this->names();

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 7, $this->now));
        self::assertSame([1, 1], [$summary->conversions, $summary->rows], 'the window is the last 7 days of conversion times');
        self::assertStringStartsWith('EAIaIQ_101,', $lines[1]);

        [, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now, 7));
        self::assertSame([1, 1], [$summary->conversions, $summary->rows], 'only campaign 7');

        [$lines] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now, null, 'Everything'));
        self::assertSame(['Everything', 'Everything'], array_map(static fn (string $l): string => explode(',', $l)[3], array_slice($lines, 1)));

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now, null, null, 'Sale'));
        self::assertSame([1, 1], [$summary->conversions, $summary->rows], 'a URL for one conversion action holds only that action\'s');
        self::assertStringStartsWith('EAIaIQ_100,', $lines[1]);

        [, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now), self::OTHER);
        self::assertSame(0, $summary->conversions, 'another account reads none of them');
    }

    /**
     * 202_google's key is (click_id, gclid), so a click can have two rows,
     * and the one read first can have no gclid. The conversion is one line,
     * with each id any row has: the gclid for Google, the msclkid for
     * Microsoft, as GET /clicks names them.
     */
    public function testAClickWithTwoGoogleRowsIsSentOnceWithEachId(): void
    {
        $this->click(130, 7, ['gclid' => 'EAIaIQ_130']);
        self::fixture("INSERT INTO 202_google SET click_id = 130, gclid = '',"
            . " msclkid = '0123456789abcdef0123456789abc130', utm_source_id = 0, utm_medium_id = 0,"
            . ' utm_campaign_id = 0, utm_term_id = 0, utm_content_id = 0');
        $this->record(130, MatchMethod::CLICK_ID, ['payout' => '5', 'conv_time' => $this->now - 86400]);

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now, null, 'Sale'));
        self::assertSame([1, 1], [$summary->conversions, $summary->rows], 'one conversion, one line');
        self::assertStringStartsWith('EAIaIQ_130,,,Sale,', $lines[1]);

        [$lines, $summary] = $this->file(new ExportOptions(Format::MICROSOFT, 30, $this->now, null, 'Sale'));
        self::assertSame([1, 1], [$summary->conversions, $summary->rows]);
        self::assertSame('0123456789abcdef0123456789abc130', explode(',', $lines[2])[4]);

        $api = (new ClicksController(self::$db, self::USER))->get(130)['data'];
        self::assertSame(['EAIaIQ_130', '0123456789abcdef0123456789abc130'], [$api['gclid'], $api['msclkid']]);
    }

    /**
     * Two sales on one click in one second, recorded by the ledger's writer,
     * and one a second later: Google and Microsoft keep one conversion per
     * click and second, so the server reads the one recorded first first and
     * each file sends the other at the next free second, at the same second
     * on every fetch and after the first is deleted.
     */
    public function testTwoConversionsOnOneClickInOneSecondAreTwoSeconds(): void
    {
        $msclkid = '0123456789abcdef0123456789abc140';
        $this->click(140, 8, ['gclid' => 'EAIaIQ_140', 'msclkid' => $msclkid]);
        $t = $this->now - 86400;
        $sale = static fn (string $payout, int $time): array => [
            'payout' => $payout, 'transaction_id' => 'T' . $payout, 'conv_time' => $time,
        ];
        $first = $this->record(140, MatchMethod::CLICK_ID, $sale('1', $t));
        $second = $this->record(140, MatchMethod::CLICK_ID, $sale('2', $t));
        $later = $this->record(140, MatchMethod::CLICK_ID, $sale('3', $t + 1));
        $this->names();
        $ms = static fn (int $ts, string $value): string
            => 'MS Sale,' . gmdate('Y-m-d\TH:i:s', $ts) . '+0000,' . $value . ',EUR,' . $msclkid . ',,';
        $zone = new \DateTimeZone('America/New_York');
        $name = '"Accumulated, ""8"""';
        $google = static fn (int $ts, string $value, int $convId): string => 'EAIaIQ_140,,,' . $name . ','
            . (new \DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('Y-m-d\TH:i:sP')
            . ',' . $value . ',EUR,P202-' . $convId . ',,';
        $microsoftFile = new ExportOptions(Format::MICROSOFT, 30, $this->now);
        $googleFile = new ExportOptions(Format::GOOGLE, 30, $this->now);

        [$lines, $summary] = $this->file($microsoftFile);
        self::assertSame([$ms($t + 1, '3'), $ms($t, '1'), $ms($t + 2, '2')], array_slice($lines, 2));
        self::assertSame(3, $summary->rows);
        self::assertSame($lines, $this->file($microsoftFile)[0]);
        [$lines] = $this->file($googleFile);
        self::assertSame(
            [$google($t + 1, '3', $later), $google($t, '1', $first), $google($t + 2, '2', $second)],
            array_slice($lines, 1)
        );
        self::assertSame($lines, $this->file($googleFile)[0]);

        $this->repo->softDelete($first, self::USER);
        self::assertSame(
            [$ms($t + 1, '3'), $ms($t + 2, '2')],
            array_slice($this->file($microsoftFile)[0], 2),
            'a deleted conversion still holds its second'
        );
        self::assertSame(
            [$google($t + 1, '3', $later), $google($t + 2, '2', $second)],
            array_slice($this->file($googleFile)[0], 1),
            'a deleted conversion still holds its second'
        );
    }

    /**
     * Whose click is asked only of the visits in the file's range: a click
     * re-clicked within it is the account's whatever its first visit, and
     * another account's re-clicked click is still another account's.
     */
    public function testAReClickIsReadByTheVisitInTheFilesRange(): void
    {
        $recent = $this->now - 2 * 86400;
        foreach ([[120, self::USER, 'EAIaIQ_120'], [121, self::OTHER, 'EAIaIQ_121']] as [$id, $user, $gclid]) {
            $this->click($id, 7, ['gclid' => $gclid], 120 * 86400, $user);
            self::fixture("INSERT INTO 202_clicks SET click_id=$id, user_id=$user, aff_campaign_id=7,"
                . " click_payout=0, click_cpc=0, click_lead=0, click_time=$recent");
            self::fixture("INSERT INTO 202_click_latest_visits SET click_id=$id, click_time=$recent");
        }
        $this->record(120, MatchMethod::CLICK_ID, ['payout' => '4', 'conv_time' => $this->now - 86400]);
        // A row written before writes checked the click's owner (CLAUDE.md #27).
        self::fixture('INSERT INTO 202_conversion_logs (click_id, campaign_id, click_payout, user_id, click_time,'
            . ' conv_time, time_difference, ip, pixel_type, user_agent, deleted, source, payable, dedupe_key,'
            . ' match_method) VALUES (121, 7, 4, ' . self::USER . ", $recent, " . ($this->now - 86400)
            . ", '', '', 0, '', 0, 'postback', 1, 'foreign:121', 'click_id')");
        $named = self::$db->query('SELECT click_time FROM 202_conversion_logs WHERE click_id = 120');
        self::assertInstanceOf(\mysqli_result::class, $named, self::$db->error);
        self::assertSame([(string) $recent], $named->fetch_row(), 'the conversion names the re-click\'s visit');
        $this->names();

        [$lines, $summary] = $this->file(new ExportOptions(Format::GOOGLE, 30, $this->now));
        self::assertSame(
            [2, 1, 1],
            [$summary->conversions, $summary->rows, $summary->leftOut['not_accounts_click']]
        );
        self::assertStringStartsWith('EAIaIQ_120,', $lines[1]);
    }

    /**
     * A window of any size is read and written a row at a time, and a
     * Microsoft file stops at 100,000 rows, leaving out the oldest.
     */
    public function testAMicrosoftFileStopsAtItsRowLimitHoldingOneRowAtATime(): void
    {
        $count = Format::MICROSOFT_ROW_LIMIT + 2;
        self::fixture('CREATE TEMPORARY TABLE p202_seq (n INT PRIMARY KEY)');
        self::fixture('INSERT INTO p202_seq (n) SELECT a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 + f.n * 100000 FROM '
            . implode(', ', array_map(
                static fn (string $alias): string => '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4'
                    . ' UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) ' . $alias,
                ['a', 'b', 'c', 'd', 'e', 'f']
            )) . ' WHERE a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 + f.n * 100000 < ' . $count);
        $clickTime = $this->now - 3 * 86400;
        self::fixture('INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, click_payout, click_cpc, click_lead, click_time)'
            . ' SELECT n + 1, ' . self::USER . ", 7, 0, 0, 1, $clickTime FROM p202_seq");
        self::fixture("INSERT INTO 202_google (click_id, gclid, msclkid, utm_source_id, utm_medium_id, utm_campaign_id, utm_term_id, utm_content_id)"
            . " SELECT n + 1, '', LPAD(HEX(n + 1), 32, '0'), 0, 0, 0, 0, 0 FROM p202_seq");
        self::fixture('INSERT INTO 202_conversion_logs (click_id, campaign_id, click_payout, user_id, click_time, conv_time,'
            . ' time_difference, ip, pixel_type, user_agent, deleted, source, payable, dedupe_key, match_method, currency)'
            . ' SELECT n + 1, 7, 1.5, ' . self::USER . ", $clickTime, " . ($this->now - 200000) . " + n, '', '', 0, '', 0, 'api', 1,"
            . " CONCAT('row:', n), 'click_id', 'EUR' FROM p202_seq");
        (new ConversionNames(new Connection(self::$db)))->save(self::USER, [ConversionNames::MICROSOFT => [0 => 'MS']], $this->now);

        $before = memory_get_usage();
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);
        $summary = (new OfflineExport(new Connection(self::$db)))->write(self::USER, new ExportOptions(Format::MICROSOFT, 30, $this->now), $sink);
        $peak = memory_get_peak_usage() - $before;
        self::assertSame([$count, Format::MICROSOFT_ROW_LIMIT, 2], [$summary->conversions, $summary->rows, $summary->leftOut['over_row_limit']]);
        rewind($sink);
        fgets($sink);
        fgets($sink);
        self::assertStringContainsString(',' . str_pad(strtoupper(dechex($count)), 32, '0', STR_PAD_LEFT) . ',', (string) fgets($sink), 'newest first');
        fclose($sink);
        // The file itself is in memory here (php://memory, about 9 MB); the
        // read beside it holds one row.
        self::assertLessThan(24 * 1024 * 1024, $peak);
    }

    public function testAFetchUrlOpensItsAccountsFileUntilItIsReplacedOrDeleted(): void
    {
        $store = new FeedStore(new Connection(self::$db));
        [$settings] = FeedStore::settings(['format' => 'google', 'days' => '7', 'conversion_name' => '', 'ad_user_data' => 'denied', 'ad_personalization' => '']);
        self::assertNotNull($settings);
        [$feed, $key] = $store->create(self::USER, $settings, $this->now);
        self::assertTrue(FeedStore::isKey($key));
        self::assertSame(self::USER, $store->findByKey($key)?->userId);
        self::assertSame(Consent::DENIED, $store->findByKey($key)?->adUserData);
        self::assertNull($store->findByKey(substr($key, 0, -1) . (str_ends_with($key, 'A') ? 'B' : 'A')));
        $stored = self::$db->query('SELECT key_hash FROM 202_offline_conversion_feeds')->fetch_row();
        self::assertSame(hash('sha256', $key, true), $stored[0] ?? null, 'only the hash is kept');

        self::assertNull($store->replaceKey(self::OTHER, $feed->feedId, $this->now), 'another account cannot replace it');
        self::assertFalse($store->delete(self::OTHER, $feed->feedId), 'or delete it');
        $newKey = $store->replaceKey(self::USER, $feed->feedId, $this->now + 1);
        self::assertIsString($newKey);
        self::assertNull($store->findByKey($key), 'the old URL stops answering');
        self::assertSame($feed->feedId, $store->findByKey($newKey)?->feedId);

        self::fixture('UPDATE 202_users SET user_active = 0 WHERE user_id = ' . self::USER);
        self::assertNull($store->findByKey($newKey), 'a deactivated account\'s URL opens nothing');
        self::fixture('UPDATE 202_users SET user_active = 1 WHERE user_id = ' . self::USER);
        self::fixture('UPDATE 202_user_role SET role_id = 5 WHERE user_id = ' . self::USER);
        self::assertNull($store->findByKey($newKey), 'nor one whose role no longer reads campaign data');
        self::fixture('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::USER);
        self::assertNotNull($store->findByKey($newKey));

        $store->recordFetch($feed->feedId, 12, $this->now + 5);
        self::assertSame([$this->now + 5, 12], [$store->list(self::USER)[0]->lastFetchedAt, $store->list(self::USER)[0]->lastFetchRows]);
        self::assertTrue($store->delete(self::USER, $feed->feedId));
        self::assertNull($store->findByKey($newKey));
        self::assertSame([], $store->list(self::USER));
    }

    public function testAnAccountHasAtMostTwentyFetchUrls(): void
    {
        $store = new FeedStore(new Connection(self::$db));
        [$settings] = FeedStore::settings(['format' => 'microsoft', 'days' => '3', 'conversion_name' => '', 'ad_user_data' => '', 'ad_personalization' => '']);
        self::assertNotNull($settings);
        for ($i = 0; $i < FeedStore::MAX_FEEDS; $i++) {
            $store->create(self::USER, $settings, $this->now);
        }
        $store->create(self::OTHER, $settings, $this->now);
        $this->expectException(\OverflowException::class);
        $store->create(self::USER, $settings, $this->now);
    }

    public function testASaveSetsAndClearsOnlyTheNamesItNames(): void
    {
        $names = new ConversionNames(new Connection(self::$db));
        $this->names();
        $names->save(self::USER, [ConversionNames::GOOGLE => [8 => '', 7 => 'Seven']], $this->now);
        self::assertSame([
            ConversionNames::GOOGLE => ['default' => 'Sale', 'campaigns' => [7 => 'Seven']],
            ConversionNames::MICROSOFT => ['default' => null, 'campaigns' => [8 => 'MS Sale']],
        ], $names->read(self::USER));
        self::assertSame([
            ConversionNames::GOOGLE => ['default' => null, 'campaigns' => []],
            ConversionNames::MICROSOFT => ['default' => null, 'campaigns' => []],
        ], $names->read(self::OTHER));
    }
}
