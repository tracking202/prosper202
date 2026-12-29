<?php

declare(strict_types=1);

namespace Tests\Home;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\Home\HomeOffers;
use Prosper202\Home\OfferStore;
use Tests\Support\ScratchDir;

/**
 * Home's offers from the ads host to the page: asked for by the server when
 * due, kept through a failure, one shown a day, hidden for one person and not
 * for another. The pages run as the web server runs them
 * (tests/Auth/fixtures/session-user-runner.php), which needs a 202-config.php.
 *
 * @group integration
 */
final class HomeOffersIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990841;
    private const OTHER = 990842;
    private const ADMIN = 2;
    private const HOST = 'https://ads.example.com';
    private const HOME = '202-account/index.php';
    private const ASK = '202-account/ajax/home-offer.php';
    private const LICENCE = 'home-offers-runner';

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    private int $asked = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        (new DataSeeder(self::$db))->seed();
        self::$sessions = sys_get_temp_dir() . '/p202-session-offers-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::q("INSERT INTO 202_users SET user_id = $user, user_name = 'offers-$user',"
                . " user_email = 'o$user@northwind.example', user_dash_email = '', user_pass = 'x',"
                . " user_timezone = 'UTC', user_time_register = 0, install_hash = '', user_hash = '',"
                . ' p202_customer_api_key = ' . self::str(self::LICENCE));
            self::row('202_users_pref', ['user_id' => $user, 'analytics_geo_is_eu' => 0]);
            self::row('202_user_role', ['user_id' => $user, 'role_id' => self::ADMIN]);
        }
        self::q('INSERT INTO 202_licence_answers (key_sha256, valid_yes, valid_at)'
            . ' VALUES (SHA2(' . self::str(self::LICENCE) . ', 256), 1, UNIX_TIMESTAMP() - 3600)');
    }

    private static function cleanUp(): void
    {
        foreach (['202_user_role', '202_users_pref', '202_users', '202_home_offer_answers'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        self::q('DELETE FROM 202_home_offers');
        self::q('DELETE FROM 202_licence_answers WHERE key_sha256 = SHA2(' . self::str(self::LICENCE) . ', 256)');
    }

    /** @param list<string>|\RuntimeException $answer the cards the ads host serves, or why it does not */
    private function offers(array|\RuntimeException $answer): HomeOffers
    {
        return new HomeOffers(self::store(), function (string $url) use ($answer): string {
            self::assertSame(self::HOST . '/prosper202-home/', $url);
            $this->asked++;
            if ($answer instanceof \RuntimeException) {
                throw $answer;
            }

            return implode('', array_map(static fn (string $key): string => "<div class='card' data-variant='$key'>"
                . "<p class='tag'><b>Ad</b>From us</p><p class='l1'>Offer $key</p><p class='l2'>Terms</p>"
                . "<a class='cta' href='/go/$key'>Go</a></div>", $answer));
        });
    }

    private static function store(): OfferStore
    {
        return new OfferStore(new Connection(self::requireScratch()));
    }

    /** @return string|null the key shown to $user */
    private static function shownTo(int $user, int $now): ?string
    {
        return (new HomeOffers(self::store()))->shown($user, $user, $now)['offer']['key'] ?? null;
    }

    private static function isDue(int $now): bool
    {
        return (new HomeOffers(self::store()))->shown(self::USER, self::USER, $now)['due'];
    }

    public function testTheOffersAreAskedForOnceADayAndNotMore(): void
    {
        $at = 1790000000;
        self::assertTrue(self::isDue($at));
        self::assertNull(self::shownTo(self::USER, $at));

        $offers = $this->offers(['pro']);
        $offers->refresh(self::HOST, self::USER, $at);
        self::assertSame('pro', self::shownTo(self::USER, $at));
        foreach ([0, 3600, 86399] as $later) {
            self::assertFalse(self::isDue($at + $later), "$later s later");
            $offers->refresh(self::HOST, self::USER, $at + $later);
        }
        self::assertSame(1, $this->asked);
        self::assertTrue(self::isDue($at + 86400));
        self::assertTrue(self::isDue($at - 1), 'a clock set back');
        $this->offers(['new'])->refresh(self::HOST, self::USER, $at + 86400);
        self::assertSame(2, $this->asked);
        self::assertSame('new', self::shownTo(self::USER, $at + 86400));

        $this->offers([])->refresh(self::HOST, self::USER, $at + 2 * 86400);
        self::assertNull(self::shownTo(self::USER, $at + 2 * 86400), 'the ads host runs none now');
        self::assertFalse(self::isDue($at + 2 * 86400));
    }

    public function testAFailureKeepsTheOffersForAWeekAndIsTriedAgainInAnHour(): void
    {
        $at = 1790000000;
        $this->offers(['pro'])->refresh(self::HOST, self::USER, $at);
        $log = ini_set('error_log', '/dev/null');
        try {
            $failing = $this->offers(new \RuntimeException('HTTP 503'));
            $day = $at + 86400;
            $failing->refresh(self::HOST, self::USER, $day);
            self::assertSame('HTTP 503', self::one('SELECT failure FROM 202_home_offers'));
            self::assertSame('pro', self::shownTo(self::USER, $day));
            self::assertFalse(self::isDue($day + 3599));
            $failing->refresh(self::HOST, self::USER, $day + 3599);
            self::assertSame(2, $this->asked);
            self::assertTrue(self::isDue($day + 3600));
            self::assertSame('pro', self::shownTo(self::USER, $at + 7 * 86400 - 1));
            self::assertNull(self::shownTo(self::USER, $at + 7 * 86400), 'terms a week old are not shown');
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->offers(['pro'])->refresh(self::HOST, self::USER, $day + 3600);
        self::assertNull(self::one('SELECT failure FROM 202_home_offers'));
    }

    public function testOneCallerAsksAtATime(): void
    {
        $store = self::store();
        self::assertTrue($store->claim(1790000000, 3600));
        self::assertFalse($store->claim(1790000000, 3600));
        self::assertFalse($store->claim(1790003599, 3600));
        self::assertTrue($store->claim(1790003600, 3600), 'an attempt that never ended is over after the wait');
        self::assertTrue($store->claim(1780000000, 3600), 'a clock set back does not hold the offers');
    }

    public function testKeptOffersThatDoNotReadAreAskedForAgain(): void
    {
        $at = 1790000000;
        $log = ini_set('error_log', '/dev/null');
        try {
            foreach (['{broken', '{"a": 1}', '[{"key": "pro"}]', '[{"key":1,"from":"","title":"","text":"","button":"","url":""}]'] as $kept) {
                self::q('REPLACE INTO 202_home_offers SET page_id = 1, fetched_at = ' . $at . ", attempted_at = $at, offers = " . self::str($kept));
                self::assertNull(self::shownTo(self::USER, $at), $kept);
                self::assertTrue(self::isDue($at + 3600), $kept);
            }
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testHidingIsOnePersonsAndSeenTooOftenEnds(): void
    {
        $at = 1790000000;
        $offers = $this->offers(['a', 'b']);
        $offers->refresh(self::HOST, self::USER, $at);
        $first = self::shownTo(self::USER, $at);
        self::assertNotSame($first, self::shownTo(self::USER, $at + 86400), 'the offers take turns');

        self::assertFalse($offers->hide(self::USER, 'c', 'have_it', $at), 'no such offer');
        self::assertFalse($offers->hide(self::USER, 'a', 'because', $at), 'no such answer');
        self::assertFalse($offers->hide(self::USER, ['a'], 'have_it', $at));
        self::assertFalse($offers->hide(self::USER, 'a', null, $at));
        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_home_offer_answers'));

        self::assertTrue($offers->hide(self::USER, 'a', 'too_often', $at));
        self::assertSame(['b', 'b'], [self::shownTo(self::USER, $at), self::shownTo(self::USER, $at + 86400)]);
        self::assertTrue($offers->hide(self::USER, 'b', 'not_relevant', $at));
        self::assertNull(self::shownTo(self::USER, $at));
        self::assertNotNull(self::shownTo(self::OTHER, $at));

        $month = $at + 30 * 86400;
        self::assertSame(['a', 'b'], self::store()->hidden(self::USER, $month - 1));
        self::assertSame(['b'], self::store()->hidden(self::USER, $month));
        self::assertTrue($offers->hide(self::USER, 'a', 'have_it', $at), 'a later answer replaces the first');
        self::assertSame(['a', 'b'], self::store()->hidden(self::USER, $month));
    }

    public function testAnAccountThatHidesOffersCausesNoRequest(): void
    {
        self::q("UPDATE 202_users_pref SET user_pref_ad_settings = 'hide_all' WHERE user_id = " . self::USER);
        $offers = $this->offers(['pro']);
        $offers->refresh(self::HOST, self::USER, 1790000000);
        self::assertSame(0, $this->asked);
        self::assertFalse(self::isDue(1790000000));

        $offers->refresh(self::HOST, self::OTHER, 1790000000);
        self::assertNull(self::shownTo(self::USER, 1790000000));
        self::assertSame('pro', self::shownTo(self::OTHER, 1790000000));
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::OTHER);
        self::assertSame('pro', self::shownTo(self::OTHER, 1790000000), 'an account with no settings saved shows them');
    }

    public function testHomeDrawsTheKeptOfferAndHidesItWhenAsked(): void
    {
        self::requireConfig();
        $this->offers(['pro'])->refresh(self::HOST, self::USER, time());
        $home = self::page(self::HOME);
        self::assertStringContainsString('id="special-offers"', $home['output'], 'shown without the ad settings ever saved');
        self::assertStringContainsString('Offer pro', $home['output']);
        self::assertStringContainsString('href="https://ads.example.com/go/pro"', $home['output']);
        self::assertStringNotContainsString('<iframe', $home['output']);
        self::assertStringNotContainsString('home-offer.php', $home['output'], 'not due, so the page asks for nothing');

        $stale = self::page(self::HOME, ['hide_offer' => 'pro', 'hide_offer_because' => 'have_it', 'token' => 'wrong']);
        self::assertSame(403, $stale['result']['status']);
        self::assertStringContainsString('The offer was not hidden', $stale['output']);
        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_home_offer_answers'));

        $hidden = self::page(self::HOME, ['hide_offer' => 'pro', 'hide_offer_because' => 'have_it', 'token' => 'SESSION']);
        self::assertSame(303, $hidden['result']['status']);
        self::assertSame(self::USER . '|have_it|0', self::one("SELECT CONCAT_WS('|', user_id, answer, hidden_until) FROM 202_home_offer_answers"));
        self::assertStringNotContainsString('special-offers', self::page(self::HOME)['output']);
        self::assertStringContainsString('special-offers', self::page(self::HOME, null, self::OTHER)['output']);

        self::q("UPDATE 202_users_pref SET user_pref_ad_settings = 'hide_all' WHERE user_id = " . self::OTHER);
        self::assertStringNotContainsString('special-offers', self::page(self::HOME, null, self::OTHER)['output']);
    }

    /** No name resolves in a test run (OfflineRun), so the ads host does not answer here. */
    public function testHomeAsksWhenDueAndAnAdsHostThatIsDownChangesNothing(): void
    {
        self::requireConfig();
        $home = self::page(self::HOME);
        self::assertStringContainsString('202-account\/ajax\/home-offer.php', $home['output']);
        self::assertStringNotContainsString('special-offers', $home['output']);

        self::assertSame(405, self::page(self::ASK)['result']['status']);
        self::assertSame(403, self::page(self::ASK, ['token' => 'wrong'])['result']['status']);
        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_home_offers'));

        $asked = self::page(self::ASK, ['token' => 'SESSION']);
        self::assertNotSame(500, $asked['result']['status']);
        self::assertStringNotContainsString('special-offers', $asked['output']);
        self::assertStringStartsWith('no answer', (string) self::one('SELECT failure FROM 202_home_offers'));
        self::assertStringNotContainsString('home-offer.php', self::page(self::HOME)['output'], 'the next hour asks nothing');

        self::q('UPDATE 202_home_offers SET attempted_at = 0');
        $this->offers(['pro'])->refresh(self::HOST, self::USER, time());
        self::assertStringContainsString('Offer pro', self::page(self::ASK, ['token' => 'SESSION'])['output']);
    }

    private static function requireConfig(): void
    {
        if (!is_file(dirname(__DIR__, 2) . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
    }

    private static function one(string $sql): ?string
    {
        $result = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_row()[0] ?? null;
    }

    /**
     * @param array<string, string>|null $post
     * @return array{output: string, result: array<string, mixed>}
     */
    private static function page(string $page, ?array $post = null, int $user = self::USER): array
    {
        $env = ['P202_SU_USER' => (string) $user, 'P202_SU_SESSION_DIR' => self::$sessions];
        if ($post !== null) {
            $env['P202_SU_POST'] = json_encode($post, JSON_THROW_ON_ERROR);
        }
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/Auth/fixtures/session-user-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not start the request:\n$stdout$stderr");
        $at = strrpos($stdout, "\n@@RESULT ");
        self::assertNotFalse($at, "the request left no result line:\n$stdout$stderr");
        $result = json_decode(substr($stdout, $at + strlen("\n@@RESULT ")), true, 8, JSON_THROW_ON_ERROR);
        self::assertNull($result['uncaught'], $stdout . $stderr);

        return ['output' => substr($stdout, 0, $at), 'result' => $result];
    }
}
