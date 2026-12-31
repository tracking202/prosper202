<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackAuth;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Conversion\PostbackAuth\SavedPostback;
use Prosper202\Conversion\PostbackAuth\SavedPostbackProblem;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\InboundLog;

/**
 * Saved postbacks (PB8S): the store, the gate's choice between a saved
 * postback and the account's setting, each endpoint run as the web server
 * runs it, the dated switch per postback, and "apply to all".
 *
 * @group integration
 */
final class SavedPostbackIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const A = 990311;
    private const B = 990312;
    private const NOW = 1_800_000_000;
    private const DAY = 86400;
    private const CAMPAIGN = [self::A => 9031101, self::B => 9031201];
    private const CLICK = [self::A => 99031111, self::B => 99031211];
    private const CLICK_TABLES = ['202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_click_latest_visits',
        '202_conversion_logs', '202_dataengine'];
    private const ENDPOINTS = ['pb', 'gpb', 'px', 'gpx', 'upx'];

    private static int $tx = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        foreach (self::CAMPAIGN as $user => $id) {
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $id, aff_campaign_id_public = $id,"
                . " user_id = $user, aff_network_id = 0, aff_campaign_name = 'saved $user',"
                . " aff_campaign_url = 'https://shop.example/?s=[[subid]]', aff_campaign_payout = 5.00,"
                . " aff_campaign_foreign_payout = 5.00, aff_campaign_time = 0, payout_mode = 'accumulate'");
            $click = self::CLICK[$user];
            $columns = "click_id = $click, user_id = $user, aff_campaign_id = $id, landing_page_id = 0, ppc_account_id = 0,"
                . ' click_cpc = 0.10, click_payout = 5.00, click_lead = 0, click_time = ' . (self::NOW - 600);
            self::q("INSERT INTO 202_clicks SET $columns, rotator_id = 0, rule_id = 0");
            self::q("INSERT INTO 202_clicks_spy SET $columns");
            self::q("INSERT INTO 202_clicks_tracking SET click_id = $click, c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0");
            LatestVisit::refresh(new Connection(self::$db), $click);
        }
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
        $users = self::A . ',' . self::B;
        foreach (['202_postback_auth', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events',
            '202_inbound_log', '202_inbound_log_prune'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
        self::forgetConversions();
    }

    private static function forgetConversions(): void
    {
        $clicks = implode(',', self::CLICK);
        self::q("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id IN ($clicks))");
        self::q("DELETE FROM 202_conversion_logs WHERE click_id IN ($clicks)");
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("UPDATE $table SET click_lead = 0, click_payout = 5.00 WHERE click_id IN ($clicks)");
        }
    }

    private static function cleanUp(): void
    {
        $clicks = implode(',', self::CLICK);
        self::$db->query("DELETE FROM 202_attribution_pending WHERE conv_id IN (SELECT conv_id FROM 202_conversion_logs WHERE click_id IN ($clicks))");
        foreach (self::CLICK_TABLES as $table) {
            self::$db->query("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        $users = self::A . ',' . self::B;
        foreach (['202_aff_campaigns', '202_postback_auth', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events',
            '202_revenue_events', '202_dirty_hours', '202_inbound_log', '202_inbound_log_prune'] as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function store(): SavedPostbackStore
    {
        return new SavedPostbackStore(new Connection(self::$db));
    }

    private static function account(): PostbackAuthStore
    {
        return new PostbackAuthStore(new Connection(self::$db));
    }

    private static function gate(): PostbackAuthGate
    {
        return PostbackAuthGate::forConnection(new Connection(self::$db));
    }

    private static function make(string $name, ?PostbackAuthMode $mode = null, int $user = self::B, ?int $now = null): SavedPostback
    {
        return self::store()->create($user, $name, $mode, $user, 'page', $now ?? time());
    }

    /** @return array{0: string, 1: string} its token and signing secret */
    private static function credentials(SavedPostback $p, ?int $now = null): array
    {
        $settings = self::store()->settings($p, PostbackCredential::cases(), $now ?? time());

        return [(string) $settings->token, (string) $settings->secret];
    }

    // ── the store ────────────────────────────────────────────────────────

    public function testEachPostbackHasItsOwnIdModeAndSealedCredentials(): void
    {
        self::account()->setMode(self::B, PostbackAuthMode::SIGNED, time());
        $one = self::make('Network one');
        $two = self::make('Network two', PostbackAuthMode::TOKEN);
        self::assertSame([PostbackAuthMode::SIGNED, false], [$one->mode, $one->modeIsOwn], 'the account setting is its default');
        self::assertSame([PostbackAuthMode::TOKEN, true], [$two->mode, $two->modeIsOwn]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{24}\z/', $one->publicId);
        self::assertNotSame($one->publicId, $two->publicId);

        $all = [...self::credentials($one), ...self::credentials($two)];
        self::assertCount(4, array_unique($all));
        $dump = '';
        foreach (['202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events'] as $table) {
            $dump .= json_encode(self::$db->query("SELECT * FROM $table WHERE user_id = " . self::B)->fetch_all(MYSQLI_ASSOC), JSON_THROW_ON_ERROR);
        }
        self::assertStringContainsString('postback_' . $one->id . '_signing_secret', $dump);
        foreach ($all as $value) {
            self::assertStringNotContainsString($value, $dump, 'stored only sealed');
        }

        // Another account's id is no id.
        self::assertNull(self::store()->find(self::A, $one->id));
        self::assertNull(self::store()->named(self::A, $one->publicId, time()));
        self::assertNull(self::store()->update(self::A, $one->id, 'mine now', PostbackAuthMode::OFF, time()));
        self::assertNull(self::store()->rotate(self::A, $one->id, PostbackCredential::TOKEN, 0, null, 'page', time()));
        self::assertFalse(self::store()->delete(self::A, $one->id, null, 'page', time()));
        self::assertSame(['Network one', PostbackAuthMode::SIGNED], [self::store()->find(self::B, $one->id)?->name, self::store()->find(self::B, $one->id)?->mode]);
    }

    public function testARotationMovesOneCredentialOfOnePostback(): void
    {
        $now = self::NOW;
        $one = self::make('One', null, self::B, $now);
        $two = self::make('Two', null, self::B, $now);
        [$token, $secret] = self::credentials($one, $now);
        $others = self::credentials($two, $now);
        $accounts = self::account()->ensureCredentials(self::B, $now);

        self::store()->rotate(self::B, $one->id, PostbackCredential::TOKEN, 3600, self::B, 'page', $now);
        [$newToken, $sameSecret] = self::credentials($one, $now);
        self::assertNotSame($token, $newToken);
        self::assertSame($secret, $sameSecret, 'the signing secret is not touched');
        self::assertSame($others, self::credentials($two, $now), 'nor the other postback');
        self::assertSame($accounts->token, self::account()->settings(self::B, null, $now)->token, 'nor the account\'s');
        $query = 'subid=1&p202_postback=' . $one->publicId . '&p202_token=';
        self::assertNull(self::gate()->check(self::B, 'gpb', $query . $token, $now + 3599), 'the old one works its grace');
        self::assertSame('token_wrong', self::gate()->check(self::B, 'gpb', $query . $token, $now + 3600)?->reason);
        self::assertNull(self::gate()->check(self::B, 'gpb', $query . $newToken, $now + 3600));

        self::store()->rotate(self::B, $one->id, PostbackCredential::SIGNING_SECRET, 0, self::B, 'page', $now);
        self::assertSame($newToken, self::credentials($one, $now)[0]);
        self::assertNotSame($secret, self::credentials($one, $now)[1]);
    }

    public function testANameIsOneToAHundredCharactersAndTakenOnce(): void
    {
        $one = self::make('  MaxBounty ');
        self::assertSame('MaxBounty', $one->name);
        foreach (['', "  \t", str_repeat('x', 101), "two\nlines", 'maxbounty'] as $bad) {
            try {
                self::make($bad);
                self::fail('made with the name ' . json_encode($bad));
            } catch (SavedPostbackProblem $problem) {
                self::assertSame('name', $problem->field);
            }
        }
        self::assertCount(1, self::store()->all(self::B));
        self::make('MaxBounty', null, self::A);
        self::assertSame('Maxbounty', self::store()->update(self::B, $one->id, 'Maxbounty', null, time())?->name, 'its own name in another case');
        $kept = static fn (): int => (int) self::$db->query("SELECT COUNT(*) FROM 202_integration_secrets WHERE user_id = " . self::B
            . " AND secret_name LIKE 'postback\\_{$one->id}\\_%'")->fetch_row()[0];
        self::assertSame(2, $kept());
        self::assertTrue(self::store()->delete(self::B, $one->id, null, 'page', time()));
        self::assertSame(0, $kept(), 'its token and signing secret are erased with it');
        self::assertSame('MaxBounty', self::make('MaxBounty')->name, 'a deleted one frees its name');
    }

    // ── which settings a request is held to ─────────────────────────────

    /**
     * A name that is not one of the account's live postbacks is refused with
     * the account at Not required, where no name at all is accepted.
     */
    public function testANameThatIsNotOneOfTheAccountsNeverFallsBackToItsSetting(): void
    {
        foreach ([self::A, self::B] as $user) {
            self::account()->setMode($user, PostbackAuthMode::OFF, time());
        }
        $mine = self::make('Mine', PostbackAuthMode::TOKEN);
        $theirs = self::make('Theirs', PostbackAuthMode::OFF, self::A);
        $gone = self::make('Gone', PostbackAuthMode::OFF);
        self::assertNull(self::gate()->check(self::B, 'gpb', 'subid=1&p202_postback=' . $gone->publicId, time()));
        self::store()->delete(self::B, $gone->id, self::B, 'page', time());
        $token = self::credentials($mine)[0];

        self::assertNull(self::gate()->check(self::B, 'gpb', 'subid=1', time()), 'the account accepts anything');
        $good = 'p202_postback=' . $mine->publicId;
        $cases = [
            'token_required' => [$good],
            'postback_unknown' => ['p202_postback=' . str_repeat('a', 24), 'p202_postback=' . $theirs->publicId,
                'p202_postback=' . $theirs->publicId . '&p202_token=' . self::credentials($theirs)[0]],
            'postback_deleted' => ['p202_postback=' . $gone->publicId],
            'postback_malformed' => ['p202_postback=', 'p202_postback', 'p202_postback=' . $mine->id, 'p202_postback=' . strtoupper(str_repeat('ab', 12)),
                'p202_postback=' . $mine->publicId . '%20', 'p202_postback=' . $mine->publicId . '%0a', 'p202_postback[]=' . $mine->publicId,
                'p202.postback=' . $mine->publicId, 'p202[postback=' . $mine->publicId, '+P202_Postback=' . $mine->publicId,
                'p202%5fpostback%5b0%5d=1', $good . '&' . $good, 'P202_POSTBACK=&' . $good, $good . '&p202_postback[]=1'],
        ];
        foreach ($cases as $reason => $queries) {
            foreach ($queries as $query) {
                self::assertSame($reason, self::gate()->check(self::B, 'gpb', 'subid=1&' . $query, time())?->reason, $query);
            }
        }
        // Its credentials do not make a bad name good.
        self::assertSame('postback_malformed', self::gate()->check(self::B, 'gpb', $good . '&' . $good . '&p202_token=' . $token, time())?->reason);
        self::assertSame('postback_malformed', self::gate()->check(self::B, 'gpb', 'subid=1', time(), ['p202_postback' => $mine->publicId])?->reason);
        self::assertNull(self::gate()->check(self::B, 'gpb', 'subid=1&P202_Postback=' . $mine->publicId . '&p202_token=' . $token, time()));
    }

    public function testAPostbackIsHeldToItsOwnCredentialsAndNotTheAccountsNorAnothers(): void
    {
        $now = time();
        $account = self::account()->ensureCredentials(self::B, $now);
        $one = self::make('One', PostbackAuthMode::TOKEN);
        $two = self::make('Two', PostbackAuthMode::SIGNED);
        [$token1, $secret1] = self::credentials($one);
        [$token2, $secret2] = self::credentials($two);
        $check = static fn (string $query): ?string => self::gate()->check(self::B, 'gpb', $query, $now)?->reason;
        $sign = static fn (?SavedPostback $p, string $secret): string => PostbackSignature::signedQuery('gpb',
            ['subid' => '1'] + ($p === null ? [] : ['p202_postback' => $p->publicId]), $secret, $now);

        $as1 = 'subid=1&p202_postback=' . $one->publicId;
        $as2 = 'subid=1&p202_postback=' . $two->publicId;
        self::assertNull($check($as1 . '&p202_token=' . $token1));
        self::assertNull($check($sign($one, $secret1)));
        foreach ([(string) $account->token, $token2] as $wrong) {
            self::assertSame('token_wrong', $check($as1 . '&p202_token=' . $wrong));
        }
        self::assertSame('signature_wrong', $check($sign($one, $secret2)));
        self::assertSame('signature_wrong', $check($sign($one, (string) $account->secret)));

        self::assertSame('signature_required', $check($as2));
        self::assertSame('signature_required', $check($as2 . '&p202_token=' . $token2));
        self::assertNull($check($sign($two, $secret2)));
        self::assertStringContainsString('This saved postback accepts only signed', (string) self::gate()->check(self::B, 'gpb', $as2, $now)?->message);

        // A saved postback's credentials are not the account's.
        self::assertSame('token_wrong', $check('subid=1&p202_token=' . $token1));
        self::assertSame('signature_wrong', $check($sign(null, $secret1)));
        self::assertNull($check('subid=1&p202_token=' . $account->token));
        // The name is signed with the rest: moving a signed request onto another postback breaks it.
        self::assertSame('signature_wrong', $check(str_replace($one->publicId, $two->publicId, $sign($one, $secret1))));
    }

    /** @return list<array{0: string}> */
    public static function endpoints(): array
    {
        return array_map(static fn (string $e): array => [$e], self::ENDPOINTS);
    }

    /** @dataProvider endpoints */
    public function testEveryEndpointHoldsARequestToThePostbackItNames(string $endpoint): void
    {
        self::account()->setMode(self::B, PostbackAuthMode::OFF, time());
        $token = self::make('Token one', PostbackAuthMode::TOKEN);
        $signed = self::make('Signed one', PostbackAuthMode::SIGNED);
        $theirs = self::make('Theirs', PostbackAuthMode::OFF, self::A);
        [$its, $secret] = self::credentials($signed);
        $refused = [
            ['p202_postback' => $token->publicId],
            ['p202_postback' => $token->publicId, 'p202_token' => $its],
            ['p202_postback' => $signed->publicId, 'p202_token' => $its],
            ['p202_postback' => $theirs->publicId],
            ['p202_postback' => 'x'],
        ];
        foreach ($refused as $extra) {
            [$status, $body] = self::hit($endpoint, http_build_query(self::query($endpoint) + $extra));
            self::assertSame($endpoint === 'gpx' ? 200 : 403, $status, json_encode($extra) . $body);
            self::assertSame(0, self::conversions(), json_encode($extra) . ' wrote nothing');
        }
        [, $body] = self::hit($endpoint, http_build_query(self::query($endpoint) + ['p202_postback' => $token->publicId, 'p202_token' => self::credentials($token)[0]]));
        self::assertSame(1, self::conversions(), $body);
        self::forgetConversions();
        [, $body] = self::hit($endpoint, PostbackSignature::signedQuery($endpoint, self::query($endpoint) + ['p202_postback' => $signed->publicId], $secret, time()));
        self::assertSame(1, self::conversions(), 'signed: ' . $body);
        self::forgetConversions();
        self::hit($endpoint, http_build_query(self::query($endpoint)));
        self::assertSame(1, self::conversions(), 'a URL naming none follows the account, at Not required');

        $kept = self::$db->query('SELECT postback_id, auth, outcome, fields FROM 202_inbound_log WHERE user_id = ' . self::B . ' ORDER BY inbound_id')
            ->fetch_all(MYSQLI_ASSOC);
        self::assertSame(
            [[$token->id, 'none'], [$token->id, 'invalid'], [$signed->id, 'token'], [0, 'invalid'], [0, 'invalid'],
                [$token->id, 'token'], [$signed->id, 'signed'], [null, 'none']],
            array_map(static fn (array $r): array => [$r['postback_id'] === null ? null : (int) $r['postback_id'], $r['auth']], $kept)
        );
        self::assertSame(array_fill(0, 5, 'unauthenticated'), array_slice(array_column($kept, 'outcome'), 0, 5));
        self::assertStringNotContainsString($its, implode('', array_column($kept, 'fields')), 'no token is kept');

        $rows = (new InboundLog(self::$db))->list(self::B, false);
        self::assertSame(['postback_id' => $signed->id, 'name' => 'Signed one', 'deleted' => false], $rows[1]['postback']);
        self::assertNull($rows[0]['postback']);
        self::assertSame(['postback_id' => null, 'name' => null, 'deleted' => false], $rows[4]['postback'], 'another account\'s is not named');
        self::assertCount(2, (new InboundLog(self::$db))->list(self::B, false, ['postback_id' => $signed->id]));
    }

    /** What a conversion is recorded as confirmed by: the named postback's own credentials, whatever its mode. */
    public function testAConversionIsConfirmedByTheCredentialsOfThePostbackItNames(): void
    {
        $accounts = (string) self::account()->ensureCredentials(self::B, time())->token;
        foreach ([PostbackAuthMode::OFF, PostbackAuthMode::TOKEN] as $mode) {
            $p = self::make('Confirms ' . $mode->value, $mode);
            [$token] = self::credentials($p);
            $by = static fn (string $query): ConfirmedBy => ConfirmedBy::ofPostbackRequest(new Connection(self::$db), self::B, 'gpb', $query, time());
            $named = 'subid=1&p202_postback=' . $p->publicId;
            self::assertSame(ConfirmedBy::TOKEN, $by("$named&p202_token=$token"), $mode->value);
            self::assertSame(ConfirmedBy::NOTHING, $by($named), $mode->value);
            self::assertSame(ConfirmedBy::NOTHING, $by("$named&p202_token=$accounts"), 'the account\'s token is not this postback\'s');
            self::assertSame(ConfirmedBy::NOTHING, $by("subid=1&p202_token=$token"), 'nor this postback\'s the account\'s');
        }
    }

    public function testAPostbackNamedInAFormBodyIsRefusedNotReadAsNone(): void
    {
        self::account()->setMode(self::B, PostbackAuthMode::OFF, time());
        $one = self::make('One', PostbackAuthMode::TOKEN);
        [$status, $body] = self::hit('gpb', '', ['subid' => (string) self::CLICK[self::B], 'p202_postback' => $one->publicId]);
        self::assertSame(403, $status, $body);
        self::assertStringContainsString('belongs in the URL', $body);
        self::assertSame(0, self::conversions());
        [$status, $body] = self::hit('gpb', 'p202_postback=' . $one->publicId . '&p202_token=' . self::credentials($one)[0], ['subid' => (string) self::CLICK[self::B]]);
        self::assertContains($status, [200, 202], $body);
        self::assertSame(1, self::conversions(), 'named in the URL, its values in the body');
    }

    public function testACredentialThatDoesNotOpenRefusesUntilARotationReplacesIt(): void
    {
        self::account()->setMode(self::B, PostbackAuthMode::OFF, time());
        $one = self::make('One', PostbackAuthMode::TOKEN);
        $token = self::credentials($one)[0];
        self::q("UPDATE 202_integration_secrets SET sealed = 'v1.AAAA' WHERE user_id = " . self::B . " AND secret_name = 'postback_{$one->id}_token'");
        [$status, $body] = self::hit('gpb', http_build_query(self::query('gpb') + ['p202_postback' => $one->publicId, 'p202_token' => $token]));
        self::assertSame(500, $status, $body);
        self::assertStringNotContainsString($token, $body);
        self::assertSame(0, self::conversions());
        $shown = self::store()->shown($one, time());
        self::assertSame([PostbackCredential::TOKEN], $shown['unreadable']);
        self::assertNull($shown['settings']->token);
        self::assertNotNull($shown['settings']->secret);

        self::store()->rotate(self::B, $one->id, PostbackCredential::TOKEN, 3600, self::B, 'page', time());
        self::assertSame([], self::store()->shown($one, time())['unreadable']);
        [$status, $body] = self::hit('gpb', http_build_query(self::query('gpb') + ['p202_postback' => $one->publicId, 'p202_token' => self::credentials($one)[0]]));
        self::assertContains($status, [200, 202], $body);
        self::assertSame(1, self::conversions());
    }

    // ── the dated switch ─────────────────────────────────────────────────

    /** An account the 1.9.80 rung dated, whose token is due at $from. */
    private static function dated(int $user, int $from): void
    {
        self::q("INSERT INTO 202_postback_auth SET user_id = $user, auth_mode = 'off', updated_at = 0, token_required_from = $from,"
            . ' switch_evidence_from = ' . ($from - PostbackAuthStore::SWITCH_DAYS * self::DAY));
    }

    private static function arrived(?int $postbackId, string $auth, int $at): void
    {
        $entry = new \Prosper202\InboundLog\Entry('gpb', 'GET', 200, 'unknown_click', 'x', self::B, null, null, null, [], $auth, null, $postbackId);
        self::assertTrue((new InboundLog(self::$db))->append($entry, $at));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function scheduledLookups(): iterable
    {
        foreach (['list', 'get', 'readiness', 'postback-code'] as $lookup) {
            yield "$lookup eligible" => [$lookup, false];
            yield "$lookup held" => [$lookup, true];
        }
    }

    /** @dataProvider scheduledLookups */
    public function testLookupCanReadTheStoredPostbackWithoutAdvancingItsSwitch(string $lookup, bool $held): void
    {
        $now = time();
        self::dated(self::B, $now);
        $postback = self::make('Network', null, self::B, $now - 20 * self::DAY);
        self::arrived($postback->id, $held ? 'none' : 'token', $now - self::DAY);
        $snapshot = static fn () => self::$db->query(
            'SELECT * FROM 202_saved_postbacks WHERE postback_id = ' . $postback->id
        )->fetch_assoc();
        $before = $snapshot();
        $controller = new \Api\V3\Controllers\SavedPostbacksController(self::$db, self::B);
        $read = static fn () => match ($lookup) {
            'list' => $controller->list($now)['data'][0],
            'get' => $controller->get($postback->id, $now)['data'],
            'readiness' => $controller->readiness($postback->id, $now)['data'],
            'postback-code' => (new \Api\V3\Controllers\SetupCodeController(self::$db, self::B))
                ->postbackCode(['postback_id' => (string) $postback->id], null, true)['data'],
        };
        $server = $_SERVER;
        try {
            $_SERVER['HTTP_HOST'] = 'tracker.example.com';
            $_SERVER['HTTP_X_P202_SKIP_INITIALIZATION'] = '1';
            $data = $read();
            self::assertSame($before, $snapshot(), 'Reading the stored mode must not run a scheduled switch');
            self::assertSame('off', $data['mode'] ?? $data['postback_auth_mode']);
            self::assertSame($postback->id, $data['postback_id']);
            if ($lookup === 'postback-code') {
                [$token] = self::credentials($postback);
                self::assertSame($token, $data['postback_token']);
                $url = $data['simple']['postback_url'];
                self::assertStringContainsString('p202_postback=' . $postback->publicId, $url);
                self::assertStringContainsString('p202_token=' . $token, $url);
            }

            unset($_SERVER['HTTP_X_P202_SKIP_INITIALIZATION']);
            $ordinary = $read();
            self::assertSame($held ? 'off' : 'token', $ordinary['mode'] ?? $ordinary['postback_auth_mode']);
            self::assertNotNull($snapshot()['switch_checked_at']);
        } finally {
            $_SERVER = $server;
        }
    }

    public function testEachPostbackSwitchesOnItsOwnRequestsAndTheAccountOnThoseNamingNone(): void
    {
        $from = self::NOW;
        self::dated(self::B, $from);
        $clean = self::make('Clean', null, self::B, $from - 20 * self::DAY);
        $loose = self::make('Loose', null, self::B, $from - 20 * self::DAY);
        $chosen = self::make('Chosen', PostbackAuthMode::OFF, self::B, $from - 20 * self::DAY);
        $young = self::make('Young', null, self::B, $from - 2 * self::DAY);
        self::assertSame([PostbackAuthMode::OFF, $from], [$clean->mode, $clean->tokenRequiredFrom], 'it takes the account\'s date with its mode');
        self::assertNull($chosen->tokenRequiredFrom);
        self::arrived($clean->id, 'token', $from - self::DAY);
        self::arrived($loose->id, 'none', $from - self::DAY);
        self::arrived($young->id, 'token', $from - self::DAY);

        $mode = static fn (SavedPostback $p, int $at): ?PostbackAuthMode => self::store()->find(self::B, $p->id, $at)?->mode;
        self::assertSame(PostbackAuthMode::OFF, $mode($clean, $from - 1));
        self::assertSame(PostbackAuthMode::TOKEN, $mode($clean, $from), 'every request that named it carried its token');
        self::assertSame(PostbackAuthMode::OFF, $mode($loose, $from), 'held: one came without');
        self::assertSame(PostbackAuthMode::OFF, $mode($young, $from), 'held: too young to have a window of evidence');
        self::assertSame(PostbackAuthMode::OFF, $mode($chosen, $from + 400 * self::DAY), 'chosen, so never switched');
        self::assertSame(PostbackAuthMode::TOKEN, self::account()->mode(self::B, $from), 'a saved postback\'s requests do not hold the account\'s switch');
        self::assertSame('token_required_since_switch',
            self::gate()->check(self::B, 'gpb', 'subid=1&p202_postback=' . $clean->publicId, $from + 1)?->reason);

        self::assertSame(PostbackAuthMode::OFF, $mode($loose, $from + PostbackAuthStore::RECHECK_SECONDS - 1));
        $later = $from - self::DAY + PostbackAuthStore::HOLD_WINDOW_DAYS * self::DAY + 1;
        self::assertSame(PostbackAuthMode::TOKEN, $mode($loose, $later), 'once its week holds none');
        self::assertSame(PostbackAuthMode::TOKEN, $mode($young, $later));
    }

    public function testTheAccountsSwitchIsHeldByRequestsNamingNoneAndByUnreadOnesForAPostback(): void
    {
        $from = self::NOW;
        self::dated(self::B, $from);
        $one = self::make('One', null, self::B, $from - 20 * self::DAY);
        self::arrived(null, 'none', $from - self::DAY);
        self::arrived(0, '', $from - self::DAY);
        self::assertSame(PostbackAuthMode::OFF, self::account()->mode(self::B, $from));
        self::assertSame(PostbackAuthMode::OFF, self::store()->find(self::B, $one->id, $from)?->mode, 'one could not be read: it may have been this one');
        self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::B . ' AND postback_id = 0');
        self::arrived(0, 'invalid', $from - self::DAY);
        self::assertSame(PostbackAuthMode::TOKEN, self::store()->find(self::B, $one->id, $from + PostbackAuthStore::RECHECK_SECONDS)?->mode,
            'a request naming a postback that is not here is not this one\'s');
    }

    public function testReadinessIsReadPerPostback(): void
    {
        self::account()->setMode(self::B, PostbackAuthMode::OFF, self::NOW - 30 * self::DAY);
        $one = self::make('One', null, self::B, self::NOW - self::DAY);
        self::arrived($one->id, 'token', self::NOW - 60);
        self::arrived(null, 'none', self::NOW - 60);
        $readiness = new PostbackAuthReadiness(new Connection(self::$db));
        $its = $readiness->forPostback($one, self::NOW);
        self::assertSame([1, 0, 1, true], [$its['requests'], $its['without_credentials'], $its['token_only'], $its['safe_to_require_token']]);
        $account = $readiness->forAccount(self::B, self::NOW);
        self::assertSame([1, 1, 0, false], [$account['requests'], $account['without_credentials'], $account['token_only'], $account['safe_to_require_token']]);
    }

    // ── apply to all ─────────────────────────────────────────────────────

    public function testApplyToAllLeavesTheOnesSetIndividuallyAndNamesThem(): void
    {
        $now = time();
        $follows = self::make('Follows');
        $own = self::make('Own', PostbackAuthMode::OFF);
        $same = self::make('Same', PostbackAuthMode::SIGNED);
        $theirs = self::make('Theirs', null, self::A);
        self::account()->setMode(self::B, PostbackAuthMode::SIGNED, $now);
        $ids = static fn (array $list): array => array_map(static fn (SavedPostback $p): int => $p->id, $list);
        $modes = static fn (): array => array_map(static fn (SavedPostback $p): array => [$p->mode->value, $p->modeIsOwn], self::store()->all(self::B));
        $before = $modes();
        self::assertSame([['token', false], ['off', true], ['signed', true]], $before, 'the account\'s change moved none of them');

        $preview = self::store()->applyAccountMode(self::B, [], true, $now);
        self::assertSame($before, $modes(), 'a preview writes nothing');
        $done = self::store()->applyAccountMode(self::B, [], false, $now);
        foreach ([$preview, $done] as $plan) {
            self::assertSame([[$follows->id], [$own->id], [$same->id]], [$ids($plan['changed']), $ids($plan['leftAlone']), $ids($plan['already'])]);
        }
        self::assertSame([['signed', false], ['off', true], ['signed', true]], $modes());

        try {
            self::store()->applyAccountMode(self::B, [$own->id, $theirs->id], false, $now);
            self::fail('another account\'s postback was taken');
        } catch (SavedPostbackProblem $problem) {
            self::assertSame('override_ids', $problem->field);
        }
        self::assertSame(['off', true], $modes()[1], 'nothing changed');
        $done = self::store()->applyAccountMode(self::B, [$own->id], false, $now);
        self::assertSame([[$own->id], []], [$ids($done['changed']), $ids($done['leftAlone'])]);
        self::assertSame(['signed', false], $modes()[1], 'named, so changed, and it follows the account again');
        $done = self::store()->applyAccountMode(self::B, [$same->id], false, $now);
        self::assertSame([$same->id], $ids($done['changed']));
        self::assertSame(['signed', false], $modes()[2], 'named with the account\'s mode already: it follows the account from now on');
        self::assertSame(PostbackAuthMode::TOKEN, self::store()->find(self::A, $theirs->id)?->mode);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, string> what each endpoint names account B's click by */
    private static function query(string $endpoint): array
    {
        $click = (string) self::CLICK[self::B];
        $txid = ['txid' => 'saved-' . ++self::$tx . '-' . bin2hex(random_bytes(3))];

        return match ($endpoint) {
            'px' => ['acip' => (string) self::CAMPAIGN[self::B]],
            'pb' => ['acip' => (string) self::CAMPAIGN[self::B], 'subid' => $click] + $txid,
            default => ['subid' => $click] + $txid,
        };
    }

    private static function conversions(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = ' . self::CLICK[self::B])->fetch_row()[0];
    }

    /**
     * @param array<string, string> $form
     * @return array{0: int, 1: string}
     */
    private static function hit(string $endpoint, string $query, array $form = []): array
    {
        $env = getenv() + [];
        $env['P202_TEST_QUERY'] = $query;
        $env['P202_TEST_FORM'] = http_build_query($form);
        $env['P202_TEST_COOKIES'] = $endpoint === 'px' ? json_encode(['tracking202subid' => (string) self::CLICK[self::B]], JSON_THROW_ON_ERROR) : '{}';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/../../StaticEndpoint/fixtures/postback-endpoint-runner.php', $endpoint],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertMatchesRegularExpression('/\ASTATUS \d{3}\n/', $out, $err);
        foreach (self::store()->all(self::B) as $postback) {
            foreach (self::store()->shown($postback, time())['settings']->validTokens(time()) as $token) {
                self::assertStringNotContainsString($token, $err, 'no token in the server log');
            }
        }

        return [(int) substr($out, 7, 3), substr($out, 11)];
    }
}
