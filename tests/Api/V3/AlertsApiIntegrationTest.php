<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AlertsController;
use Api\V3\Exception\NothingToUpdateException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Database\Connection;

/**
 * /users/{id}/alert-settings and /users/{id}/alerts' handlers against a real
 * server: that they read and write what Personal settings' card does, refuse
 * what it refuses by name, and never answer the Slack webhook.
 *
 * @group integration
 */
final class AlertsApiIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990851;
    private const OTHER = 990852;
    private const USERS = self::USER . ', ' . self::OTHER;
    private const SLACK = 'https://hooks.slack.com/services/T0/B0/secretPath';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/202-config/functions-alerts-ui.php';
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::user(self::USER);
        self::user(self::OTHER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_slack_incoming_webhook' => self::SLACK]);
    }

    private static function cleanUp(): void
    {
        foreach (['202_alert_settings', '202_alert_state', '202_alert_log', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USERS . ')');
        }
    }

    private static function api(): AlertsController
    {
        return new AlertsController(self::$db);
    }

    /** @return array<string, string> */
    private static function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->getFieldErrors();
        }
        self::fail('accepted');
    }

    private static function alert(int $lastSeen, int $user = self::USER, string $kind = 'conversions_stopped'): int
    {
        static $incident = 0;

        return self::insert("INSERT INTO 202_alert_log SET user_id = $user, aff_campaign_id = 990851, alert_kind = '$kind',"
            . ' incident_key = ' . (++$incident) . ", message = 'It stopped', first_seen_at = " . ($lastSeen - 60)
            . ", last_seen_at = $lastSeen, delivery = 2, attempts = 3, sent_by = '', delivery_note = 'slack: 500'");
    }

    public function testAnAccountThatNeverChangedThemAnswersTheDefaults(): void
    {
        $data = self::api()->settings(self::USER)['data'];

        $defaults = ['enabled' => true, 'notify_slack' => true, 'notify_telegram' => true, 'notify_email' => true,
            'notify_webhook' => true, 'check_links' => true, 'open_offer_links' => false, 'switch_off_dead_rules' => false,
            'gap_multiple' => 5, 'min_conversions' => 10, 'daily_cost_cap' => 0.0];
        self::assertSame($defaults, array_diff_key($data, ['delivers_to' => 1, 'limits' => 1]));
        self::assertSame($defaults, $data['limits']['defaults']);
        self::assertSame(
            ['email' => 'rp' . self::USER . '@example.com', 'slack' => true, 'telegram' => false],
            $data['delivers_to']
        );
        self::assertStringNotContainsString('secretPath', (string) json_encode($data));
    }

    public function testAnUpdateChangesWhatItNamesForTheCardAndTheRunsToo(): void
    {
        $data = self::api()->updateSettings(self::USER, [
            'notify_slack' => 'false', 'gap_multiple' => 8, 'daily_cost_cap' => 150.5,
        ])['data'];
        self::assertSame([false, 8, 150.5, true, 10], [
            $data['notify_slack'], $data['gap_multiple'], $data['daily_cost_cap'], $data['notify_email'], $data['min_conversions'],
        ]);

        $card = p202_alerts_view(self::$db, self::USER)['settings'];
        self::assertSame([false, 8, '150.50'], [$card?->notifySlack, $card?->gapMultiple, $card?->dailyCostCap]);

        self::api()->updateSettings(self::USER, ['enabled' => false]);
        $kept = self::api()->settings(self::USER)['data'];
        self::assertSame([false, false, 8, 150.5], [
            $kept['enabled'], $kept['notify_slack'], $kept['gap_multiple'], $kept['daily_cost_cap'],
        ], 'a later update leaves the ones it does not name');
        $unreadable = [];
        self::assertArrayNotHasKey(self::USER, (new MysqlAlertStore(new Connection(self::$db)))->enabledAccounts($unreadable));
        self::assertTrue(self::api()->settings(self::OTHER)['data']['enabled'], 'another account is untouched');
    }

    public function testAGetBodyGoesBackWhole(): void
    {
        $body = json_decode((string) json_encode(self::api()->settings(self::USER)['data']), true);
        $body['daily_cost_cap'] = 0;
        $body['min_conversions'] = '12';
        self::assertSame(12, self::api()->updateSettings(self::USER, $body)['data']['min_conversions']);

        $body['delivers_to']['email'] = 'else@example.com';
        self::assertSame(['delivers_to'], array_keys(self::refused(fn () => self::api()->updateSettings(self::USER, $body))));
    }

    public function testAnUpdateRefusesByNameWhatItCannotTakeAndWritesNothing(): void
    {
        foreach ([
            'gap_multple' => 5, 'gap_multiple' => 1, 'min_conversions' => 10.5, 'daily_cost_cap' => -1,
            'enabled' => 'perhaps', 'notify_email' => null,
        ] as $field => $value) {
            $errors = self::refused(fn () => self::api()->updateSettings(self::USER, [$field => $value, 'notify_webhook' => false]));
            self::assertSame([$field], array_keys($errors), $field);
        }
        foreach (['gap_multiple' => [5], 'min_conversions' => null, 'daily_cost_cap' => ''] as $field => $value) {
            self::assertSame([$field], array_keys(self::refused(fn () => self::api()->updateSettings(self::USER, [$field => $value]))), $field);
        }
        self::assertTrue(self::api()->settings(self::USER)['data']['notify_webhook']);

        $this->expectException(NothingToUpdateException::class);
        self::api()->updateSettings(self::USER, []);
    }

    public function testItListsTheCardsAlertsAndSaysWhenThereAreMore(): void
    {
        $now = time();
        $older = self::alert($now - 20 * 86400);
        $latest = self::alert($now - 60);
        $past = self::alert($now - 40 * 86400);
        $unknown = self::alert($now - 120, self::USER, 'a_later_kind');
        self::alert($now - 60, self::OTHER);

        $answer = self::api()->list(self::USER, []);
        $ids = array_column($answer['data'], 'alert_id');
        self::assertSame([$latest, $unknown, $older], $ids);
        self::assertSame(array_column(p202_alerts_view(self::$db, self::USER)['recent'] ?? [], 'alert_id'), $ids, 'the card\'s list');
        self::assertSame([30, 20, false], [$answer['days'], $answer['limit'], $answer['truncated']]);
        self::assertSame(
            ['conversions_stopped', true, 'failed', 3, 'slack: 500', false],
            [$answer['data'][0]['kind'], $answer['data'][0]['active'], $answer['data'][0]['delivery'], $answer['data'][0]['attempts'],
                $answer['data'][0]['delivery_note'], $answer['data'][0]['dismissed']]
        );
        self::assertSame(['a_later_kind', null], [$answer['data'][1]['kind'], $answer['data'][1]['page']]);

        self::assertContains($past, array_column(self::api()->list(self::USER, ['days' => '90'])['data'], 'alert_id'));
        $cut = self::api()->list(self::USER, ['limit' => '1']);
        self::assertSame([[$latest], true], [array_column($cut['data'], 'alert_id'), $cut['truncated']]);

        foreach (['days' => '91', 'limit' => '0', 'dayz' => '3'] as $param => $value) {
            self::assertSame([$param], array_keys(self::refused(fn () => self::api()->list(self::USER, [$param => $value]))));
        }
    }
}
