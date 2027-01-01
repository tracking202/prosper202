<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Identity\CustomerId;
use Prosper202\Ltv\MysqlPersonalizationRepository;
use Tests\Support\FakeMysqliConnection;

/**
 * Personalization token semantics: mint stores only a hash, redemption is
 * allowlist-driven, sealed snapshots replay verbatim, expiry and malformed
 * input return the uniform empty payload. Uses the shared fake connection.
 */
final class PersonalizationTest extends TestCase
{
    private const LINK_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HASH_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** The account's signature of a ref, as the operator's server computes it. */
    private static function sig(string $ref, string $type = 'custom', string $key = self::LINK_KEY): string
    {
        return CustomerId::sign($key, (string) CustomerId::canonical($ref, $type));
    }

    private static function withKeys(FakeMysqliConnection $fake, string $link = self::LINK_KEY): FakeMysqliConnection
    {
        $fake->whenQueryContainsReturnRows(
            'FROM 202_identity_keys',
            [['hash_key' => self::HASH_KEY, 'link_key' => $link]]
        );

        return $fake;
    }

    private static function repoReading(
        FakeMysqliConnection $read,
        string $link = self::LINK_KEY
    ): MysqlPersonalizationRepository {
        return new MysqlPersonalizationRepository(
            new Connection(self::withKeys(new FakeMysqliConnection(), $link), $read)
        );
    }

    public function testMintStoresHashNotRawToken(): void
    {
        $write = new FakeMysqliConnection();
        $conn = new Connection($write, new FakeMysqliConnection());
        $repo = new MysqlPersonalizationRepository($conn);

        $raw = $repo->mint(7, 501, 12345, 1700000000);

        // base64url of 32 random bytes = 43 chars, URL/cookie-safe alphabet.
        self::assertSame(43, strlen($raw));
        self::assertSame(1, preg_match('/^[A-Za-z0-9_\-]+$/', $raw));

        $inserts = $write->statementsContaining('INSERT INTO 202_personalization_tokens');
        self::assertCount(1, $inserts);
        self::assertContains(hash('sha256', $raw, true), $inserts[0]->boundValues, 'hash must be stored');
        foreach ($inserts[0]->boundValues as $bound) {
            self::assertFalse($bound === $raw, 'the raw token must never be stored');
        }
        // Dual window: first use 60 min, replay 30 days.
        self::assertContains(1700000000 + 3600, $inserts[0]->boundValues);
        self::assertContains(1700000000 + 2592000, $inserts[0]->boundValues);
    }

    public function testEngagementStampingRunsWhenPersonalizationIsOff(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $fake = self::withKeys(new FakeMysqliConnection());
        // The beacon carries an explicit, signed cust ref that resolves to customer 501.
        $fake->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
        $fake->whenQueryContainsReturnRows('merged_into_customer_id', [['merged_into_customer_id' => null]]);
        // No personalization-fields pref row: the allowlist is empty, so the
        // account has personalization OFF — but that must only suppress the
        // token, not the ABM stamping.

        $js = p202MintPersonalizationCookieJs($fake, 7, ['cust' => 'stamp-1', 'cust_sig' => self::sig('stamp-1')], 999);

        self::assertSame('', $js, 'no token cookie when personalization is off');
        $stamps = $fake->statementsContaining('INSERT INTO 202_clicks_tracking');
        self::assertCount(1, $stamps, 'the pageview click must still be stamped for engagement/ABM');
        self::assertSame([999, 501], $stamps[0]->boundValues);
        self::assertCount(1, $fake->statementsContaining('last_activity_time = GREATEST'), 'activity recency must still update');
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> parameters, headers */
    public static function refusals(): iterable
    {
        yield 'on the URL' => [['p202_consent' => '0'], []];
        yield 'a value that is not a yes' => [['p202_consent' => 'false'], []];
        yield 'Global Privacy Control' => [[], ['HTTP_SEC_GPC' => '1']];
        yield 'Global Privacy Control over a yes' => [['p202_consent' => '1'], ['HTTP_SEC_GPC' => '1']];
    }

    /**
     * @dataProvider refusals
     * @param array<string, string> $consent
     * @param array<string, string> $headers
     */
    public function testAVisitorWhoRefusedIsLinkedToNoCustomer(array $consent, array $headers): void
    {
        $server = $_SERVER;
        $_SERVER = $headers + $server;
        try {
            $db = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock();
            $db->expects(self::never())->method('prepare');
            $db->expects(self::never())->method('query');
            self::assertSame(
                '',
                p202MintPersonalizationCookieJs($db, 7, $consent + ['cust' => 'x', 'cust_sig' => self::sig('x')], 999)
            );
        } finally {
            $_SERVER = $server;
        }
    }

    public function testRedeemRejectsMalformedTokensWithoutTouchingTheDatabase(): void
    {
        $write = new FakeMysqliConnection();
        $conn = new Connection($write, new FakeMysqliConnection());
        $repo = new MysqlPersonalizationRepository($conn);

        self::assertSame([], $repo->redeem('', 1700000000));
        self::assertSame([], $repo->redeem('short', 1700000000));
        self::assertSame([], $repo->redeem(str_repeat('!', 43), 1700000000));
        self::assertSame([], $repo->redeem(str_repeat('a', 100), 1700000000));
        self::assertCount(0, $write->statements, 'malformed tokens must not reach the database');
    }

    public function testRedeemUnknownOrPastReplayWindowReturnsEmpty(): void
    {
        $write = new FakeMysqliConnection();
        $conn = new Connection($write, new FakeMysqliConnection());
        $repo = new MysqlPersonalizationRepository($conn);

        // Unknown token: lookup returns no row.
        self::assertSame([], $repo->redeem(str_repeat('a', 43), 1700000000));

        // Past replay window.
        $write2 = new FakeMysqliConnection();
        $write2->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => null, 'snapshot' => null,
        ]]);
        $repo2 = new MysqlPersonalizationRepository(new Connection($write2, new FakeMysqliConnection()));
        self::assertSame([], $repo2->redeem(str_repeat('a', 43), 1702592001));
    }

    public function testFirstUseAfterDeadlineReturnsEmptyAndDoesNotSeal(): void
    {
        $write = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => null, 'snapshot' => null,
        ]]);
        $repo = new MysqlPersonalizationRepository(new Connection($write, new FakeMysqliConnection()));

        // After the first-use window but inside the replay window: an
        // unredeemed token is dead — fresh data may no longer be pulled.
        self::assertSame([], $repo->redeem(str_repeat('a', 43), 1700010000));
        self::assertCount(0, $write->statementsContaining('UPDATE 202_personalization_tokens'));
    }

    public function testSealedTokenReplaysSnapshotVerbatimNeverFreshData(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => 1700000100,
            'snapshot' => '{"first_name":"John"}',
        ]]);
        // The current allowlist still permits the sealed field.
        $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'first_name',
        ]]);
        // Even though the customer's CRM row now says something different...
        $write->whenQueryContainsReturnRows('FROM 202_customers', [['first_name' => 'CHANGED']]);

        $repo = new MysqlPersonalizationRepository(new Connection($write, $read));
        $payload = $repo->redeem(str_repeat('a', 43), 1700100000);

        // ...the sealed snapshot wins: nothing new ever comes out of a token.
        self::assertSame(['first_name' => 'John'], $payload);
        self::assertCount(0, $write->statementsContaining('FROM 202_customers'), 'replay must not read live customer data');
    }

    public function testReplayRespectsTheCurrentAllowlist(): void
    {
        $tokenRow = [
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => 1700000100,
            'snapshot' => '{"first_name":"John","city":"Austin"}',
        ];

        // Field removed from the allowlist: the sealed value stops serving.
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$tokenRow]);
        $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'city',
        ]]);
        $repo = new MysqlPersonalizationRepository(new Connection($write, $read));
        self::assertSame(['city' => 'Austin'], $repo->redeem(str_repeat('a', 43), 1700100000), 'revoked fields are filtered out of replays');

        // Allowlist cleared entirely (personalization off): replays go dark.
        $write = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$tokenRow]);
        $repo = new MysqlPersonalizationRepository(new Connection($write, new FakeMysqliConnection()));
        self::assertSame([], $repo->redeem(str_repeat('a', 43), 1700100000), 'turning personalization off revokes sealed snapshots immediately');
    }

    public function testTokenIsUsableStates(): void
    {
        $case = static function (?array $row): MysqlPersonalizationRepository {
            $read = new FakeMysqliConnection();
            if ($row !== null) {
                $read->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$row]);
            }
            return new MysqlPersonalizationRepository(new Connection(new FakeMysqliConnection(), $read));
        };
        $token = str_repeat('a', 43);

        self::assertTrue($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => null])
            ->tokenIsUsable($token, 1700000100), 'unredeemed inside the first-use window');
        self::assertFalse($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => null])
            ->tokenIsUsable($token, 1700010000), 'expired before first use = dead');
        self::assertTrue($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => 1700000100])
            ->tokenIsUsable($token, 1701000000), 'sealed inside the replay window');
        self::assertFalse($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => 1700000100])
            ->tokenIsUsable($token, 1703000000), 'past replay_until = dead');
        self::assertFalse($case(null)->tokenIsUsable($token, 1700000100), 'unknown token = dead');
        self::assertFalse($case(null)->tokenIsUsable('not a token', 1700000100), 'malformed = dead without a lookup');
    }

    public function testDeadPageTokenDoesNotBlockReminting(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $fake = new FakeMysqliConnection();
        // The LP reports a token that expired before first use — dead.
        $fake->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'first_use_deadline' => 1000, 'replay_until' => 2592000, 'redeemed_at' => null,
        ]]);
        // The visitor is recognized via the subid cookie's stamped click.
        $fake->whenQueryContainsReturnRows('FROM 202_clicks_tracking ct', [['customer_id' => 501]]);
        $fake->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'first_name',
        ]]);
        $fake->whenQueryContainsReturnRows('FROM 202_customers WHERE customer_id = ? AND user_id = ? LIMIT 1', [['first_name' => 'John']]);

        $_COOKIE['tracking202subid'] = '777';
        try {
            $js = p202MintPersonalizationCookieJs($fake, 7, ['p13n_have' => str_repeat('b', 43)], 999);
        } finally {
            unset($_COOKIE['tracking202subid']);
        }

        self::assertStringContainsString('createCookie', $js, 'a dead page token must not suppress the remint');
        self::assertCount(1, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'), 'a replacement token is minted');
    }

    public function testUsablePageTokenStillSuppressesRemintWithoutExplicitSignal(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $fake = new FakeMysqliConnection();
        // Sealed and still replayable: the page's token is fine.
        $fake->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'first_use_deadline' => 1000, 'replay_until' => PHP_INT_MAX, 'redeemed_at' => 500,
        ]]);
        $fake->whenQueryContainsReturnRows('FROM 202_clicks_tracking ct', [['customer_id' => 501]]);
        $fake->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'first_name',
        ]]);

        $_COOKIE['tracking202subid'] = '777';
        try {
            $js = p202MintPersonalizationCookieJs($fake, 7, ['p13n_have' => str_repeat('c', 43)], 999);
        } finally {
            unset($_COOKIE['tracking202subid']);
        }

        self::assertSame('', $js, 'repeat pageviews within a visit reuse the existing token');
        self::assertCount(0, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'), 'no needless re-mint');
    }

    public function testTokenHashIsUsableStates(): void
    {
        $case = static function (?array $row): MysqlPersonalizationRepository {
            $read = new FakeMysqliConnection();
            if ($row !== null) {
                $read->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$row]);
            }
            return new MysqlPersonalizationRepository(new Connection(new FakeMysqliConnection(), $read));
        };
        $hex = str_repeat('ab', 32); // 64 hex chars

        self::assertTrue($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => null])
            ->tokenHashIsUsable($hex, 1700000100), 'unredeemed inside the first-use window');
        self::assertFalse($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => null])
            ->tokenHashIsUsable($hex, 1700010000), 'expired before first use = dead');
        self::assertTrue($case(['first_use_deadline' => 1700003600, 'replay_until' => 1702592000, 'redeemed_at' => 1700000100])
            ->tokenHashIsUsable($hex, 1701000000), 'sealed inside the replay window');
        self::assertFalse($case(null)->tokenHashIsUsable($hex, 1700000100), 'unknown digest = dead');
        self::assertFalse($case(null)->tokenHashIsUsable(str_repeat('z', 64), 1700000100), 'non-hex = dead without a lookup');
        self::assertFalse($case(null)->tokenHashIsUsable('abcd', 1700000100), 'wrong length = dead without a lookup');
    }

    public function testBeaconDigestFormValidatesWithoutBearerToken(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $build = static function (array $tokenRow): FakeMysqliConnection {
            $fake = new FakeMysqliConnection();
            $fake->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$tokenRow]);
            $fake->whenQueryContainsReturnRows('FROM 202_clicks_tracking ct', [['customer_id' => 501]]);
            $fake->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
                'user_ltv_personalization_fields' => 'first_name',
            ]]);
            $fake->whenQueryContainsReturnRows('FROM 202_customers WHERE customer_id = ? AND user_id = ? LIMIT 1', [['first_name' => 'John']]);
            return $fake;
        };
        $digest = 'h:' . str_repeat('ab', 32);

        // Usable digest: no explicit signal, so no re-mint — same contract
        // as the raw-token form, but nothing bearer-shaped in the GET.
        $fake = $build(['first_use_deadline' => 1000, 'replay_until' => PHP_INT_MAX, 'redeemed_at' => 500]);
        $_COOKIE['tracking202subid'] = '777';
        try {
            self::assertSame('', p202MintPersonalizationCookieJs($fake, 7, ['p13n_have' => $digest], 999));
            self::assertCount(0, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'));

            // Dead digest: the cookie-recognized visitor gets a replacement.
            $fake = $build(['first_use_deadline' => 1000, 'replay_until' => 2592000, 'redeemed_at' => null]);
            $js = p202MintPersonalizationCookieJs($fake, 7, ['p13n_have' => $digest], 999);
            self::assertStringContainsString('createCookie', $js, 'a dead digest must not suppress the remint');

            // The mint JS sets BOTH cookies, and the companion digest is the
            // sha256 of the freshly minted bearer token.
            self::assertSame(1, preg_match(
                "/createCookie\('tracking202p13n',\"([A-Za-z0-9_\\-]+)\",30\\);createCookie\('tracking202p13nh',\"h:([0-9a-f]{64})\",30\\);/",
                $js,
                $m
            ), 'mint emits token + digest cookies: ' . $js);
            self::assertSame(hash('sha256', $m[1]), $m[2], 'digest cookie matches the minted token');

            // A malformed digest is unverifiable — treated as dead, remint.
            $fake = $build(['first_use_deadline' => 1000, 'replay_until' => PHP_INT_MAX, 'redeemed_at' => 500]);
            $js = p202MintPersonalizationCookieJs($fake, 7, ['p13n_have' => 'h:not-a-digest'], 999);
            self::assertStringContainsString('createCookie', $js, 'an unverifiable digest never blocks personalization');
        } finally {
            unset($_COOKIE['tracking202subid']);
        }
    }

    public function testFirstRedemptionBuildsAllowlistedPayloadAndSeals(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => null, 'snapshot' => null,
        ]]);
        $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'first_name, city, email, cf:loyalty_tier',
        ]]);
        $read->whenQueryContainsReturnRows('FROM 202_customers', [[
            'first_name' => 'John', 'city' => 'Austin',
        ]]);
        $read->whenQueryContainsReturnRows('FROM 202_customer_fields', [[
            'field_type' => 'select', 'value_text' => 'gold', 'value_number' => null, 'value_date' => null,
        ]]);
        // The fake statement cannot report affected_rows (PHP 8.4 readonly
        // internals), so the atomic seal takes the concurrent-loser branch and
        // re-reads the winner's snapshot; feed it the sealed value.
        $write->whenQueryContainsReturnRows('SELECT customer_id FROM 202_customers', [['customer_id' => 501]]);
        $write->whenQueryContainsReturnRows('SELECT snapshot FROM 202_personalization_tokens', [[
            'snapshot' => '{"first_name":"John","city":"Austin","cf_loyalty_tier":"gold"}',
        ]]);

        $repo = new MysqlPersonalizationRepository(new Connection($write, $read));
        $payload = $repo->redeem(str_repeat('a', 43), 1700000100);

        // 'email' is in the pref but NOT in ALLOWED_CRM_FIELDS: it must be
        // silently ineligible — PII never reaches a landing page. The custom
        // field seals under its 'cf_' namespace, disjoint from CRM keys.
        self::assertSame(['first_name' => 'John', 'city' => 'Austin', 'cf_loyalty_tier' => 'gold'], $payload);

        $seals = $write->statementsContaining('UPDATE 202_personalization_tokens SET redeemed_at');
        self::assertCount(1, $seals);
        self::assertStringContainsString('redeemed_at IS NULL', $seals[0]->sql, 'seal must be atomic (claim-once)');
        self::assertContains('{"first_name":"John","city":"Austin","cf_loyalty_tier":"gold"}', $seals[0]->boundValues);
    }

    public function testCustomFieldNamespaceKeepsRevocationIndependentFromCrm(): void
    {
        // A token sealed while BOTH CRM city and cf:city were allowed. Because
        // they live in disjoint payload namespaces ('city' vs 'cf_city'),
        // revoking one on replay must not leave the other replaying — the bug
        // was both collapsing to 'city'.
        $tokenRow = [
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => 1700000100,
            'snapshot' => '{"city":"Austin","cf_city":"HQ-West"}',
        ];
        $case = static function (string $allowlist) use ($tokenRow): array {
            $write = new FakeMysqliConnection();
            $read = new FakeMysqliConnection();
            $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [$tokenRow]);
            $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
                'user_ltv_personalization_fields' => $allowlist,
            ]]);
            return (new MysqlPersonalizationRepository(new Connection($write, $read)))
                ->redeem(str_repeat('a', 43), 1700100000);
        };

        self::assertSame(['city' => 'Austin', 'cf_city' => 'HQ-West'], $case('city, cf:city'), 'both allowed → both replay');
        self::assertSame(['cf_city' => 'HQ-West'], $case('cf:city'), 'revoking CRM city drops only the CRM value');
        self::assertSame(['city' => 'Austin'], $case('city'), 'revoking cf:city drops only the custom-field value');
        self::assertSame([], $case('first_name'), 'revoking both leaves nothing to replay');
    }

    public function testSealRaceLoserDoesNotRecordAnImpression(): void
    {
        $write = new FakeMysqliConnection();
        $read = new FakeMysqliConnection();
        $write->whenQueryContainsReturnRows('FROM 202_personalization_tokens WHERE token_hash', [[
            'p13n_id' => 1, 'user_id' => 7, 'customer_id' => 501,
            'first_use_deadline' => 1700003600, 'replay_until' => 1702592000,
            'redeemed_at' => null, 'snapshot' => null,
        ]]);
        $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'rec:next_offer',
        ]]);
        // The recommendation resolves via the account fallback.
        $read->whenQueryContainsReturnRows('FROM 202_conversion_logs cl', [
            ['campaign_id' => 33, 'name' => 'Top Seller', 'url' => 'https://example.com/top', 'paid_rows' => 1],
        ]);
        // The fake statement cannot report affected_rows, so the atomic seal
        // takes the concurrent-LOSER branch — exactly the path under test.
        $write->whenQueryContainsReturnRows('SELECT customer_id FROM 202_customers', [['customer_id' => 501]]);
        $write->whenQueryContainsReturnRows('SELECT snapshot FROM 202_personalization_tokens', [[
            'snapshot' => '{"next_offer_name":"Top Seller"}',
        ]]);

        $repo = new MysqlPersonalizationRepository(new Connection($write, $read));
        $payload = $repo->redeem(str_repeat('a', 43), 1700000100);

        self::assertSame(['next_offer_name' => 'Top Seller'], $payload, 'the loser renders the winner snapshot');
        self::assertCount(0, $write->statementsContaining('INSERT INTO 202_offer_recommendations'),
            'losing the seal race must not count an extra impression — one visit, one impression');
    }

    public function testAllowedFieldsFiltersDisallowedEntries(): void
    {
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
            'user_ltv_personalization_fields' => 'first_name, email, phone, address_line1, total_revenue, cf:tier, bogus',
        ]]);
        $repo = new MysqlPersonalizationRepository(new Connection(new FakeMysqliConnection(), $read));

        // Only the safe subset survives.
        self::assertSame(['first_name', 'cf:tier'], $repo->allowedFields(7));
    }

    public function testResolveVisitorCustomerIgnoresUnknownRefsAndUsesStampedClick(): void
    {
        $read = new FakeMysqliConnection();
        // No alias matches; the cookie click carries a stamped customer.
        $read->whenQueryContainsReturnRows('FROM 202_clicks_tracking ct', [['customer_id' => 501]]);
        $repo = new MysqlPersonalizationRepository(new Connection(new FakeMysqliConnection(), $read));

        self::assertSame(501, $repo->resolveVisitorCustomer(7, ['cust' => 'nobody-knows-this'], 12345));
    }

    public function testResolveVisitorCustomerLookupIsAliasTyped(): void
    {
        // The same alias VALUE can belong to different customers under
        // different types — an untyped lookup could seal someone else's CRM
        // data into a token. The query must carry the declared type, and an
        // unknown type must not fall back to an untyped match.
        $read = new FakeMysqliConnection();
        $repo = self::repoReading($read);

        $typed = ['cust' => '123', 'cust_type' => 'merchant_id'];
        $repo->resolveVisitorCustomer(7, $typed + ['cust_sig' => self::sig('123', 'merchant_id')], 0);
        $lookups = $read->statementsContaining('FROM 202_customer_aliases');
        self::assertCount(1, $lookups);
        self::assertStringContainsString('alias_type = ?', $lookups[0]->sql);
        self::assertSame('iss', $lookups[0]->boundTypes);
        self::assertContains('merchant_id', $lookups[0]->boundValues);

        $untyped = new FakeMysqliConnection();
        $repo = self::repoReading($untyped);
        $repo->resolveVisitorCustomer(7, ['cust' => '123', 'cust_sig' => self::sig('123')], 0);
        self::assertContains('custom', $untyped->statementsContaining('FROM 202_customer_aliases')[0]->boundValues, 'untyped refs default to custom, mirroring ingest');

        $bogus = new FakeMysqliConnection();
        $repo = self::repoReading($bogus);
        $nonsense = ['cust' => '123', 'cust_type' => 'nonsense', 'cust_sig' => self::sig('123')];
        self::assertNull($repo->resolveVisitorCustomer(7, $nonsense, 0));
        self::assertCount(0, $bogus->statementsContaining('FROM 202_customer_aliases'), 'unknown types must not query at all');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refsThatResolveNobody(): array
    {
        $other = str_repeat('c', 64);

        return [
            'unsigned cust' => [['cust' => '123'], 'cust'],
            'blank signature' => [['cust' => '123', 'cust_sig' => ''], 'cust'],
            'signature not 64 hex' => [['cust' => '123', 'cust_sig' => 'abc'], 'cust'],
            'signature as a list' => [['cust' => '123', 'cust_sig' => [self::sig('123')]], 'cust'],
            'signature of another id' => [['cust' => '123', 'cust_sig' => self::sig('124')], 'cust'],
            'signature made with another key' => [
                ['cust' => '123', 'cust_sig' => self::sig('123', 'custom', $other)], 'cust',
            ],
            'signature of the same value under another type' => [
                ['cust' => '123', 'cust_type' => 'merchant_id', 'cust_sig' => self::sig('123')], 'cust',
            ],
            'customer_ref unsigned' => [['customer_ref' => '123'], 'cust'],
            'tampered signature' => [
                ['cust' => '123', 'cust_sig' => substr(self::sig('123'), 0, 63) . 'x'], 'cust',
            ],
            'c-param unsigned' => [['c2' => 'crm-9'], 'cparam'],
            'c-param under another value\'s signature' => [
                ['c2' => 'crm-9', 'cust_sig' => self::sig('crm-8')], 'cparam',
            ],
            'c-param signed under a typed id' => [
                ['c2' => 'crm-9', 'cust_sig' => self::sig('crm-9', 'merchant_id')], 'cparam',
            ],
        ];
    }

    /**
     * @dataProvider refsThatResolveNobody
     * @param array<string, mixed> $get
     */
    public function testAUrlRefWithoutTheAccountsSignatureResolvesNobody(array $get, string $path): void
    {
        $write = self::withKeys(new FakeMysqliConnection());
        $read = new FakeMysqliConnection();
        // Every ref would resolve if it were looked up.
        $read->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
        $read->whenQueryContainsReturnRows('user_ltv_customer_cparam', [['user_ltv_customer_cparam' => 2]]);
        $repo = new MysqlPersonalizationRepository(new Connection($write, $read));

        self::assertNull($repo->resolveVisitorCustomer(7, $get, 0));
        self::assertCount(
            0,
            $read->statementsContaining('FROM 202_customer_aliases'),
            $path . ': an unverified ref is not looked up'
        );
    }

    public function testAMissingOrMalformedSignatureIsRefusedBeforeTheKeysAreRead(): void
    {
        $refs = [['cust' => '123'], ['cust' => '123', 'cust_sig' => 'abc'], ['cust' => '123', 'cust_sig' => ['x']]];
        foreach ($refs as $get) {
            $write = new FakeMysqliConnection();
            $repo = new MysqlPersonalizationRepository(new Connection($write, new FakeMysqliConnection()));
            self::assertNull($repo->resolveVisitorCustomer(7, $get, 0));
            self::assertCount(
                0,
                $write->statementsContaining('202_identity_keys'),
                'no key read or mint for ' . json_encode($get)
            );
        }
    }

    public function testASignedRefResolvesAsBefore(): void
    {
        $cases = [
            'custom' => [['cust' => 'abc-1', 'cust_sig' => self::sig('abc-1')], 'custom', 'abc-1'],
            'typed' => [
                ['cust' => '123', 'cust_type' => 'merchant_id', 'cust_sig' => self::sig('123', 'merchant_id')],
                'merchant_id', '123',
            ],
            'long names' => [
                ['customer_ref' => '123', 'customer_ref_type' => 'esp_id', 'cust_sig' => self::sig('123', 'esp_id')],
                'esp_id', '123',
            ],
            'upper-case hex signature' => [
                ['cust' => 'abc-1', 'cust_sig' => strtoupper(self::sig('abc-1'))], 'custom', 'abc-1',
            ],
            'padded ref' => [['cust' => '  abc-1 ', 'cust_sig' => self::sig('abc-1')], 'custom', 'abc-1'],
            'upper-case email digest' => [
                [
                    'cust' => strtoupper(str_repeat('ab', 32)),
                    'cust_type' => 'email_sha256',
                    'cust_sig' => self::sig(str_repeat('ab', 32), 'email_sha256'),
                ],
                'email_sha256', str_repeat('ab', 32),
            ],
        ];
        foreach ($cases as $name => [$get, $type, $value]) {
            $read = new FakeMysqliConnection();
            $read->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
            $repo = self::repoReading($read);

            self::assertSame(501, $repo->resolveVisitorCustomer(7, $get, 0), $name);
            $lookup = $read->statementsContaining('FROM 202_customer_aliases');
            self::assertCount(1, $lookup, $name);
            self::assertSame(
                [7, $type, hash('sha256', $value, true)],
                $lookup[0]->boundValues,
                $name . ': the signed value is the one looked up'
            );
        }
    }

    public function testASignedCParamValueResolves(): void
    {
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 502]]);
        $read->whenQueryContainsReturnRows('user_ltv_customer_cparam', [['user_ltv_customer_cparam' => 2]]);
        $repo = self::repoReading($read);

        self::assertSame(502, $repo->resolveVisitorCustomer(7, ['c2' => 'crm-9', 'cust_sig' => self::sig('crm-9')], 0));
        self::assertSame(
            [7, 'custom', hash('sha256', 'crm-9', true)],
            $read->statementsContaining('FROM 202_customer_aliases')[0]->boundValues
        );
    }

    public function testAnUnreadableLinkingKeyResolvesNobody(): void
    {
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
        $repo = self::repoReading($read, 'not-hex');

        $thrown = null;
        try {
            $repo->resolveVisitorCustomer(7, ['cust' => '123', 'cust_sig' => self::sig('123')], 0);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        if ($thrown === null) {
            self::fail('a linking key that cannot be read must not let the ref through');
        }
        self::assertStringContainsString('identity keys', $thrown->getMessage());
        self::assertCount(0, $read->statementsContaining('FROM 202_customer_aliases'));
    }

    public function testTheBeaconStampsAndMintsNothingForAForgedRef(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $build = static function (): FakeMysqliConnection {
            $fake = self::withKeys(new FakeMysqliConnection());
            $fake->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
            $fake->whenQueryContainsReturnRows('merged_into_customer_id', [['merged_into_customer_id' => null]]);
            $fake->whenQueryContainsReturnRows('user_ltv_personalization_fields', [[
                'user_ltv_personalization_fields' => 'first_name',
            ]]);

            return $fake;
        };

        $refs = [
            'unsigned' => ['cust' => 'victim', 'cust_sig' => ''],
            'forged' => ['cust' => 'victim', 'cust_sig' => str_repeat('0', 64)],
        ];
        foreach ($refs as $name => $get) {
            $fake = $build();
            self::assertSame('', p202MintPersonalizationCookieJs($fake, 7, $get, 999), $name . ': no token');
            self::assertCount(0, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'), $name);
            self::assertCount(
                0,
                $fake->statementsContaining('INSERT INTO 202_clicks_tracking'),
                $name . ': the visit is not stamped as the customer\'s'
            );
            self::assertCount(0, $fake->statementsContaining('last_activity_time = GREATEST'), $name);
        }

        $fake = $build();
        $js = p202MintPersonalizationCookieJs($fake, 7, ['cust' => 'victim', 'cust_sig' => self::sig('victim')], 999);
        self::assertStringContainsString('createCookie(\'tracking202p13n\'', $js, 'the signed ref still personalizes');
        self::assertCount(1, $fake->statementsContaining('INSERT INTO 202_clicks_tracking'));
        self::assertCount(1, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'));
    }

    public function testTheBeaconFailsClosedWhenTheLinkingKeyCannotBeRead(): void
    {
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';

        $fake = self::withKeys(new FakeMysqliConnection(), 'not-hex');
        $fake->whenQueryContainsReturnRows('FROM 202_customer_aliases', [['customer_id' => 501]]);
        $fake->whenQueryContainsReturnRows(
            'user_ltv_personalization_fields',
            [['user_ltv_personalization_fields' => 'first_name']]
        );

        $log = ini_set('error_log', '/dev/null');
        try {
            $signed = ['cust' => 'victim', 'cust_sig' => self::sig('victim')];
            $js = p202MintPersonalizationCookieJs($fake, 7, $signed, 999);
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame('', $js);
        self::assertCount(0, $fake->statementsContaining('INSERT INTO 202_clicks_tracking'));
        self::assertCount(0, $fake->statementsContaining('INSERT INTO 202_personalization_tokens'));
    }
}
