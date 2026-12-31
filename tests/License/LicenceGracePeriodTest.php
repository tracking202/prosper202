<?php

declare(strict_types=1);

namespace Tests\License;

use Api\V3\Controllers\CapabilitiesController;
use Prosper202\License\ClickServerKeyValidator;
use Prosper202\License\LicenceAnswerStore;
use Prosper202\License\ShellAccessCache;
use Tests\TestCase;

/**
 * When ClickServer gives no answer, a key is licensed only if its last answer
 * was a yes given within the grace period (30 days): never checked, last
 * answered no, or answered longer ago is not licensed. The web sign-in gate
 * and the Go CLI gate (an active free licence: a valid key, never a paid
 * one, since 1.9.80) both ask the one helper,
 * ShellAccessCache::validWithinGrace(), which reads the durable record
 * (LicenceAnswerStore; the database in production), not the temp-file cache.
 */
final class LicenceGracePeriodTest extends TestCase
{
    private const int DAY = 86400;

    private const GATES = ['web sign-in' => 'web', 'Go CLI' => 'cli'];

    private string $key;

    private MemoryLicenceAnswerStore $answers;

    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = 'grace-test-' . bin2hex(random_bytes(8));
        $this->answers = new MemoryLicenceAnswerStore();
        $this->session = $_SESSION ?? [];
        $_SESSION = [];
        require_once dirname(__DIR__, 2) . '/202-config/functions-auth.php';
    }

    protected function tearDown(): void
    {
        ShellAccessCache::invalidate($this->key);
        $_SESSION = $this->session;
        unset($GLOBALS['db']);
        parent::tearDown();
    }

    public function testTheGracePeriodIsThirtyDaysAndNothingOlderIsKept(): void
    {
        self::assertSame(30 * self::DAY, ShellAccessCache::GRACE_SECONDS);
        self::assertSame(ShellAccessCache::GRACE_SECONDS, ShellAccessCache::STALE_TTL_SECONDS);
    }

    /**
     * @dataProvider lastAnswers
     * @param class-string<ShellAccessCache> $cache
     */
    public function testTheHelperLicensesOnlyARecentYes(string $cache, ?bool $last, int $age, bool $licensed): void
    {
        $this->record($cache, $last, $age);
        self::assertSame($licensed, $cache::validWithinGrace($this->answers, $this->key));
    }

    /** @return iterable<string, array{class-string<ShellAccessCache>, ?bool, int, bool}> */
    public static function lastAnswers(): iterable
    {
        foreach (['shell' => ShellAccessCache::class] as $name => $cache) {
            yield "$name: never checked" => [$cache, null, 0, false];
            yield "$name: a yes just now" => [$cache, true, 0, true];
            yield "$name: a yes 29 days ago" => [$cache, true, 29 * self::DAY, true];
            yield "$name: a yes just inside 30 days" => [$cache, true, 30 * self::DAY - 60, true];
            yield "$name: a yes just over 30 days ago" => [$cache, true, 30 * self::DAY + 60, false];
            yield "$name: a yes 31 days ago" => [$cache, true, 31 * self::DAY, false];
            yield "$name: last answered no" => [$cache, false, 0, false];
            yield "$name: last answered no, a day ago" => [$cache, false, self::DAY, false];
        }
    }

    public function testTheBoundaryIsThirtyDaysToTheSecond(): void
    {
        $at = 1_800_000_000;
        $this->answers->saveAnswer(hash('sha256', $this->key), ShellAccessCache::QUESTION_VALID, true, $at);
        $grace = ShellAccessCache::GRACE_SECONDS;
        self::assertTrue(
            ShellAccessCache::validWithinGrace($this->answers, $this->key, $at + $grace),
            'exactly 30 days'
        );
        self::assertFalse(
            ShellAccessCache::validWithinGrace($this->answers, $this->key, $at + $grace + 1),
            'a second over'
        );
        self::assertFalse(
            ShellAccessCache::validWithinGrace($this->answers, $this->key, $at - 1),
            'an answer from the future'
        );
    }

    public function testTheDurableRecordDecidesWhenTheTempCacheIsGone(): void
    {
        ShellAccessCache::recordAnswer($this->answers, $this->key, true);
        ShellAccessCache::invalidate($this->key);
        self::assertNull(ShellAccessCache::readStale($this->key), 'the temp cache holds nothing');
        $this->age(ShellAccessCache::QUESTION_VALID, 29 * self::DAY);
        self::assertTrue($this->auth(null)::is_valid_api_key($this->key), 'sign-in: a valid answer 29 days ago');
        self::assertTrue($this->controller(null)->cliAccess(), 'CLI: a valid answer 29 days ago');
    }

    /**
     * An install upgraded from before the record, in an outage, with nothing
     * recorded for its key: the answer it cached on disk decides, within the
     * same window, at every gate.
     *
     * @dataProvider cachedAnswersWithNoRecord
     */
    public function testWithNoRecordTheCachedAnswerDecides(?bool $cached, int $age, bool $licensed): void
    {
        if ($cached !== null) {
            ShellAccessCache::write($this->key, $cached);
            $this->ageCache(ShellAccessCache::class, $age);
        }
        self::assertSame([], $this->answers->answers, 'nothing recorded');
        foreach (self::GATES as $name => $gate) {
            $this->forgetHoldOffs();
            self::assertSame($licensed, $this->askGate($gate, null), $name);
        }
    }

    /** @return iterable<string, array{?bool, int, bool}> */
    public static function cachedAnswersWithNoRecord(): iterable
    {
        yield 'a yes cached yesterday' => [true, self::DAY, true];
        yield 'a yes cached 29 days ago' => [true, 29 * self::DAY, true];
        yield 'nothing cached' => [null, 0, false];
        yield 'a no cached yesterday' => [false, self::DAY, false];
        yield 'a yes cached 31 days ago' => [true, 31 * self::DAY, false];
    }

    /** @dataProvider recordsThatDecide */
    public function testARecordStillDecidesOverTheCache(bool $recorded, int $recordedAge): void
    {
        $hash = hash('sha256', $this->key);
        ShellAccessCache::write($this->key, true);
        $this->ageCache(ShellAccessCache::class, self::DAY);
        $this->answers->saveAnswer($hash, ShellAccessCache::QUESTION_VALID, $recorded, time() - $recordedAge);
        foreach (self::GATES as $name => $gate) {
            $this->forgetHoldOffs();
            self::assertFalse($this->askGate($gate, null), $name . ': the record, not the cached yes');
        }
    }

    /** @return iterable<string, array{bool, int}> */
    public static function recordsThatDecide(): iterable
    {
        yield 'a recorded no' => [false, self::DAY];
        yield 'a recorded yes 31 days old' => [true, 31 * self::DAY];
    }

    public function testTheUpgradeSeedCopiesTheCachedAnswersInTheWindow(): void
    {
        $old = 'grace-old-' . bin2hex(random_bytes(6));
        $future = 'grace-future-' . bin2hex(random_bytes(6));
        $broken = 'grace-broken-' . bin2hex(random_bytes(6));
        try {
            ShellAccessCache::write($this->key, true);
            $yesterday = $this->ageCache(ShellAccessCache::class, self::DAY);
            ShellAccessCache::write($old, true);
            $this->ageCache(ShellAccessCache::class, 31 * self::DAY, $old);
            ShellAccessCache::write($future, true);
            $this->ageCache(ShellAccessCache::class, -600, $future);
            ShellAccessCache::write($broken, true);
            $path = (new \ReflectionMethod(ShellAccessCache::class, 'path'))->invoke(null, $broken);
            file_put_contents($path, "1\n");

            ShellAccessCache::seedAnswers($this->answers);

            $hash = hash('sha256', $this->key);
            self::assertSame([
                ShellAccessCache::QUESTION_VALID => [true, $yesterday],
            ], $this->answers->answers[$hash] ?? null, 'the cached answer, at the time it was cached');
            $skipped = ['older than the window' => $old, 'dated in the future' => $future, 'malformed' => $broken];
            foreach ($skipped as $why => $k) {
                self::assertArrayNotHasKey(hash('sha256', $k), $this->answers->answers, "not copied: $why");
            }

            $this->answers->saveAnswer($hash, ShellAccessCache::QUESTION_VALID, false, $yesterday + 60);
            ShellAccessCache::seedAnswers($this->answers);
            self::assertSame(
                [false, $yesterday + 60],
                $this->answers->answers[$hash][ShellAccessCache::QUESTION_VALID],
                'a newer recorded answer is kept'
            );
        } finally {
            foreach ([$old, $future, $broken] as $k) {
                ShellAccessCache::invalidate($k);
            }
        }
    }

    /**
     * Validity in the cache and the record; whether it is paid in the record
     * only (PaidLicence, the paid-only Settings), so a free licence admits as
     * a paid one does.
     */
    public function testAnAnswerRecordsValidityAndWhetherItIsPaid(): void
    {
        $hash = hash('sha256', $this->key);
        $paid = fn (): ?bool => $this->answers->answers[$hash][ShellAccessCache::QUESTION_PAID][0] ?? null;
        ShellAccessCache::recordLicence($this->answers, $this->key, null);
        self::assertSame([], $this->answers->answers, 'no answer records nothing');
        ShellAccessCache::recordLicence($this->answers, $this->key, ['valid' => true, 'paid' => null]);
        self::assertSame([], $this->answers->answers, 'a valid key without a boolean paid records nothing');
        self::assertNull(ShellAccessCache::readVerdict($this->key), 'in the cache either');
        ShellAccessCache::recordLicence($this->answers, $this->key, ['valid' => true, 'paid' => false]);
        self::assertSame(
            [ShellAccessCache::QUESTION_VALID, ShellAccessCache::QUESTION_PAID],
            array_keys($this->answers->answers[$hash]),
            'a free licence is confirmed, and recorded as not paid'
        );
        self::assertFalse($paid());
        self::assertTrue(ShellAccessCache::readVerdict($this->key), 'a free licence is a yes in the cache');
        self::assertTrue(ShellAccessCache::validWithinGrace($this->answers, $this->key), 'and admits');
        ShellAccessCache::recordLicence($this->answers, $this->key, ['valid' => true, 'paid' => true]);
        self::assertTrue(ShellAccessCache::validWithinGrace($this->answers, $this->key));
        self::assertTrue($paid(), 'a paid licence is recorded as paid');
        ShellAccessCache::recordLicence($this->answers, $this->key, ['valid' => false, 'paid' => false]);
        self::assertFalse(ShellAccessCache::validWithinGrace($this->answers, $this->key), 'a refusal ends it');
        self::assertFalse($paid(), 'and a refused key is not paid');
    }

    /**
     * A record that cannot be read (its table not made yet: files deployed
     * before the upgrade ran) is no record: the cached answer within the
     * window decides, as for a key with nothing recorded.
     *
     * @dataProvider cachedAnswersWithNoRecord
     */
    public function testWithAnUnreadableRecordTheCachedAnswerDecides(?bool $cached, int $age, bool $licensed): void
    {
        $this->answers->saveAnswer(hash('sha256', $this->key), ShellAccessCache::QUESTION_VALID, true, time());
        $this->answers->unreadable = true;
        foreach ([ShellAccessCache::class] as $cache) {
            if ($cached !== null) {
                $cache::write($this->key, $cached);
                $this->ageCache($cache, $age);
            }
            self::assertSame($licensed, $cache::validWithinGrace($this->answers, $this->key), $cache);
            self::assertSame($licensed, $cache::validWithinGrace(null, $this->key), $cache . ', no record at all');
        }
        foreach (self::GATES as $name => $gate) {
            $this->forgetHoldOffs();
            self::assertSame($licensed, $this->askGate($gate, null), $name);
        }
    }

    public function testTheRecordNamesTheKeyByItsHashOnly(): void
    {
        ShellAccessCache::recordAnswer($this->answers, $this->key, true);
        self::assertSame([hash('sha256', $this->key)], array_keys($this->answers->answers));
        self::assertStringNotContainsString($this->key, serialize($this->answers->answers));
    }

    // ── The web sign-in gate (AUTH::is_valid_api_key) ────────────────────

    /** @dataProvider noAnswerCases */
    public function testTheSignInGateWithNoAnswer(?bool $last, int $age, bool $licensed): void
    {
        $this->record(ShellAccessCache::class, $last, $age);
        self::assertSame($licensed, $this->auth(null)::is_valid_api_key($this->key));
        self::assertSame(!$licensed, $this->unconfirmed(), 'a refusal for want of an answer is said as one');
        self::assertArrayNotHasKey('valid_key', $_SESSION, 'no answer is never remembered for the session');
    }

    /** @return iterable<string, array{?bool, int, bool}> */
    public static function noAnswerCases(): iterable
    {
        yield 'a valid answer two days ago' => [true, 2 * self::DAY, true];
        yield 'a valid answer 29 days ago' => [true, 29 * self::DAY, true];
        yield 'never checked' => [null, 0, false];
        yield 'last answer invalid' => [false, self::DAY, false];
        yield 'a valid answer 31 days ago' => [true, 31 * self::DAY, false];
    }

    /**
     * An unanswered check holds off the next (every page and AJAX request of
     * an outage waited out the connect timeout) for a key in the grace
     * period, and is no verdict: once it lapses, a refusal is heard again.
     */
    public function testAnUnansweredCheckHoldsOffTheNextAtTheSignInGate(): void
    {
        $this->record(ShellAccessCache::class, true, 2 * self::DAY);
        $refused = ['valid' => false, 'paid' => false];
        self::assertTrue($this->auth(null)::is_valid_api_key($this->key));
        self::assertTrue(ShellAccessCache::recentlyUnknown($this->key));

        $auth = $this->auth($refused);
        self::assertTrue($auth::is_valid_api_key($this->key), 'held off: the grace period decides');
        self::assertSame(0, $auth::$asked, 'and the service is not asked');
        self::assertArrayNotHasKey('valid_key', $_SESSION, 'a hold-off is never remembered for the session');

        $this->forgetHoldOffs();
        self::assertFalse($auth::is_valid_api_key($this->key), 'lapsed: the refusal is heard');
        self::assertSame(1, $auth::$asked);
    }

    /** @dataProvider answersTheGracePeriodRefuses */
    public function testAHoldOffNeverRefusesAKeyTheServiceWouldAdmit(?bool $last, int $age): void
    {
        $GLOBALS['db'] = $this->recordingDb($queries);
        $_SESSION['user_id'] = 3;
        $this->record(ShellAccessCache::class, $last, $age);
        self::assertFalse($this->auth(null)::is_valid_api_key($this->key));
        self::assertTrue(ShellAccessCache::recentlyUnknown($this->key));

        $auth = $this->auth(['valid' => true, 'paid' => true]);
        self::assertTrue($auth::is_valid_api_key($this->key), 'the service is back: admitted at once');
        self::assertSame(1, $auth::$asked);
    }

    /** @return iterable<string, array{?bool, int}> */
    public static function answersTheGracePeriodRefuses(): iterable
    {
        yield 'never checked' => [null, 0];
        yield 'last answer invalid' => [false, self::DAY];
        yield 'a valid answer 31 days ago' => [true, 31 * self::DAY];
    }

    public function testTheSignInGateStillTakesAFreshValidAnswer(): void
    {
        $GLOBALS['db'] = $this->recordingDb($queries);
        $_SESSION['user_id'] = 3;
        self::assertTrue($this->auth(['valid' => true, 'paid' => true])::is_valid_api_key($this->key));
        self::assertTrue($_SESSION['valid_key'] ?? null);
        self::assertTrue(
            ShellAccessCache::validWithinGrace($this->answers, $this->key),
            'the answer starts the grace period'
        );
        self::assertSame(
            [ShellAccessCache::QUESTION_VALID => true, ShellAccessCache::QUESTION_PAID => true],
            array_map(static fn (array $answer): bool => $answer[0], $this->answers->answers[hash('sha256', $this->key)]),
            'the sign-in records that the key is valid and paid'
        );
        self::assertStringContainsString('UPDATE', $queries[0] ?? '');
        self::assertFalse($this->unconfirmed());
    }

    /**
     * The service's or its edge's "no answer" -- a 503, or a 200 whose msg
     * is not "Key valid" -- renews no record at any gate: a key confirmed
     * earlier keeps that answer's time, and a key never confirmed gets
     * nothing.
     *
     * @dataProvider noAnswerShapesAtEachGate
     */
    public function testANoAnswerReplyRenewsNothing(string $gate, int $status, string $body): void
    {
        $answer = ClickServerKeyValidator::interpret($status, $body);
        self::assertNull($answer, "$status $body is no answer");
        $hash = hash('sha256', $this->key);

        self::assertFalse($this->askGate($gate, $answer), 'never confirmed: not licensed');
        self::assertSame([], $this->answers->answers, 'and nothing recorded');

        $earlier = time() - 10 * self::DAY;
        $this->answers->saveAnswer($hash, ShellAccessCache::QUESTION_VALID, true, $earlier);
        $this->forget();
        self::assertTrue($this->askGate($gate, $answer), 'confirmed ten days ago: within the grace period');
        self::assertSame(
            [ShellAccessCache::QUESTION_VALID => [true, $earlier]],
            $this->answers->answers[$hash],
            'the earlier answer keeps its time'
        );
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function noAnswerShapesAtEachGate(): iterable
    {
        $shapes = [
            '503' => [503, '{"code":503,"msg":"Key not checked"}'],
            '200 not Key valid' => [200, '{"code":200,"msg":"Key not checked","checked":false}'],
        ];
        foreach (self::GATES as $name => $gate) {
            foreach ($shapes as $shape => [$status, $body]) {
                yield "$name, $shape" => [$gate, $status, $body];
            }
        }
    }

    /** @param array{valid: bool, paid: ?bool}|null $answer what the licence service answered */
    private function askGate(string $gate, ?array $answer): bool
    {
        $_SESSION = [];
        return match ($gate) {
            'web' => $this->auth($answer)::is_valid_api_key($this->key),
            'cli' => $this->controller($answer)->cliAccess(),
        };
    }

    public function testTheSignInGateStillRefusesAnInvalidAnswer(): void
    {
        ShellAccessCache::recordAnswer($this->answers, $this->key, true);
        self::assertFalse($this->auth(['valid' => false, 'paid' => false])::is_valid_api_key($this->key));
        self::assertFalse($this->unconfirmed(), 'a refusal is not "could not be checked"');
        self::assertFalse(
            ShellAccessCache::validWithinGrace($this->answers, $this->key),
            'and it ends the grace period'
        );
    }

    // ── The Go CLI gate (CapabilitiesController::cliAccess) ───────────────

    /** @dataProvider noAnswerCases */
    public function testTheCliGateWithNoAnswer(?bool $last, int $age, bool $licensed): void
    {
        $this->record(ShellAccessCache::class, $last, $age);
        $controller = $this->controller(null);
        self::assertSame($licensed, $controller->cliAccess());
        self::assertSame(
            $licensed ? 'not licensed' : CapabilitiesController::LICENCE_UNCONFIRMED_MESSAGE,
            $controller->cliRefusal('not licensed')
        );
        self::assertTrue(ShellAccessCache::recentlyUnknown($this->key), 'the outage holds off the next check');
        self::assertSame($licensed, $this->controller(null)->cliAccess(), 'and the hold-off asks the same');
    }

    /** @dataProvider freshAnswers */
    public function testAFreshAnswerDecidesByValidityNotPayment(array $answer, bool $licensed): void
    {
        ShellAccessCache::recordAnswer($this->answers, $this->key, !$licensed);
        $this->forget(false);
        $controller = $this->controller($answer);
        self::assertSame($licensed, $controller->cliAccess());
        self::assertSame('not licensed', $controller->cliRefusal('not licensed'), 'an answer is not "could not be checked"');
        $data = $this->controller($answer)->capabilities()['data'];
        self::assertSame([$licensed, $licensed], [$data['cli'], $data['shell']], '/capabilities says the same');
    }

    /** @return iterable<string, array{array{valid: bool, paid: ?bool}, bool}> */
    public static function freshAnswers(): iterable
    {
        yield 'valid, paid' => [['valid' => true, 'paid' => true], true];
        yield 'valid, not paid (the free licence)' => [['valid' => true, 'paid' => false], true];
        yield 'no such key' => [ClickServerKeyValidator::interpret(404, '{"code":404,"msg":"Key not found"}'), false];
        yield 'no CPM* newsletter subscription' => [ClickServerKeyValidator::interpret(
            404,
            '{"code":403,"msg":"API key requires an active CPM* Newsletter subscription."}'
        ), false];
    }

    /**
     * The owner's rule (2026-11-13): only a key the licence service confirms
     * admits the CLI, the shell and an AI connection. "Key valid" without a
     * boolean paid does not say the key is known, so it is no answer: a key
     * never confirmed is refused as "could not be checked", nothing is
     * recorded, and a key confirmed earlier is served from that answer within
     * the grace period, which keeps its time.
     *
     * @dataProvider unconfirmedValidAnswers
     */
    public function testAValidAnswerWithoutABooleanPaidIsNoAnswerAtTheCliGate(string $body): void
    {
        $answer = ClickServerKeyValidator::interpret(200, $body);
        self::assertSame(['valid' => true, 'paid' => null], $answer, "$body reads as valid, paid unknown");
        self::assertNull(ShellAccessCache::confirmed($answer));
        self::assertFalse(ShellAccessCache::admits($answer));
        $hash = hash('sha256', $this->key);

        $controller = $this->controller($answer);
        self::assertFalse($controller->cliAccess(), 'a key never confirmed is refused');
        self::assertSame(CapabilitiesController::LICENCE_UNCONFIRMED_MESSAGE, $controller->cliRefusal('not licensed'));
        self::assertSame([], $this->answers->answers, 'and nothing is recorded');
        self::assertNull(ShellAccessCache::readVerdict($this->key), 'nor cached as a verdict');
        self::assertTrue(ShellAccessCache::recentlyUnknown($this->key), 'held off, as an outage is');
        self::assertFalse($this->controller($answer)->capabilities()['data']['cli'], '/capabilities says the same');

        $earlier = time() - 2 * self::DAY;
        $this->answers->saveAnswer($hash, ShellAccessCache::QUESTION_VALID, true, $earlier);
        $this->forget();
        self::assertTrue($this->controller($answer)->cliAccess(), 'confirmed two days ago: within the grace period');
        $kept = [ShellAccessCache::QUESTION_VALID => [true, $earlier]];
        self::assertSame($kept, $this->answers->answers[$hash], 'which keeps its time');

        $this->answers->saveAnswer($hash, ShellAccessCache::QUESTION_VALID, false, $earlier);
        $this->forget();
        self::assertFalse($this->controller($answer)->cliAccess(), 'refused earlier: still refused');
    }

    /**
     * The web sign-in records only a confirmed answer: it shares the record
     * the CLI gate reads.
     *
     * @dataProvider unconfirmedValidAnswers
     */
    public function testTheSignInRecordsOnlyAConfirmedAnswer(string $body): void
    {
        $GLOBALS['db'] = $this->recordingDb($queries);
        $_SESSION['user_id'] = 3;
        self::assertTrue($this->auth(ClickServerKeyValidator::interpret(200, $body))::is_valid_api_key($this->key));
        self::assertSame([], $this->answers->answers, 'nothing for the grace period');
        self::assertNull(ShellAccessCache::readVerdict($this->key), 'nor for the CLI gate');
    }

    /** @return iterable<string, array{string}> */
    public static function unconfirmedValidAnswers(): iterable
    {
        yield 'Key valid, no paid' => ['{"code":200,"msg":"Key valid"}'];
        yield 'Key valid, paid not a boolean' => ['{"code":200,"msg":"Key valid","paid":"yes"}'];
        yield 'Key valid, paid null' => ['{"code":200,"msg":"Key valid","paid":null}'];
    }

    public function testTheUnconfirmedMessageSaysWhatToCheckAndWhoHelps(): void
    {
        $message = CapabilitiesController::LICENCE_UNCONFIRMED_MESSAGE;
        self::assertStringContainsString('could not be checked with Tracking202', $message);
        self::assertStringContainsString('reach my.prosper202.com over HTTPS', $message);
        self::assertStringContainsString('support@tracking202.com or the support chat', $message);
    }

    /**
     * The CLI and AI connections are free: no refusal offers a paid tier.
     * By word, not substring (CLAUDE.md #21): "Prosper202" is not "Pro".
     */
    public function testNoRefusalOffersAPaidTier(): void
    {
        $paidTier = '/\b(Pro|trials?)\b/i';
        self::assertMatchesRegularExpression($paidTier, 'Start a Pro trial', 'the probe sees the word');
        self::assertDoesNotMatchRegularExpression($paidTier, 'The Prosper202 CLI', 'and only the word');
        $messages = [
            'unconfirmed' => CapabilitiesController::LICENCE_UNCONFIRMED_MESSAGE,
            'CLI' => CapabilitiesController::notLicensedMessage('The Prosper202 CLI is free'),
            'AI connect' => CapabilitiesController::notLicensedMessage('Connecting an AI assistant is free'),
        ];
        foreach ($messages as $name => $message) {
            self::assertDoesNotMatchRegularExpression($paidTier, $message, $name);
        }
        self::assertStringContainsString('No paid subscription is needed', $messages['CLI']);
    }

    public function testTheSignInPageSaysTheSame(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2) . '/api-key-required.php');
        self::assertStringContainsString("=== 'unconfirmed'", $page, 'the page reads the gate\'s reason');
        self::assertStringContainsString('could not be checked with Tracking202', $page);
        self::assertStringContainsString('reach my.prosper202.com over HTTPS', $page);
        self::assertStringContainsString('so Prosper202 stays locked until it', $page, 'it says the app is locked');
        self::assertStringContainsString('mailto:support@tracking202.com', $page);
        self::assertStringContainsString(' or the support chat', $page);
        $auth = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/functions-auth.php');
        $redirect = "'api-key-required.php' . (\$unconfirmed ? '?licence=unconfirmed' : '')";
        self::assertStringContainsString($redirect, $auth, 'the gate sends its reason');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * Leaves $cache's last answer for the key as $last, given $age seconds
     * ago (null: never checked), in the durable record and the temp cache.
     *
     * @param class-string<ShellAccessCache> $cache
     */
    private function record(string $cache, ?bool $last, int $age): void
    {
        if ($last === null) {
            return;
        }
        $cache::recordAnswer($this->answers, $this->key, $last);
        $this->age(ShellAccessCache::QUESTION_VALID, $age);
        $path = (new \ReflectionMethod($cache, 'path'))->invoke(null, $this->key);
        self::assertIsString($path);
        self::assertTrue(touch($path, time() - $age), 'the cached answer was aged');
        clearstatcache();
    }

    /**
     * Dates $cache's entry for $key (the test's key by default) $age seconds
     * back, and returns that time.
     *
     * @param class-string<ShellAccessCache> $cache
     */
    private function ageCache(string $cache, int $age, ?string $key = null): int
    {
        $path = (new \ReflectionMethod($cache, 'path'))->invoke(null, $key ?? $this->key);
        self::assertIsString($path);
        $at = time() - $age;
        self::assertTrue(touch($path, $at), 'the cached answer was dated');
        clearstatcache();
        return $at;
    }

    /** Drops the hold-off markers, so the next request asks (and gets no answer). */
    private function forgetHoldOffs(): void
    {
        foreach ([ShellAccessCache::class] as $cache) {
            $path = (new \ReflectionMethod($cache, 'path'))->invoke(null, $this->key);
            @unlink($path . '.unknown');
        }
        clearstatcache();
    }

    /** Moves the durable answer to $question back by $age seconds from now. */
    private function age(string $question, int $age): void
    {
        $hash = hash('sha256', $this->key);
        self::assertArrayHasKey($question, $this->answers->answers[$hash] ?? [], 'an answer is recorded');
        $this->answers->answers[$hash][$question][1] = time() - $age;
    }

    /** Drops what the caches hold for the key; with $verdicts false, only the hold-offs. */
    private function forget(bool $verdicts = true): void
    {
        foreach ([ShellAccessCache::class] as $cache) {
            $path = (new \ReflectionMethod($cache, 'path'))->invoke(null, $this->key);
            @unlink($path . '.unknown');
            if ($verdicts) {
                $cache::invalidate($this->key);
            } else {
                // Expired verdicts, so the next request asks.
                touch($path, time() - ShellAccessCache::TTL_SECONDS - 60);
            }
        }
        clearstatcache();
    }

    /** @param array{valid: bool, paid: ?bool}|null $answer what the licence service answers */
    private function controller(?array $answer): CapabilitiesController
    {
        $db = $this->createMysqliMock([
            'SELECT version FROM 202_version' => ['version' => '1.9.80'],
            'SELECT p202_customer_api_key FROM 202_users' => [['p202_customer_api_key' => $this->key]],
        ]);
        return new class ($db, 7, $answer, $this->answers) extends CapabilitiesController {
            /** @param array{valid: bool, paid: ?bool}|null $answer */
            public function __construct(
                \mysqli $db,
                int $userId,
                private readonly ?array $answer,
                private readonly LicenceAnswerStore $answers,
            ) {
                parent::__construct($db, $userId);
            }

            protected function askLicenceService(string $customerKey): ?array
            {
                return $this->answer;
            }

            protected function licenceAnswers(): LicenceAnswerStore
            {
                return $this->answers;
            }
        };
    }

    /**
     * AUTH with the licence service answering $answer.
     *
     * @param array{valid: bool, paid: ?bool}|null $answer
     */
    private function auth(?array $answer): \AUTH
    {
        $auth = new class () extends \AUTH {
            /** @var array{valid: bool, paid: ?bool}|null */
            public static ?array $answer = null;

            public static ?LicenceAnswerStore $answers = null;

            /** How often the service was asked. */
            public static int $asked = 0;

            protected static function askLicenceService(string $key): ?array
            {
                self::$asked++;
                return self::$answer;
            }

            protected static function licenceAnswers(): ?LicenceAnswerStore
            {
                return self::$answers;
            }
        };
        $auth::$answer = $answer;
        $auth::$answers = $this->answers;
        $auth::$asked = 0;
        return $auth;
    }

    private function unconfirmed(): bool
    {
        return (new \ReflectionProperty(\AUTH::class, 'licenceUnconfirmed'))->getValue();
    }

    /** @param list<string>|null $queries filled with every statement the connection runs */
    private function recordingDb(?array &$queries): \mysqli
    {
        require_once dirname(__DIR__, 2) . '/202-config/mysql-error-args.php';
        require_once dirname(__DIR__, 2) . '/202-config/functions-shared.php';
        $queries = [];
        $db = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock();
        $db->method('real_escape_string')->willReturnCallback(static fn (string $s): string => addslashes($s));
        $db->method('query')->willReturnCallback(static function (string $sql) use (&$queries): bool {
            $queries[] = $sql;
            return true;
        });
        return $db;
    }
}
