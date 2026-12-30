<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackAuth;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\Entry;
use Prosper202\InboundLog\InboundLog;

/**
 * Home's postback-token warning on a real server: shown while the account's
 * stored mode is off, with the readiness counts; nothing for token, signed,
 * no row (an account made from 1.9.80 on requires the token) or a mode that
 * cannot be read; and the warning without counts when only readiness fails.
 *
 * @group integration
 */
final class PostbackAuthHomeNoticeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const A = 990811;
    private const BASE = 'https://t.example/';

    private string $log = '';
    private string $previousLog = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        require_once dirname(__DIR__, 3) . '/202-config/functions-postback-auth-ui.php';
        self::cleanUp();
        $log = tempnam(sys_get_temp_dir(), 'p202-6mnt-');
        self::assertIsString($log);
        $this->log = $log;
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        if ($this->log !== '') {
            @unlink($this->log);
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_postback_auth', '202_inbound_log', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id = " . self::A);
        }
    }

    private static function mode(string $mode): void
    {
        self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::A . ', auth_mode = ' . self::str($mode)
            . ', updated_at = 0 ON DUPLICATE KEY UPDATE auth_mode = VALUES(auth_mode)');
    }

    private static function arrived(string $auth, int $at): void
    {
        $entry = new Entry('gpb', 'GET', 200, 'unknown_click', 'x', self::A, null, null, null, [], $auth);
        self::assertTrue((new InboundLog(self::$db))->append($entry, $at));
    }

    private static function refused(int $at): void
    {
        $entry = new Entry('gpb', 'GET', 403, 'unauthenticated', 'x', self::A, null, null, null, [], 'none');
        self::assertTrue((new InboundLog(self::$db))->append($entry, $at));
    }

    private function notice(): string
    {
        return p202_postback_auth_home_notice(self::$db, self::A, true, self::BASE);
    }

    public function testOffShowsTheWarningWithTheLastWeeksCounts(): void
    {
        self::mode('off');
        $none = $this->notice();
        self::assertStringContainsString('data-postback-ready="unknown"', $none, 'nothing arrived: warned, not "safe"');

        self::arrived('token', time() - 3600);
        $safe = $this->notice();
        self::assertStringContainsString('data-postback-ready="yes"', $safe);
        self::assertStringContainsString('safe to require', $safe);

        self::arrived('none', time() - 1800);
        self::arrived('invalid', time() - 900);
        $not = $this->notice();
        self::assertStringContainsString('data-postback-ready="no"', $not);
        self::assertStringContainsString('2 of the 3 that arrived in the last 7 days came without it', $not);
        self::assertStringContainsString('202-account/api-integrations.php#postback-auth', $not);
        self::assertSame('', (string) file_get_contents($this->log), 'nothing failed, nothing logged');
    }

    public function testAnythingButOffShowsNothing(): void
    {
        self::arrived('none', time() - 60);
        self::assertSame('', $this->notice(), 'no row: the account requires its token');
        foreach (['token', 'signed'] as $mode) {
            self::mode($mode);
            self::assertSame('', $this->notice(), $mode);
        }
        self::mode('off');
        $notice = p202_postback_auth_home_notice(self::$db, self::A, false, self::BASE);
        self::assertSame('', $notice, 'a role that may not change it');
        self::assertSame('', (string) file_get_contents($this->log));
    }

    /** 6MNT: the switch the 1.9.81 upgrade dated, read from the row: the date ahead, then what it refused. */
    public function testTheSwitchIsNamedAheadAndWhatItRefusedAfter(): void
    {
        self::mode('off');
        $ahead = time() + 20 * 86400;
        self::q("UPDATE 202_postback_auth SET token_required_from = $ahead WHERE user_id = " . self::A);
        self::arrived('none', time() - 60);
        $html = $this->notice();
        self::assertStringContainsString('data-postback-switch="' . $ahead . '"', $html);
        self::assertStringContainsString('From ' . date('M j, Y', $ahead), $html);

        // Due a day ago, and a sender still posts without the token: held, and Home says so and why.
        self::q('UPDATE 202_postback_auth SET token_required_from = ' . (time() - 86400) . ' WHERE user_id = ' . self::A);
        $held = $this->notice();
        self::assertStringContainsString('data-postback-switch-held="1"', $held);
        self::assertStringContainsString('is on hold, because some of your senders may still post without it', $held);
        self::assertStringContainsString('1 of the 1 that arrived in the last 7 days came without it', $held);
        self::assertStringContainsString('give each sender its URL from Setup › Postback / Pixel.', $held);

        // Switched a day ago (as the store records it): the tokenless one accepted before it is not counted as refused.
        $switched = time() - 86400;
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::A);
        self::arrived('none', $switched - 3600);
        self::q("UPDATE 202_postback_auth SET auth_mode = 'token', token_required_from = $switched WHERE user_id = " . self::A);
        self::assertSame('', $this->notice(), 'nothing refused since the switch: nothing to say');

        self::refused($switched + 60);
        self::refused($switched + 120);
        $html = $this->notice();
        self::assertStringContainsString('id="postback-auth-switched"', $html);
        self::assertStringContainsString('2 postbacks and pixels since', $html);
        self::assertStringContainsString('were refused', $html);
    }

    public function testAModeThatCannotBeReadShowsNothingAndIsLogged(): void
    {
        self::mode('of');
        self::assertSame('', $this->notice());
        $logged = (string) file_get_contents($this->log);
        self::assertStringContainsString('Home: the postback authentication mode could not be read', $logged);
    }

    public function testOffWithReadinessUnreadableStillWarnsWithoutCounts(): void
    {
        self::mode('off');
        self::arrived('none', time() - 60);
        self::q('RENAME TABLE 202_inbound_log TO 202_inbound_log_6mnt_away');
        try {
            $html = $this->notice();
        } finally {
            self::q('RENAME TABLE 202_inbound_log_6mnt_away TO 202_inbound_log');
        }
        self::assertStringContainsString('accepted without your postback token', $html);
        self::assertStringContainsString('data-postback-ready="unknown"', $html);
        self::assertStringContainsString('could not be counted just now', $html);
        $logged = (string) file_get_contents($this->log);
        self::assertStringContainsString('Home: postback readiness could not be read', $logged);
    }

    public function testTheSavedPostbacksSwitchIsToldOfEachByName(): void
    {
        $now = time();
        $store = new SavedPostbackStore(new Connection(self::$db));
        $made = [];
        foreach (['Due <b>', 'Held', 'Switched', 'Chosen', 'Gone'] as $name) {
            $made[$name] = $store->create(self::A, $name, PostbackAuthMode::OFF, null, 'page', $now - 40 * 86400)->id;
        }
        $told = static fn (bool $may = true): string => p202_saved_postbacks_home_notice(self::$db, self::A, $may, self::BASE, $now);
        self::assertSame('', $told(), 'nothing dated');
        $set = static fn (string $name, string $mode, int $from): bool => self::$db->query("UPDATE 202_saved_postbacks SET auth_mode = '$mode', mode_is_own = 0,"
            . " token_required_from = $from WHERE postback_id = " . $made[$name]);
        $set('Due <b>', 'off', $now + 5 * 86400);
        $set('Held', 'off', $now - 60);
        $set('Switched', 'token', $now - 3 * 86400);
        $store->delete(self::A, $made['Gone'], null, 'page', $now);
        $log = new InboundLog(self::$db);
        foreach ([['Held', 200, 'recorded', 'none', 90], ['Switched', 403, 'unauthenticated', 'none', 90], ['Switched', 403, 'unauthenticated', 'none', 4 * 86400],
            ['Gone', 403, 'unauthenticated', 'invalid', 90]] as [$name, $status, $outcome, $auth, $ago]) {
            self::assertTrue($log->append(new Entry('gpb', 'GET', $status, $outcome, 'x', self::A, null, null, null, [], $auth, null, $made[$name]), $now - $ago));
        }

        $notice = $told();
        self::assertStringContainsString('From ' . date('M j, Y', $now + 5 * 86400) . ' requests that name Due &lt;b&gt; will need its own token.', $notice);
        self::assertStringContainsString('Requiring the token of Held was due and is on hold', $notice);
        self::assertStringContainsString('Switched now needs its own token: 1 request of the last week came without it and was refused.', $notice);
        self::assertStringNotContainsString('Chosen', $notice);
        self::assertStringNotContainsString('Gone', $notice);
        self::assertSame('', $told(false), 'nothing for a role that may not change them');

        // The account's own notice counts none of them.
        self::mode('token');
        self::q('UPDATE 202_postback_auth SET token_required_from = ' . ($now - 3 * 86400) . ' WHERE user_id = ' . self::A);
        self::assertSame('', $this->notice());
    }
}
