<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\User\ApiKeyStore;
use Tests\Extension\ManifestFixture;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * Through api/v3/index.php as served: a proposal's review says the change in
 * words against the record as it is now, and an apply that carries what was
 * shown is refused, and changes nothing, once either has moved on.
 *
 * @group integration
 */
final class StagedChangeReviewServedIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const OWNER = 3961;
    private const OTHER = 3962;
    private const ADMIN = 3963;
    private const CAMPAIGN = 3961;
    private const OTHERS_CATEGORY = 3962;

    private static string $agentKey = '';
    private static string $writer = '';

    public static function setUpBeforeClass(): void
    {
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServing();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::cleanUp();
        self::served(self::OWNER, 3);
        self::served(self::OTHER, 3);
        self::served(self::ADMIN, 2);
        self::category(self::OWNER, self::OWNER, 'Sweeps');
        self::category(self::OWNER + 100, self::OWNER, 'Finance');
        self::category(self::OTHERS_CATEGORY, self::OTHER, 'Somebody else');
        self::q('INSERT INTO 202_aff_campaigns SET aff_campaign_id = ' . self::CAMPAIGN . ', user_id = ' . self::OWNER
            . ', aff_campaign_id_public = ' . (self::CAMPAIGN + 100000) . ', aff_network_id = ' . self::OWNER . ','
            . " aff_campaign_name = 'Spring offer', aff_campaign_url = 'https://offer.example/',"
            . ' aff_campaign_payout = 9.5, aff_campaign_foreign_payout = 0, aff_campaign_time = ' . time());
        self::$agentKey = self::key(self::OWNER, (string) AiConnect::scopeFor('propose'), 'AI: Helper app');
        self::$writer = self::key(self::OWNER, 'read,write', 'Nightly sync');
    }

    private static function category(int $id, int $userId, string $name): void
    {
        self::q("INSERT INTO 202_aff_networks SET aff_network_id = $id, user_id = $userId, aff_network_name = "
            . self::str($name) . ', aff_network_time = ' . time());
    }

    private static function cleanUp(): void
    {
        foreach ([self::OWNER, self::OTHER, self::ADMIN] as $user) {
            self::q("DELETE g FROM 202_campaign_goals g INNER JOIN 202_goals o ON o.goal_id = g.goal_id WHERE o.user_id = $user");
            self::q("DELETE v FROM 202_goal_versions v INNER JOIN 202_goals o ON o.goal_id = v.goal_id WHERE o.user_id = $user");
            self::q("DELETE v FROM 202_ppc_network_variables v INNER JOIN 202_ppc_networks n ON n.ppc_network_id = v.ppc_network_id WHERE n.user_id = $user");
            self::q("DELETE x FROM 202_ppc_account_pixels x INNER JOIN 202_ppc_accounts a ON a.ppc_account_id = x.ppc_account_id WHERE a.user_id = $user");
            self::q('DELETE d FROM 202_rotator_rules_redirects d INNER JOIN 202_rotator_rules p ON p.id = d.rule_id'
                . " INNER JOIN 202_rotators r ON r.id = p.rotator_id WHERE r.user_id = $user");
            foreach (['rotator_rules_criteria', 'rotator_rules'] as $part) {
                self::q("DELETE p FROM 202_$part p INNER JOIN 202_rotators r ON r.id = p.rotator_id WHERE r.user_id = $user");
            }
            self::q("DELETE v FROM 202_extension_versions v INNER JOIN 202_extensions e ON e.installation_id = v.installation_id WHERE e.user_id = $user");
            foreach (['202_destinations', '202_extensions', '202_extension_events', '202_goals', '202_rotators', '202_ppc_accounts', '202_ppc_networks', '202_click_filter_entries', '202_click_filter_settings'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
            self::q("DELETE FROM 202_aff_campaigns WHERE user_id = $user");
            self::q("DELETE FROM 202_aff_networks WHERE user_id = $user");
            self::q("DELETE FROM 202_proposal_notices WHERE user_id = $user");
            self::forget($user);
        }
    }

    private static function stage(string $method, string $path, ?array $body = null, ?string $key = null): string
    {
        [$status, $answer, $raw] = self::api($method, $path . '?staged=1', $key ?? self::$agentKey, $body);
        self::assertSame(202, $status, $raw . self::serverLog());

        return (string) $answer['data']['change_id'];
    }

    /** @return array<string, mixed> */
    private static function review(string $id, ?string $key = null): array
    {
        [$status, $answer, $raw] = self::api('GET', "/staged-changes/$id/review", $key ?? self::$writer);
        self::assertSame(200, $status, $raw . self::serverLog());

        return $answer['data'];
    }

    /** @return array<string, array<string, mixed>> the review's rows by field */
    private static function rows(array $review): array
    {
        return array_column($review['review']['changes'], null, 'field');
    }

    private static function payout(): string
    {
        $row = self::requireScratch()->query('SELECT aff_campaign_payout FROM 202_aff_campaigns WHERE aff_campaign_id = ' . self::CAMPAIGN)->fetch_row();

        return (string) $row[0];
    }

    public function testAnUpdateIsShownFieldByFieldAgainstTheRecordAsItIs(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, [
            'aff_campaign_payout' => '12.00',
            'aff_campaign_name' => 'Spring offer',
            'aff_network_id' => self::OWNER + 100,
        ]);
        $review = self::review($id);
        self::assertSame(['Change', 'campaign', 'Spring offer', 'read'], [
            $review['review']['action'], $review['review']['noun'], $review['review']['record_name'], $review['review']['record_state'],
        ]);
        $rows = self::rows($review);
        self::assertSame('Payout', $rows['aff_campaign_payout']['label']);
        self::assertEqualsWithDelta(9.5, (float) $rows['aff_campaign_payout']['old'], 0.0001);
        self::assertSame('12.00', $rows['aff_campaign_payout']['new']);
        self::assertTrue($rows['aff_campaign_name']['same'], 'a value the record already holds is said to be');
        self::assertSame(['Sweeps (#' . self::OWNER . ')', 'Finance (#' . (self::OWNER + 100) . ')'], [
            $rows['aff_network_id']['old'], $rows['aff_network_id']['new'],
        ]);
        self::assertSame(
            ['ai_connection', 'AI: Helper app', self::OWNER],
            [$review['proposed_by']['by'], $review['proposed_by']['key_label'], $review['proposed_by']['user_id']]
        );
        self::assertSame(substr(self::$agentKey, 0, 8), rtrim((string) $review['proposed_by']['key'], '*'));
        self::assertStringNotContainsString(self::$agentKey, (string) json_encode($review));
    }

    public function testAnotherAccountsRecordIsNeverNamed(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_network_id' => self::OTHERS_CATEGORY]);
        $review = self::review($id);
        self::assertSame((string) self::OTHERS_CATEGORY, self::rows($review)['aff_network_id']['new']);
        self::assertStringNotContainsString('Somebody else', (string) json_encode($review));
    }

    public function testACreateAndADeleteAreShown(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OWNER); // may remove a category
        $create = self::review(self::stage('POST', '/aff-networks', ['aff_network_name' => '<b>New</b>']));
        self::assertSame(['Create', 'campaign category', '<b>New</b>', 'new'], [
            $create['review']['action'], $create['review']['noun'], $create['review']['record_name'], $create['review']['record_state'],
        ]);
        self::assertNull(self::rows($create)['aff_network_name']['old']);

        $delete = self::review(self::stage('DELETE', '/aff-networks/' . self::OWNER));
        self::assertSame(['Delete', 'Sweeps', 'read'], [
            $delete['review']['action'], $delete['review']['record_name'], $delete['review']['record_state'],
        ]);
        self::assertContains('Sweeps', array_column($delete['review']['removed'], 'value'));
        self::assertSame([['campaigns', 1, 'left_pointing', ['Spring offer']]], array_map(
            static fn (array $also): array => [$also['what'], $also['count'], $also['effect'], $also['names']],
            $delete['review']['also']
        ));
    }

    public function testAKeyIsProposedForDeletionByItsRefAndNeverItself(): void
    {
        $admins = self::key(self::ADMIN, '*', 'Admin script');
        $old = self::key(self::ADMIN, 'read', 'Old laptop');
        $ref = ApiKeyStore::hash($old);
        $keys = '/users/' . self::ADMIN . '/api-keys';
        $id = self::stage('DELETE', "$keys/by-ref/$ref", null, $admins);
        $review = self::review($id, $admins);
        self::assertSame(
            ['Revoke an API key of', 'user', 'served' . self::ADMIN],
            [$review['review']['action'], $review['review']['noun'], $review['review']['record_name']]
        );
        self::assertContains(
            'Old laptop',
            array_column($review['review']['removed'], 'value'),
            (string) json_encode($review)
        );
        self::assertStringNotContainsString($old, (string) json_encode($review));

        // The key itself, in either place, is never stored.
        $before = count(self::api('GET', '/staged-changes', $admins)[1]['data']);
        foreach (
            [
            "$keys/$old" => 422,
            "$keys/by-ref/$old" => 404,
            "$keys/by-ref/" . substr($old, 1) => 422,
            ] as $path => $status
        ) {
            [$answered, , $raw] = self::api('DELETE', "$path?staged=1", $admins);
            self::assertSame($status, $answered, $raw);
        }
        // Nor what could not be looked up, which may be a key.
        $blind = self::key(self::ADMIN, 'users:stage', 'Blind');
        [$status, , $raw] = self::api('DELETE', "$keys/by-ref/$old?staged=1", $blind);
        self::assertSame(422, $status, $raw);
        self::assertStringContainsString('could not be checked', $raw);
        self::assertCount($before, self::api('GET', '/staged-changes', $admins)[1]['data']);

        self::assertSame(200, self::api('GET', '/me', $old)[0]);
        [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", $admins, ['shown' => $review['shown']]);
        self::assertSame(200, $status, $raw . self::serverLog());
        self::assertSame(401, self::api('GET', '/me', $old)[0]);
    }

    public function testACampaignSetupIsShownPartByPartAndApplied(): void
    {
        $setup = [
            'aff_network' => self::OWNER,
            'campaign' => ['aff_campaign_name' => 'Autumn offer', 'aff_campaign_url' => 'https://autumn.example/', 'aff_campaign_payout' => '1.239'],
            'ppc_network' => ['ppc_network_name' => 'Setup source'],
            'ppc_account' => ['ppc_account_name' => 'Setup account'],
        ];
        $id = self::stage('POST', '/campaigns/setup', $setup, self::$writer);
        $review = self::review($id);
        self::assertSame(['Set up', 'campaign', 'new', null], [
            $review['review']['action'], $review['review']['noun'], $review['review']['record_state'], $review['review']['refused'],
        ]);
        $rows = self::rows($review);
        self::assertSame('Traffic source account', $rows['ppc_account']['label']);
        self::assertStringContainsString('"aff_campaign_payout": 1.24', (string) $rows['campaign']['new'], 'the payout as it would be stored');
        self::assertStringContainsString('1.239', (string) $rows['campaign']['requested']);
        self::assertSame($review['shown'], self::review($id)['shown'], 'read again, it is the same');
        $made = static fn (): array => self::requireScratch()->query('SELECT aff_campaign_payout FROM 202_aff_campaigns WHERE user_id = '
            . self::OWNER . " AND aff_campaign_name = 'Autumn offer'")->fetch_all();
        self::assertSame([], $made(), 'a review makes nothing');
        [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $review['shown']]);
        self::assertSame(200, $status, $raw . self::serverLog());
        self::assertCount(1, $made());
        self::assertEqualsWithDelta(1.24, (float) $made()[0][0], 0.0001);

        $id = self::stage('POST', '/campaigns/setup', array_intersect_key($setup, ['aff_network' => 1, 'campaign' => 1]), self::$writer);
        self::q('UPDATE 202_aff_networks SET aff_network_deleted = 1 WHERE aff_network_id = ' . self::OWNER);
        self::assertStringContainsString('aff_network', (string) self::review($id)['review']['refused'], 'its category is gone');
    }

    public function testAnApplyOfWhatWasShownRuns(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        $shown = self::review($id)['shown'];
        self::assertSame($shown, self::review($id)['shown'], 'the same record reads as the same');
        [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $shown]);
        self::assertSame(200, $status, $raw . self::serverLog());
        self::assertEqualsWithDelta(12.0, (float) self::payout(), 0.0001);

        $closed = self::review($id);
        self::assertSame(['applied', 'closed', 'Spring offer', null], [
            $closed['change']['status'], $closed['review']['record_state'], $closed['review']['record_name'], $closed['shown'],
        ]);
        self::assertSame(self::OWNER, $closed['decided_by']['user_id']);
        [$again, $answer] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $shown]);
        self::assertSame(409, $again);
        self::assertStringContainsString('is applied, not staged', (string) $answer['message']);
    }

    /** The strategy's review is a dry run that names the moment it is asked, so what was shown must not move with the clock. */
    public function testAnOptimizationStrategyIsShownAndApplied(): void
    {
        $db = self::requireScratch();
        $destination = (new \Prosper202\Destinations\DestinationStore(new \Prosper202\Database\Connection($db)))->create(
            self::OWNER,
            \Prosper202\Destinations\OpenAiAdsDestination::TYPE,
            'ChatGPT Ads',
            ['pixel_id' => 'px_4821', 'scope' => 'all', 'event_type' => 'order_created'],
            ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'],
            time()
        );
        $id = self::stage('POST', "/destinations/{$destination['destination_id']}/strategy", ['optimize' => ['enabled' => true, 'min_value' => 40]], self::$writer);
        $review = self::review($id);
        self::assertSame(['conversion destination', 'ChatGPT Ads', 'read'], [
            $review['review']['noun'], $review['review']['record_name'], $review['review']['record_state'],
        ], (string) json_encode($review['review']));
        self::assertSame('Optimization strategy', self::rows($review)['optimize']['label']);
        self::assertNull(self::rows($review)['optimize']['old']);
        sleep(1);
        self::assertSame($review['shown'], self::review($id)['shown'], 'the clock alone is not a change');

        [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $review['shown']]);
        self::assertSame(200, $status, $raw . self::serverLog());
        $settings = json_decode((string) $db->query('SELECT settings FROM 202_destinations WHERE user_id = ' . self::OWNER)->fetch_row()[0], true);
        self::assertTrue($settings['optimize']['enabled']);
    }

    public function testAnApplyIsRefusedOnceTheRecordMovedOn(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        $shown = self::review($id)['shown'];
        self::q("UPDATE 202_aff_campaigns SET aff_campaign_url = 'https://moved.example/' WHERE aff_campaign_id = " . self::CAMPAIGN);
        [$status, $answer, $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $shown]);
        self::assertSame(409, $status, $raw);
        self::assertSame('changed_since_shown', $answer['details']['reason'] ?? null);
        self::assertEqualsWithDelta(9.5, (float) self::payout(), 0.0001, 'nothing was applied');

        $again = self::review($id);
        self::assertSame('staged', $again['change']['status'], 'it still waits for a decision');
        self::assertNotSame($shown, $again['shown']);
        [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, ['shown' => $again['shown']]);
        self::assertSame(200, $status, $raw);
        self::assertEqualsWithDelta(12.0, (float) self::payout(), 0.0001);
    }

    public function testAnApprovalOfOneChangeDoesNotApplyAnother(): void
    {
        $first = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        $second = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '99.00']);
        [$status, $answer] = self::api('POST', "/staged-changes/$second/apply", self::$writer, ['shown' => self::review($first)['shown']]);
        self::assertSame([409, 'changed_since_shown'], [$status, $answer['details']['reason'] ?? null]);
        self::assertEqualsWithDelta(9.5, (float) self::payout(), 0.0001);
    }

    public function testAMalformedApplyIsRefused(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        foreach ([['shown' => 'yes'], ['shown' => null], ['shown' => ['x']], ['showed' => str_repeat('a', 64)]] as $body) {
            [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", self::$writer, $body);
            self::assertSame(422, $status, $raw);
        }
        self::assertEqualsWithDelta(9.5, (float) self::payout(), 0.0001);
        self::assertSame('staged', self::review($id)['change']['status']);
    }

    public function testAGoneRecordIsSaidToBe(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        self::q('UPDATE 202_aff_campaigns SET aff_campaign_deleted = 1 WHERE aff_campaign_id = ' . self::CAMPAIGN);
        self::assertSame('gone', self::review($id)['review']['record_state']);
    }

    /** @return array<string, mixed> the record a direct write made */
    private static function make(string $path, array $body, string $key): array
    {
        [$status, $answer, $raw] = self::api('POST', $path, $key, $body);
        self::assertContains($status, [200, 201], $path . ' ' . $raw . self::serverLog());

        return $answer['data'];
    }

    /**
     * One proposal of each kind whose record is not simply GET /<it>/<id>:
     * found, named, compared with the right row, and read the same twice.
     */
    public function testAPartOfARecordIsReadAndNamed(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::OWNER);
        $all = self::key(self::OWNER, null, 'Everything');
        $user = self::OWNER;
        $campaign = self::CAMPAIGN;
        $source = self::make('/ppc-networks', ['ppc_network_name' => 'Search'], $all)['ppc_network_id'];
        $account = self::make('/ppc-accounts', ['ppc_network_id' => $source, 'ppc_account_name' => 'Main account'], $all)['ppc_account_id'];
        $variable = self::make("/ppc-networks/$source/variables", ['name' => 'Placement', 'parameter' => 'placement', 'placeholder' => '{p}'], $all)['ppc_variable_id'];
        $pixel = self::make("/ppc-accounts/$account/pixels", ['pixel_type_id' => 1, 'pixel_code' => 'https://pixel.example/'], $all)['pixel_id'];
        $rotator = self::make('/rotators', ['name' => 'Geo split', 'default_url' => 'https://d.example/'], $all)['id'];
        $ruleBody = ['rule_name' => 'US', 'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'US']],
            'redirects' => [['redirect_url' => 'https://us.example/', 'weight' => 100]]];
        $rule = self::make("/rotators/$rotator/rules", $ruleBody, $all)['rules'][0]['id'];
        $goal = self::make('/goals', ['scope' => 'account', 'definition' => ['name' => 'Signup', 'trigger' => ['event' => 'signup']]], $all)['goal_id'];
        $entry = self::make("/users/$user/click-filter/entries", ['address' => '10.0.0.0/8', 'action' => 'filter', 'note' => 'office'], $all)['entry_id'];
        $me = "served$user (#$user)";

        // method, path, body => name in the title, what the path names besides, [field => [now, after]]
        $kinds = [
            ['PUT', "/ppc-networks/$source/variables/$variable", ['name' => 'Site'], 'Placement', ["Search (#$source)"], ['name' => ['Placement', 'Site']]],
            ['DELETE', "/ppc-networks/$source/variables/$variable", null, 'Placement', ["Search (#$source)"], []],
            ['PUT', "/ppc-accounts/$account/pixels/$pixel", ['pixel_code' => 'https://other.example/'], null, ["Main account (#$account)"], ['pixel_code' => ['https://pixel.example/', 'https://other.example/']]],
            ['PUT', "/rotators/$rotator/rules/$rule", ['rule_name' => 'USA'], 'US', ["Geo split (#$rotator)"], ['rule_name' => ['US', 'USA']]],
            ['POST', "/rotators/$rotator/rules", ['rule_name' => 'CA'] + $ruleBody, 'Geo split', [], ['rule_name' => [null, 'CA']]],
            ['DELETE', "/rotators/$rotator/rules/$rule", null, 'US', ["Geo split (#$rotator)"], []],
            ['PUT', "/goals/$goal/campaigns/$campaign", ['payout' => '4.00'], 'Signup', ["Spring offer (#$campaign)"],
                ['payout' => [null, '4.00'], 'payable' => [null, 'yes'], 'notify_traffic_source' => [null, 'yes']]],
            ['POST', "/users/$user/roles", ['role_id' => 3], "served$user", [], ['role_id' => [null, 'Campaign manager (#3)']]],
            ['DELETE', "/users/$user/roles/1", null, "served$user", ['Super user (#1)'], []],
            ['PUT', "/users/$user/preferences", ['user_pref_limit' => 25], null, [$me], ['user_pref_limit' => ['50', '25']]],
            ['PUT', "/users/$user/click-filter", ['repeat_window' => '7d'], null, [$me], ['repeat_window' => ['24h', '7d']]],
            ['PUT', "/users/$user/click-filter/entries/$entry", ['note' => 'home'], '10.0.0.0/8', [$me], ['note' => ['office', 'home']]],
            ['DELETE', "/users/$user/click-filter/entries/$entry", null, '10.0.0.0/8', [$me], []],
        ];
        foreach ($kinds as [$method, $path, $body, $name, $about, $rows]) {
            $what = "$method $path";
            $id = self::stage($method, $path, $body, $all);
            $review = self::review($id, $all);
            self::assertSame(['read', $name, $about], [
                $review['review']['record_state'], $review['review']['record_name'], array_column($review['review']['about'], 'value'),
            ], $what . ' ' . json_encode($review['review']));
            $said = self::rows($review);
            foreach ($rows as $field => $values) {
                self::assertTrue($said[$field]['old_known'], "$what $field");
                self::assertSame($values, [$said[$field]['old'], $said[$field]['new']], "$what $field");
            }
            if ($method === 'DELETE') {
                self::assertNotSame([], $review['review']['removed'], $what);
            }
            self::assertSame($review['shown'], self::review($id, $all)['shown'], $what . ' reads the same twice');
        }

        // A split test starts over where the write can move visitors, and is not said to where it cannot.
        $page = self::make('/landing-pages', ['landing_page_nickname' => 'Page', 'landing_page_url' => 'https://lp.example/', 'aff_campaign_id' => $campaign], $all)['landing_page_id'];
        foreach (
            [
            ["/rotators/$rotator/rules/$rule", ['rule_name' => 'USA'], false], ["/rotators/$rotator/rules/$rule", ['status' => 0], true],
            ["/rotators/$rotator/rules", ['rules' => [['id' => $rule] + $ruleBody]], true], ["/rotators/$rotator", ['name' => 'Geo'], false],
            ["/campaigns/$campaign", ['aff_campaign_name' => 'Summer'], false], ["/campaigns/$campaign", ['aff_campaign_url' => 'https://moved.example/'], true],
            ["/landing-pages/$page", ['landing_page_nickname' => 'P'], false], ["/landing-pages/$page", ['landing_page_url' => 'https://moved.example/'], true],
            ] as [$path, $body, $over]
        ) {
            $note = (string) self::review(self::stage('PUT', $path, $body, $all), $all)['review']['note'];
            self::assertSame($over ? 1 : 0, preg_match('/starts? (its split test )?over/', $note), $path . ' ' . json_encode($body) . ' ' . $note);
        }

        // An untracked goal's terms are read from the goal's list of campaigns, not from the goal.
        self::api('PUT', "/goals/$goal/campaigns/$campaign", $all, ['payable' => false, 'notify_traffic_source' => false]);
        $terms = self::rows(self::review(self::stage('PUT', "/goals/$goal/campaigns/$campaign", ['payout' => '4.00'], $all), $all));
        self::assertSame(['no', 'yes'], [$terms['payable']['old'], $terms['payable']['new']], 'what the write sets unasked is said');
        $detach = self::review(self::stage('DELETE', "/goals/$goal/campaigns/$campaign", null, $all), $all)['review'];
        self::assertStringContainsString('stops counting on campaign', (string) $detach['note']);
        self::assertSame(['Signup', ["Spring offer (#$campaign)"]], [$detach['record_name'], array_column($detach['about'], 'value')]);
    }

    /** Every field an apply changed was in the review it was approved by. */
    public function testAnExtensionIsShownAsItWouldStandAndApproved(): void
    {
        $extension = '/extensions/' . ManifestFixture::ID;
        $admin = self::key(self::ADMIN, 'read,write,extensions:write', 'Admin');
        $package = static fn (string $version): array => ['manifest' => ManifestFixture::json(['version' => $version]), 'acknowledge_unsigned' => true];
        $approve = static function (string $id) use ($admin): void {
            $review = self::review($id, $admin);
            self::assertNull($review['review']['refused']);
            [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", $admin, ['shown' => $review['shown']]);
            self::assertSame(200, $status, $raw . self::serverLog());
        };

        $install = self::stage('POST', '/extensions', $package('1.0.0') + ['grant' => ['reports:read']], $admin);
        $review = self::review($install, $admin);
        self::assertSame(['Install', 'extension', 'Partner Analytics', null], [
            $review['review']['action'], $review['review']['noun'], $review['review']['record_name'], $review['review']['refused'],
        ]);
        self::assertStringContainsString('Example Hosting', self::rows($review)['manifest']['new']);
        self::assertStringContainsString('reports:read', self::rows($review)['granted']['new']);
        $approve($install);
        $again = self::stage('POST', '/extensions', $package('1.0.0') + ['grant' => ['reports:read']], $admin);
        self::assertStringContainsString('already installed', (string) self::review($again, $admin)['review']['refused']);

        $upgrade = self::stage('POST', $extension . '/upgrade', $package('1.1.0'), $admin);
        $version = self::rows(self::review($upgrade, $admin))['version'];
        self::assertSame(['1.0.0', '1.1.0', false], [$version['old'], $version['new'], $version['sent']]);
        $approve($upgrade);
        $back = self::stage('POST', $extension . '/rollback', [], $admin);
        $version = self::rows(self::review($back, $admin))['version'];
        self::assertSame(['1.1.0', '1.0.0'], [$version['old'], $version['new']]);
        $approve($back);

        $off = self::stage('POST', $extension . '/deactivate', [], $admin);
        self::assertStringContainsString('not active', (string) self::review($off, $admin)['review']['refused']);

        $gone = self::review(self::stage('DELETE', $extension, null, $admin), $admin)['review'];
        self::assertSame(['Uninstall', 'Partner Analytics', 'read'], [$gone['action'], $gone['record_name'], $gone['record_state']]);
        self::assertStringContainsString('its service is told', (string) $gone['note']);
        self::assertContains('granted', array_column($gone['removed'], 'field'));
    }

    public function testNothingIsAppliedThatWasNotShown(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::OWNER);
        $all = self::key(self::OWNER, null, 'Everything');
        $campaign = self::CAMPAIGN;
        $source = self::make('/ppc-networks', ['ppc_network_name' => 'Search'], $all)['ppc_network_id'];
        $account = self::make('/ppc-accounts', ['ppc_network_id' => $source, 'ppc_account_name' => 'Main'], $all)['ppc_account_id'];
        $page = self::make('/landing-pages', ['landing_page_nickname' => 'Page', 'landing_page_url' => 'https://lp.example/',
            'aff_campaign_id' => $campaign, 'landing_page_type' => 0], $all)['landing_page_id'];
        $link = self::make('/trackers', ['aff_campaign_id' => $campaign, 'ppc_account_id' => $account, 'click_cpc' => '0.50'], $all)['tracker_id'];
        $rotator = self::make('/rotators', ['name' => 'Geo split', 'default_url' => 'https://d.example/'], $all)['id'];
        $writes = [
            [
                "/campaigns/$campaign",
                [
                    'aff_campaign_payout' => '7.5',
                    'aff_campaign_currency' => 'EUR',
                    'aff_campaign_foreign_payout' => '6.9',
                ],
            ],
            ["/ppc-accounts/$account", ['ppc_account_name' => 'Other']],
            ["/landing-pages/$page", ['landing_page_type' => 1]],
            ["/trackers/$link", ['click_cpa' => '3']],
            ["/trackers/$link", ['click_cpc' => '0.4']],
            ["/trackers/$link", ['click_cpa' => 0]],
            ["/trackers/$link", ['click_cpc' => '0.4']],
            ["/rotators/$rotator", ['default_campaign' => $campaign]],
            ["/rotators/$rotator", ['default_lp' => $page]],
            ["/rotators/$rotator", ['default_url' => 'https://e.example/']],
            ['/users/' . self::OWNER, ['user_fname' => 'Ann']],
            ['/users/' . self::OWNER . '/preferences', ['user_pref_limit' => 25]],
            ['/users/' . self::OWNER . '/click-filter', ['repeat_window' => '7d']],
        ];
        $monetized = self::make('/rotators', ['name' => 'Monetized'], $all)['id'];
        self::q("UPDATE 202_rotators SET auto_monetizer = 'true' WHERE id = $monetized");
        $writes[] = ["/rotators/$monetized", ['name' => 'Renamed', 'default_url' => '']];
        $writes[] = ["/rotators/$monetized", ['default_url' => 'https://e.example/']];
        foreach ($writes as [$path, $body]) {
            $what = $path . ' ' . json_encode($body);
            $before = self::api('GET', $path, $all)[1]['data'];
            $id = self::stage('PUT', $path, $body, $all);
            $review = self::review($id, $all);
            [$status, , $raw] = self::api('POST', "/staged-changes/$id/apply", $all, ['shown' => $review['shown']]);
            self::assertSame(200, $status, $what . $raw . self::serverLog());
            $changed = [];
            foreach (self::api('GET', $path, $all)[1]['data'] as $field => $value) {
                if ($value !== $before[$field] && !in_array($field, ['version', 'etag'], true)) {
                    $changed[] = $field;
                }
            }
            self::assertNotSame([], $changed, $what);
            self::assertSame([], array_values(array_diff($changed, array_keys(self::rows($review)))), $what . ' changed what it did not show');
            $emptied = array_keys(array_filter(self::rows($review), static fn (array $row): bool => $row['old'] !== null && $row['new'] === null));
            self::assertSame([], array_values(array_diff($emptied, $changed)), $what . ' showed as emptied what it left');
        }
        $id = self::stage('PUT', "/rotators/$rotator", ['default_campaign' => $campaign], $all);
        self::assertSame("Spring offer (#$campaign)", self::rows(self::review($id, $all))['default_campaign']['new']);
    }

    public function testADeleteThatOnlyNamesWhatItDoesIsStillSaid(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::OWNER);
        $all = self::key(self::OWNER, null, 'Everything');
        self::q('DELETE FROM 202_app_registrations WHERE user_id = ' . self::OWNER);
        try {
            $app = self::make('/apps', ['platform' => 'ios', 'app_key' => '3961396139', 'app_name' => 'Fitness'], $all)['registration_id'];
            $also = array_column(self::review(self::stage('DELETE', "/apps/$app", null, $all), $all)['review']['also'], null, 'what');
        } finally {
            self::q('DELETE FROM 202_app_registrations WHERE user_id = ' . self::OWNER);
        }
        self::assertSame([null, 'removed'], [$also['app skan encodings']['count'], $also['app skan encodings']['effect']]);
        self::assertStringContainsString('archive', (string) $also['goals']['effect']);

        $user = self::review(self::stage('DELETE', '/users/' . self::OTHER, null, $all), $all)['review']['also'];
        self::assertContains('api keys', array_merge(...array_column($user, 'names')), 'what goes with a user');

        $goal = fn (string $name, array $more = []): int => (int) self::make('/goals', ['scope' => 'account',
            'definition' => ['name' => $name, 'trigger' => ['event' => 'signup']] + $more], $all)['goal_id'];
        $first = $goal('Signup');
        $free = self::review(self::stage('DELETE', "/goals/$first", null, $all), $all)['review'];
        self::assertStringContainsString('conversions are kept', (string) $free['note']);
        self::assertStringNotContainsString('refused', (string) $free['note']);
        $second = $goal('Paid', ['after' => [$first]]);
        self::assertStringContainsString(
            "refused for as long as these use it: dependents $second.",
            (string) self::review(self::stage('DELETE', "/goals/$first", null, $all), $all)['review']['note']
        );
    }

    public function testDeletingTheDefaultModelIsSaidToBeRefused(): void
    {
        self::q('UPDATE 202_user_role SET role_id = 1 WHERE user_id = ' . self::OWNER);
        $all = self::key(self::OWNER, null, 'Everything');
        $made = [];
        try {
            foreach (['First' => true, 'Second' => false] as $name => $default) {
                $made[$name] = (int) self::make('/attribution/models', ['model_name' => $name, 'model_type' => 'linear', 'is_default' => $default], $all)['model_id'];
            }
            $id = self::stage('DELETE', '/attribution/models/' . $made['First'], null, $all);
            $first = self::review($id, $all);
            self::assertStringContainsString('It is refused as things are: This is the default model', (string) $first['review']['note']);
            self::assertSame(409, self::api('POST', "/staged-changes/$id/apply", $all, ['shown' => $first['shown']])[0]);
            $id = self::stage('DELETE', '/attribution/models/' . $made['Second'], null, $all);
            $second = self::review($id, $all);
            self::assertStringNotContainsString('refused', (string) $second['review']['note']);
            self::assertSame(200, self::api('POST', "/staged-changes/$id/apply", $all, ['shown' => $second['shown']])[0]);
        } finally {
            self::q('DELETE FROM 202_attribution_models WHERE user_id = ' . self::OWNER);
        }
    }

    public function testAProposalDecidedBeforeItsNoticeIsNotCounted(): void
    {
        $waiting = static fn (): array => array_map(intval(...), (array) self::requireScratch()
            ->query('SELECT waiting, waiting_since > 0 FROM 202_proposal_notices WHERE user_id = ' . self::OWNER)->fetch_row());
        self::q('INSERT INTO 202_proposal_notices (user_id, enabled) VALUES (' . self::OWNER . ', 1)');
        $path = '/campaigns/' . self::CAMPAIGN;
        $first = self::stage('PUT', $path, ['aff_campaign_payout' => '12.00']);
        $second = self::stage('PUT', $path, ['aff_campaign_payout' => '13.00']);
        self::assertSame([2, 1], $waiting());
        self::assertSame(200, self::api('POST', "/staged-changes/$first/apply", self::$writer, [])[0]);
        self::assertSame([1, 1], $waiting());
        self::assertSame(200, self::api('POST', "/staged-changes/$second/discard", self::$writer, [])[0]);
        self::assertSame([0, 0], $waiting());
    }

    public function testWhoMayReadAReview(): void
    {
        $id = self::stage('PUT', '/campaigns/' . self::CAMPAIGN, ['aff_campaign_payout' => '12.00']);
        [$status] = self::api('GET', "/staged-changes/$id/review", self::key(self::OTHER, null, null));
        self::assertSame(403, $status, 'another user');
        [$status] = self::api('GET', "/staged-changes/$id/review", self::key(self::OWNER, 'staged-changes:read,trackers:read', null));
        self::assertSame(404, $status, 'a key that may not read campaigns');
        $admin = self::review($id, self::key(self::ADMIN, null, null));
        self::assertSame('Spring offer', $admin['review']['record_name'], 'an admin reads it in the proposer\'s account');
    }
}
