<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\DiagnosticsController;
use PHPUnit\Framework\TestCase;
use Tests\Report\ScratchReportDatabase;

/**
 * GET /system/diagnostics on a real database: every part is read, a part that
 * cannot be is named, and nothing planted as a secret or a visitor's comes out.
 *
 * @group integration
 */
final class DiagnosticsIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 6391;

    /** In the rows below, and never in the file. */
    private const array PLANTED = [
        's3cr3t-api-key', 'ann.visitor@example.com', '203.0.113.77', '3405803853', 'sold-the-farm', 'acme_hosting',
    ];

    private string $log = '';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/version.php';
        require_once dirname(__DIR__, 3) . '/202-config/mysql-error-args.php'; // as api/v3/index.php does
        if (self::connectScratch()) {
            self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
            self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
            self::user(self::USER);
            self::row('202_users_pref', [
                'user_id' => self::USER,
                'user_tracking_domain' => 'go.example.com',
                'user_slack_incoming_webhook' => 'https://hooks.example.com/s3cr3t-api-key',
            ]);
        }
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::q('DELETE FROM 202_mysql_errors');
        self::q('DELETE FROM 202_version');
        self::q("INSERT INTO 202_version SET version = '" . $db->real_escape_string(PROSPER202_VERSION) . "'");
        $this->log = (string) ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'p202-diagnostics'));
    }

    protected function tearDown(): void
    {
        if ($this->log !== '' || ini_get('error_log') !== '') {
            @unlink((string) ini_get('error_log'));
            ini_set('error_log', $this->log);
        }
        if (self::$db !== null) {
            self::q('DELETE FROM 202_mysql_errors');
        }
    }

    private static function error(int $at, string $text, string $sql): void
    {
        self::row('202_mysql_errors', [
            'mysql_error_text' => $text, 'mysql_error_sql' => $sql, 'mysql_error_time' => $at,
            'user_id' => self::USER, 'ip_id' => 1, 'site_id' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private static function bundle(): array
    {
        return (new DiagnosticsController(self::requireScratch(), self::USER))
            ->bundle('127.0.0.1', ['HTTP_HOST' => 'track.example.com', 'SERVER_SOFTWARE' => 'nginx/1.27',
                'REMOTE_ADDR' => '203.0.113.77', 'HTTP_USER_AGENT' => 'sold-the-farm'])['data'];
    }

    public function testEveryPartIsReadAndSaysWhatSupportAsks(): void
    {
        $data = self::bundle();

        self::assertSame([], $data['could_not_read'], (string) file_get_contents((string) ini_get('error_log')));
        self::assertSame(PROSPER202_VERSION, $data['prosper202']['version']);
        self::assertSame(PROSPER202_VERSION, $data['database_schema']['version']);
        self::assertFalse($data['database_schema']['upgrade_needed']);
        self::assertSame([], $data['database_schema']['missing_tables'], 'the installer made every table');
        self::assertSame(PHP_VERSION, $data['php']['version']);
        self::assertArrayHasKey('mysqli', $data['php']['extensions']);
        self::assertSame('nginx/1.27', $data['server']['web_server']);
        self::assertContains('PHP extensions', array_column($data['requirements'], 'check'));
        self::assertSame('go.example.com', $data['address']['tracking_domain']);
        self::assertStringStartsWith('http://track.example.com/', $data['address']['opened_at']);
        self::assertSame(
            ['last_run_at', 'last_run_seconds_ago', 'jobs', 'traffic_source_postbacks_overdue'],
            array_keys($data['cron'])
        );
        self::assertLessThan(5, abs($data['database']['clock_ahead_seconds']));
        self::assertNotSame([], $data['database']['largest_tables']);
        self::assertArrayHasKey('age_days', $data['geoip']);
        self::assertSame([], $data['database_errors']);
    }

    public function testATableThatIsNotThereIsNamed(): void
    {
        self::q('RENAME TABLE 202_text_ads TO 202_text_ads_moved');
        try {
            $data = self::bundle();
        } finally {
            self::q('RENAME TABLE 202_text_ads_moved TO 202_text_ads');
        }

        self::assertSame(['202_text_ads'], $data['database_schema']['missing_tables']);
    }

    public function testNothingPlantedComesOut(): void
    {
        $now = time();
        self::error(
            $now - 50,
            "Duplicate entry 'ann.visitor@example.com' for key 'uk_name'",
            "INSERT INTO 202_keywords SET keyword='sold-the-farm', ip=3405803853"
        );
        self::error(
            $now - 40,
            "Table 'acme_hosting.202_clicks' doesn't exist",
            "SELECT * FROM 202_clicks WHERE k = \"s3cr3t-api-key\""
        );
        self::error($now - 30, "Data too long for column 'ip' at row 1", "SELECT '203.0.113.77");
        $data = self::bundle();

        self::assertSame([
            ["Data too long for column 'ip' at row 1", 'SELECT ?'],
            ["Table '202_clicks' doesn't exist", 'SELECT * FROM 202_clicks WHERE k = ?'],
            ["Duplicate entry ? for key 'uk_name'", 'INSERT INTO 202_keywords SET keyword=?, ip=?'],
        ], array_map(static fn (array $e): array => [$e['message'], $e['statement']], $data['database_errors']));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $now - 30), $data['database_errors'][0]['at']);

        $file = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $kept = [
            ...self::PLANTED,
            dirname(__DIR__, 3),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
        ];
        foreach (array_filter($kept) as $secret) {
            self::assertStringNotContainsString($secret, $file);
        }
    }

    public function testAPartThatCannotBeReadIsNamedAndTheRestIsAnswered(): void
    {
        self::q('RENAME TABLE 202_cronjobs TO 202_cronjobs_moved');
        try {
            $data = self::bundle();
        } finally {
            self::q('RENAME TABLE 202_cronjobs_moved TO 202_cronjobs');
        }

        self::assertSame(['cron'], $data['could_not_read']);
        self::assertNull($data['cron']);
        self::assertSame(PHP_VERSION, $data['php']['version']);
        self::assertStringContainsString(
            'Diagnostics: the part "cron" could not be read',
            (string) file_get_contents((string) ini_get('error_log'))
        );
    }
}
