<?php

declare(strict_types=1);

namespace Tests\Privacy;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Privacy\PersonData;
use Prosper202\Privacy\PrivacyRequests;
use Prosper202\Privacy\VisitorPrivacy;

/**
 * What does not make two people one, and what a deletion must finish: a
 * public pixel's unsigned customer id, a person with more clicks than one
 * request takes, webhook deliveries, and a stop after a customer is erased.
 *
 * @group integration
 */
final class PersonBoundaryIntegrationTest extends PersonDataTestCase
{
    private const ATTACKER = 'dddddddddddddddddddddddddddddddd';

    /** gpx.php?subid=<own click>&cust=<the victim's hash>: no signature, no key. */
    public function testAnUnsignedCustomerIdOnAPixelDoesNotReachThatCustomer(): void
    {
        $mine = self::click(self::USER, self::ATTACKER, '192.0.2.66');
        self::convert(self::USER, $mine, 'forged', $this->email);
        $ada = (int) self::column("SELECT customer_id FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER)[0];

        foreach ([[PersonData::VISITOR_ID => self::ATTACKER], [PersonData::CLICK_ID => $mine]] as $body) {
            $data = self::api()->export($body)['data'];
            self::assertSame([$mine], array_column($data['clicks'], 'click_id'));
            self::assertSame([], $data['customers']);
            self::assertSame(['customers', 1, [$ada]], [$data['left_out'][0]['what'], $data['left_out'][0]['count'], $data['left_out'][0]['ids']]);
            self::assertStringContainsString('email_sha256', $data['left_out'][0]['why']);
        }

        self::api()->delete([PersonData::VISITOR_ID => self::ATTACKER], false);
        self::assertSame(['1'], self::column("SELECT COUNT(*) FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER));
        self::assertSame(['3'], self::column('SELECT COUNT(DISTINCT click_id) FROM 202_clicks WHERE click_id IN (' . implode(',', $this->mine()) . ')'));
    }

    /** gpx.php?subid=<the victim's click>&cust=<the attacker's hash>. */
    public function testAnUnsignedCustomerIdOnSomeoneElsesClickDoesNotBringThatClick(): void
    {
        $mallory = hash('sha256', 'mallory@example.com');
        self::convert(self::USER, $this->clicks['stranger'], 'planted', $mallory);

        $data = self::api()->export([PersonData::EMAIL => $mallory])['data'];
        self::assertSame([], $data['clicks']);
        self::assertCount(1, $data['customers']);
        self::assertSame(['clicks', [$this->clicks['stranger']]], [$data['left_out'][0]['what'], $data['left_out'][0]['ids']]);

        self::api()->delete([PersonData::EMAIL => $mallory], false);
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_clicks WHERE click_id = ' . $this->clicks['stranger']));
    }

    /** A copied link carries the page id (p202lpid) of whoever copied it. */
    public function testAPageIdInACopiedLinkDoesNotJoinTwoBrowsers(): void
    {
        $page = str_repeat('e', 32);
        $of = fn (string $cookie): ClickIdentity => ClickIdentity::fromRequest(['p202lpid' => $page], ['p202vid' => $cookie], true);
        $of(self::STRANGER)->attach(self::conn(), self::USER, $this->clicks['stranger'], time());
        $other = self::click(self::USER, self::ATTACKER, '192.0.2.66');
        $of(self::ATTACKER)->attach(self::conn(), self::USER, $other, time());

        $data = self::api()->export([PersonData::VISITOR_ID => self::ATTACKER])['data'];
        self::assertSame([$other], array_column($data['clicks'], 'click_id'));
        self::assertSame([['clicks', [$this->clicks['stranger']]]], array_map(static fn (array $r): array => [$r['what'], $r['ids']], $data['left_out']));

        self::api()->delete([PersonData::VISITOR_ID => self::ATTACKER], false);
        self::assertSame(
            ['vid'],
            self::column("SELECT DISTINCT o.signal_type FROM 202_identity_observations o WHERE click_id = {$this->clicks['stranger']} AND signal_type = 'vid'"),
            'the other browser keeps its own link'
        );
    }

    public function testTheOperatorCanTakeWhatWasLeftOut(): void
    {
        $mine = self::click(self::USER, self::ATTACKER, '192.0.2.66');
        self::convert(self::USER, $mine, 'unsigned', $this->email);
        $preview = self::api()->delete([PersonData::CLICK_ID => $mine, 'include_linked' => true], true)['data'];
        self::assertSame([4, 1], [$preview['would_delete']['clicks'], $preview['would_delete']['customers']]);
        self::assertSame([], $preview['left_out']);
        self::api()->delete([PersonData::CLICK_ID => $mine, 'include_linked' => true], false);
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER));
    }

    /** @return iterable<string, array{string}> */
    public static function cookieOrClick(): iterable
    {
        yield 'the cookie' => [PersonData::VISITOR_ID];
        yield 'one click' => [PersonData::CLICK_ID];
        yield 'the hashed email' => [PersonData::EMAIL];
    }

    /** @dataProvider cookieOrClick */
    public function testMoreClicksThanOneRequestTakesAreAllGoneWhenItSaysSo(string $kind): void
    {
        $all = [$this->clicks['phone1'], $this->clicks['phone2']];
        for ($i = 0; $i < 9; $i++) {
            $all[] = self::click(self::USER, self::PHONE, '203.0.113.7');
        }
        $all[] = $this->clicks['laptop'];
        $body = [$kind => match ($kind) {
            PersonData::VISITOR_ID => self::PHONE, PersonData::CLICK_ID => $all[4], PersonData::EMAIL => $this->email,
        }];
        $left = fn (): int => (int) self::column('SELECT COUNT(DISTINCT click_id) FROM 202_clicks WHERE click_id IN (' . implode(',', $all) . ')')[0];

        self::assertFalse(self::api(max: 2)->export($body)['data']['complete']);
        $sent = 0;
        do {
            $done = self::api(max: 2)->delete($body, false)['data'];
            self::assertSame($left() === 0, $done['complete'], 'after ' . ++$sent . ' requests');
            self::assertLessThan(10, $sent);
        } while (!$done['complete']);
        self::assertGreaterThan(5, $sent);
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests WHERE pending IS NOT NULL'));
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER));
        self::assertSame(['1'], self::column('SELECT COUNT(DISTINCT signal_hash) FROM 202_identity_signals WHERE user_id = ' . self::USER), 'the stranger\'s');
    }

    /** The person was read whole, and visits again while the deletion runs. */
    public function testAVisitDuringTheDeletionKeepsItFromSayingComplete(): void
    {
        $late = self::click(self::USER, self::PHONE, '203.0.113.7');
        self::sql("CREATE TABLE zz_late AS SELECT * FROM 202_clicks WHERE click_id = $late");
        self::sql("DELETE FROM 202_clicks WHERE click_id = $late");
        self::sql('CREATE TRIGGER zz_late_visit AFTER UPDATE ON 202_conversion_logs FOR EACH ROW'
            . ' INSERT INTO 202_clicks SELECT * FROM zz_late WHERE NOT EXISTS (SELECT 1 FROM 202_clicks AS c WHERE c.click_id = ' . $late . ')');
        try {
            $body = [PersonData::VISITOR_ID => self::PHONE];
            self::assertFalse(self::api()->delete($body, false)['data']['complete']);
            self::assertSame([(string) $late], self::column("SELECT click_id FROM 202_clicks WHERE click_id = $late"));
            self::sql('DROP TRIGGER zz_late_visit');
            self::assertTrue(self::api()->delete($body, false)['data']['complete']);
            self::assertSame([], self::column("SELECT click_id FROM 202_clicks WHERE click_id = $late"));
        } finally {
            self::sql('DROP TRIGGER IF EXISTS zz_late_visit');
            self::sql('DROP TABLE zz_late');
        }
    }

    public function testWebhookDeliveriesAboutThePersonGoSentOrNot(): void
    {
        $hook = (new MysqlWebhookRepository(self::conn()))->create(self::USER, 'https://hooks.example.com/x', ['*'])['webhookId'];
        self::sql('UPDATE 202_users_pref SET lpo_bridge_config = \'{"config":{"enabled_events":["*"]}}\' WHERE user_id = ' . self::USER);
        self::convert(self::USER, $this->clicks['phone1'], 'hooked', '');
        self::convert(self::USER, $this->clicks['stranger'], 'theirs', '');
        $ada = (int) self::column("SELECT customer_id FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER)[0];
        (new \Prosper202\Ltv\MysqlEngagementRepository(self::conn()))->recordEvent(self::USER, $ada, 'watched');
        self::assertSame(['conversion.recorded', 'conversion.recorded', 'engagement.recorded'], self::column('SELECT event_name FROM 202_outbox ORDER BY event_name'));
        self::sql("UPDATE 202_outbox SET status = 'delivered' WHERE event_name = 'engagement.recorded'");
        // As the queue of before 1.9.82 still holds them until the dispatcher has moved them.
        self::sql('INSERT INTO 202_ltv_webhook_deliveries (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)'
            . ' SELECT endpoint_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at FROM 202_outbox');

        self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false);

        $left = self::column('SELECT payload FROM 202_outbox ORDER BY delivery_id');
        self::assertStringNotContainsString('hooked', implode('', $left));
        self::assertStringNotContainsString('watched', implode('', $left));
        self::assertCount(2, $left, 'the stranger\'s sale, and the word that the customer was erased');
        self::assertStringContainsString('theirs', $left[0]);
        self::assertStringContainsString('"erased":true', $left[1]);
        $old = self::column('SELECT payload FROM 202_ltv_webhook_deliveries');
        self::assertCount(1, $old);
        self::assertStringContainsString('theirs', $old[0]);
        self::assertGreaterThan(0, $hook);
        self::assertSame(['0'], self::column("SELECT COUNT(*) FROM 202_engagement_events WHERE customer_id = $ada"));
    }

    public function testAStopAfterACustomerIsErasedIsFinishedByTheResend(): void
    {
        (new MysqlWebhookRepository(self::conn()))->create(self::USER, 'https://hooks.example.com/x', ['customer.updated']);
        $ada = (int) self::column("SELECT customer_id FROM 202_customers WHERE first_name = 'Ada' AND user_id = " . self::USER)[0];
        self::sql('INSERT INTO 202_outbox (channel, endpoint_id, user_id, event_name, message_id, payload, status, attempts, next_attempt_at, created_at, updated_at)'
            . " VALUES ('webhook', 1, " . self::USER . ", 'customer.updated', 'msg_1', '{\"data\":{\"customer_id\":$ada,\"first_name\":\"Ada\"}}', 'delivered', 1, 0, 1, 1)");
        self::sql("CREATE TRIGGER stop_event BEFORE INSERT ON 202_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted'");
        $log = ini_set('error_log', '/dev/null');
        try {
            self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false);
            self::fail('an event that was not queued was passed over');
        } catch (WriteCommittedException) {
        } finally {
            ini_set('error_log', (string) $log);
            self::sql('DROP TRIGGER stop_event');
        }
        self::assertSame(['anonymized'], self::column("SELECT status FROM 202_customers WHERE customer_id = $ada"));

        self::assertTrue(self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false)['data']['complete']);
        $left = self::column('SELECT payload FROM 202_outbox');
        self::assertCount(1, $left);
        self::assertStringContainsString('"erased":true', $left[0]);
        self::api()->delete([PersonData::VISITOR_ID => self::PHONE], false);
        self::assertSame(['1'], self::column('SELECT COUNT(*) FROM 202_outbox'), 'said once');
    }

    private function visitorsRequest(string $cookie): int
    {
        $page = new VisitorPrivacy(self::db(), self::conn());
        $accounts = $page->accounts($cookie);
        $page->askForDeletion($cookie, $accounts, time());
        $page->optOut($cookie, $accounts, time());

        return (int) self::column("SELECT request_id FROM 202_privacy_requests WHERE state = 'received' AND user_id = " . self::USER)[0];
    }

    public function testAnExportByTheVisitorsRequestHoldsWhatNamedThemThen(): void
    {
        $id = $this->visitorsRequest(self::STRANGER);
        foreach ([[PersonData::REQUEST_ID => $id], [PersonData::VISITOR_ID => self::STRANGER]] as $body) {
            self::assertSame([$this->clicks['stranger']], array_column(self::api()->export($body)['data']['clicks'], 'click_id'));
        }
    }

    public function testAVisitorsRequestIsClosedWhenTheirDataIsDeletedAnotherWay(): void
    {
        $id = $this->visitorsRequest(self::STRANGER);
        self::api()->delete([PersonData::VISITOR_ID => self::STRANGER], false);
        self::assertSame(['done'], self::column("SELECT state FROM 202_privacy_requests WHERE request_id = $id"));
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_clicks WHERE click_id = ' . $this->clicks['stranger']));
    }

    public function testARequestFiledUnderTheReplacedKeyIsStillFound(): void
    {
        $id = $this->visitorsRequest(self::STRANGER);
        self::assertTrue((new IdentityKeys(self::conn()))->rotateHashKey(self::USER, time()));
        self::api()->delete([PersonData::VISITOR_ID => self::STRANGER], false);
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_clicks WHERE click_id = ' . $this->clicks['stranger']));
        self::assertSame(['done'], self::column("SELECT state FROM 202_privacy_requests WHERE request_id = $id"));
    }

    /** A visitor who asks while their deletion runs does not put its list back. */
    public function testAskingAgainDuringTheDeletionChangesNothingInIt(): void
    {
        $id = $this->visitorsRequest(self::STRANGER);
        $requests = new PrivacyRequests(self::conn());
        self::assertTrue($requests->take(self::USER, $id, 'operator', time()));
        self::sql("UPDATE 202_privacy_requests SET pending = NULL WHERE request_id = $id");
        $hashes = $requests->subjectHashes(self::USER, PersonData::VISITOR_ID, self::STRANGER);
        self::assertTrue($requests->receive(self::USER, $hashes, ['all' => [1]] + PersonData::NOTHING, time()));
        self::assertSame(['0'], self::column('SELECT COUNT(*) FROM 202_privacy_requests WHERE pending IS NOT NULL'));

        // One that stopped keeps what it had, with what is new.
        self::sql("UPDATE 202_privacy_requests SET state = 'failed' WHERE request_id = $id");
        $requests->receive(self::USER, $hashes, ['all' => [1]] + PersonData::NOTHING, time());
        $requests->receive(self::USER, $hashes, ['all' => [2]] + PersonData::NOTHING, time());
        self::assertSame([1, 2], $requests->kept(self::USER, $hashes)['clicks']);
    }

    public function testTheOperatorDismissesRequestsAndTheListTakesOthersAgain(): void
    {
        $mine = $this->visitorsRequest(self::STRANGER);
        self::sql('INSERT INTO 202_privacy_requests (user_id, action, source, state, actor, subject_kind, subject_hash, requested_at) VALUES ('
            . self::OTHER . ", 'delete', 'visitor', 'received', '', 'visitor_id', REPEAT('a', 64), 1)");
        $theirs = (int) self::column('SELECT MAX(request_id) FROM 202_privacy_requests')[0];

        $done = self::api()->dismiss(['request_ids' => [$mine, $theirs, 999]])['data'];
        self::assertSame([[$mine], [$theirs, 999]], [$done['dismissed'], $done['not_waiting']]);
        self::assertSame(['dismissed', 'received'], self::column('SELECT state FROM 202_privacy_requests ORDER BY request_id'));
        self::api()->export([PersonData::CLICK_ID => $this->clicks['phone1']]);
        $own = (int) self::column('SELECT MAX(request_id) FROM 202_privacy_requests')[0];
        self::sql("UPDATE 202_privacy_requests SET state = 'received' WHERE request_id = $own");
        self::assertSame([$own, $mine], self::api()->dismiss(['request_ids' => [$own, $mine]])['data']['not_waiting'], 'only what a visitor sent and waits');
        self::sql("DELETE FROM 202_privacy_requests WHERE request_id = $own");
        $running = $this->visitorsRequest(self::PHONE);
        self::sql("UPDATE 202_privacy_requests SET state = 'partial' WHERE request_id = $running");
        self::assertSame([$running], self::api()->dismiss(['request_ids' => [$running]])['data']['not_waiting'], 'one begun is finished, not dropped');
        self::sql("DELETE FROM 202_privacy_requests WHERE request_id = $running");
        self::assertSame(0, (new PrivacyRequests(self::conn()))->waiting(self::USER));
        self::assertSame('API key of user ' . self::USER, self::api()->requests(['state' => 'dismissed'])['data'][0]['actor']);
        try {
            self::api()->delete([PersonData::REQUEST_ID => $mine], false);
            self::fail('a dismissed request was carried out');
        } catch (ConflictException $e) {
            self::assertStringContainsString('was dismissed', $e->getMessage());
        }
        foreach ([[], ['request_ids' => 5], ['request_ids' => []], ['request_ids' => ['x']], ['request_ids' => [1], 'why' => 'spam']] as $body) {
            try {
                self::api()->dismiss($body);
                self::fail('taken: ' . json_encode($body));
            } catch (ValidationException) {
            }
        }
    }

    /** Someone who opens a copied link also marks the click it names: neither of the two gets the other's. */
    public function testAClickAnotherBrowserAlsoMadeIsNamedNotTaken(): void
    {
        ClickIdentity::fromRequest([], ['p202vid' => self::ATTACKER], true)->attach(self::conn(), self::USER, $this->clicks['stranger'], time());
        foreach ([self::ATTACKER, self::STRANGER] as $cookie) {
            $data = self::api()->export([PersonData::VISITOR_ID => $cookie])['data'];
            self::assertSame([], $data['clicks']);
            self::assertSame([$this->clicks['stranger']], $data['left_out'][0]['ids']);
        }
        self::assertSame([], (new PersonData(self::conn()))->clicksOfBrowser(self::USER, self::ATTACKER), 'nor on the visitor\'s own page');
    }
}
