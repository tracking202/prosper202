<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\MaxxController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use PHPUnit\Framework\TestCase;
use Prosper202\Lpo\MaxxClient;
use Prosper202\Lpo\PairingRequestException;

/**
 * /maxx forwards to Maxx's agent API. What the caller sent wrong is refused
 * here by field before anything leaves the install; a dry run sends Maxx
 * reads only; and each of Maxx's answers becomes the install's own: its
 * data on success, a 503/502/429 when Maxx could not answer usefully, a 409
 * naming Maxx's reason when Maxx refused the step, a 422 naming the field
 * when Maxx refused a value.
 */
final class MaxxControllerTest extends TestCase
{
    private const SITE = 'p202_abcdefgh1234';
    private const EXP = 'exp_abcdefgh1234';

    /** @var list<array{0: string, 1: string, 2: ?array<string, mixed>}> */
    private array $sent = [];

    /** @var list<array{0: int, 1: string}> */
    private array $answers = [];

    private function controller(array ...$answers): MaxxController
    {
        $this->answers = $answers;
        $client = new MaxxClient('cust_key_1', 'https://maxx.example.test', function (string $method, string $url, ?string $body): array {
            $this->sent[] = [$method, (string) parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : ''), $body === null ? null : json_decode($body, true)];
            $next = array_shift($this->answers) ?? [500, ''];
            if ($next[0] <= 0) { // 0: never reached; -1: sent, then the answer was lost
                throw new PairingRequestException('down', PairingRequestException::KIND_TRANSPORT, $url, null, null, $next[0] < 0);
            }

            return $next;
        });

        return new MaxxController(mysqli_init(), 1, $client);
    }

    private static function ok(array $data): array
    {
        return [200, (string) json_encode(['valid' => true, 'data' => $data])];
    }

    private static function refused(int $status, string $code, string $message, array $extra = []): array
    {
        return [$status, (string) json_encode(['error' => 'x', 'message' => $message, 'code' => $code] + $extra)];
    }

    public function testAnExperimentIsCreatedWithWhatWasSentAndItsWarningsKept(): void
    {
        $answer = $this->controller(self::ok(['experiment' => ['experiment_key' => self::EXP, 'config_version' => 1], 'warnings' => ['no goal yet']]))
            ->createExperiment(['site_key' => self::SITE, 'name' => 'Banner', 'sections' => [['id' => 'banner']]], false);

        self::assertSame(['experiment_key' => self::EXP, 'config_version' => 1, 'warnings' => ['no goal yet']], $answer['data']);
        self::assertSame(['POST', MaxxClient::PATH . '/experiments', ['site_key' => self::SITE, 'name' => 'Banner', 'sections' => [['id' => 'banner']]]], $this->sent[0]);
    }

    public function testADryRunSendsMaxxOnlyAReadAndSaysWhatWouldBeSent(): void
    {
        $answer = $this->controller(self::ok(['experiment' => ['key' => self::EXP, 'version' => 4, 'status' => 'draft']]))
            ->setStatus(self::EXP, 'publish', ['expected_version' => 4], true);

        self::assertCount(1, $this->sent);
        self::assertSame('GET', $this->sent[0][0], 'a dry run reads the experiment and writes nothing');
        self::assertTrue($answer['data']['dry_run']);
        self::assertSame('publish', $answer['data']['action']);
        self::assertSame(['key' => self::EXP, 'version' => 4, 'status' => 'draft'], $answer['data']['record']);
        self::assertSame(['method' => 'POST', 'path' => MaxxClient::PATH . '/experiments/' . self::EXP . '/status', 'body' => ['status' => 'running', 'expected_version' => 4]], $answer['data']['change']);
    }

    public function testAPauseWithoutAVersionPausesTheCurrentOne(): void
    {
        $this->controller(self::ok(['experiment' => ['key' => self::EXP, 'version' => 7]]), self::ok(['experiment' => ['status' => 'paused']]))
            ->setStatus(self::EXP, 'pause', [], false);

        self::assertSame(['POST', MaxxClient::PATH . '/experiments/' . self::EXP . '/status', ['status' => 'paused', 'expected_version' => 7]], $this->sent[1]);
    }

    public function testAPublishNeedsTheVersionItWasRead(): void
    {
        try {
            $this->controller()->setStatus(self::EXP, 'publish', [], false);
            self::fail('a publish without expected_version was sent');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('expected_version', $e->getFieldErrors());
        }
        self::assertSame([], $this->sent);
    }

    /** @return iterable<string, array{0: callable(MaxxController): mixed, 1: string}> */
    public static function refusedHere(): iterable
    {
        yield 'an unknown field' => [fn (MaxxController $c) => $c->createSite(['name' => 'x', 'colour' => 'red'], false), 'colour'];
        yield 'a site with no name' => [fn (MaxxController $c) => $c->createSite([], false), 'name'];
        yield 'sections that are not a list' => [fn (MaxxController $c) => $c->replacePart(self::EXP, 'sections', ['sections' => ['a' => 1], 'expected_version' => 1], false), 'sections'];
        yield 'an algorithm Maxx has not' => [fn (MaxxController $c) => $c->updateExperiment(self::EXP, ['algorithm' => 'random', 'expected_version' => 1], false), 'algorithm'];
        yield 'an update with nothing in it' => [fn (MaxxController $c) => $c->updateExperiment(self::EXP, ['expected_version' => 1], false), 'body'];
        yield 'a connect to an address that is not' => [fn (MaxxController $c) => $c->siteAction(self::SITE, 'connect', ['install_url' => 'javascript:alert(1)'], false), 'install_url'];
        yield 'a stats window Maxx does not keep' => [fn (MaxxController $c) => $c->stats(self::EXP, ['days' => '365']), 'days'];
        yield 'a sources window Maxx does not keep' => [fn (MaxxController $c) => $c->sources(self::EXP, ['days' => '181']), 'days'];
        yield 'a sources window that is not a number' => [fn (MaxxController $c) => $c->sources(self::EXP, ['days' => '7abc']), 'days'];
        yield 'a sources filter Maxx has not' => [fn (MaxxController $c) => $c->sources(self::EXP, ['account' => '12']), 'account'];
    }

    /** @dataProvider refusedHere */
    public function testWhatMaxxWouldRefuseIsRefusedHereByField(callable $call, string $field): void
    {
        try {
            $call($this->controller());
            self::fail('sent');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors());
        }
        self::assertSame([], $this->sent, 'nothing leaves the install');
    }

    public function testAKeyThatIsNotMaxxsNeverReachesARequestPath(): void
    {
        foreach ([fn (MaxxController $c) => $c->getExperiment('exp_../../sites'), fn (MaxxController $c) => $c->siteSeen('p202_x/../../a')] as $call) {
            try {
                $call($this->controller());
                self::fail('sent');
            } catch (NotFoundException) {
            }
        }
        self::assertSame([], $this->sent);
    }

    /** @return iterable<string, array{0: array{0: int, 1: string}, 1: class-string, 2: ?string}> */
    public static function maxxAnswers(): iterable
    {
        yield 'not reached' => [[0, ''], UpstreamUnavailableException::class, 'unreachable'];
        yield 'sent, then its answer lost' => [[-1, ''], WriteCommittedException::class, null];
        yield 'a 5xx after the write was sent' => [[500, '{"error":"boom"}'], WriteCommittedException::class, null];
        yield 'a gateway timeout' => [[504, '<html>'], WriteCommittedException::class, null];
        yield 'a success that is not JSON' => [[200, '<html>'], WriteCommittedException::class, null];
        yield 'down for maintenance (it did nothing)' => [[503, '{"error":"maintenance"}'], UpstreamUnavailableException::class, 'http_503'];
        yield 'its rate limit' => [[429, '{"error":"slow down"}'], TooManyRequestsException::class, null];
        yield 'a key it refused' => [self::refused(401, 'INVALID_API_KEY', 'Invalid API key'), ConflictException::class, 'key_refused'];
        yield 'a plan without the step' => [self::refused(403, 'UPGRADE_REQUIRED', 'Upgrade'), ConflictException::class, 'upgrade_required'];
        yield 'a state that refuses it' => [self::refused(422, 'NOT_READY', 'Add at least one URL rule'), ConflictException::class, 'not_ready'];
        yield 'a stale version' => [self::refused(409, 'VERSION_CONFLICT', 'Stale', ['current_version' => 5, 'expected_version' => 4, 'changes_since' => [['id' => 9]]]), ConflictException::class, 'version_conflict'];
        yield 'an experiment it does not have' => [self::refused(404, 'EXPERIMENT_NOT_FOUND', 'Experiment not found'), NotFoundException::class, null];
        yield 'a value it refused' => [self::refused(422, 'INVALID_SECTIONS', 'Each section needs variants'), ValidationException::class, null];
    }

    /**
     * @dataProvider maxxAnswers
     * @param array{0: int, 1: string} $answer
     * @param class-string $class
     */
    public function testEachOfMaxxsAnswersBecomesTheInstallsOwn(array $answer, string $class, ?string $reason): void
    {
        $caught = null;
        try {
            $this->controller($answer)->replacePart(self::EXP, 'sections', ['sections' => [['id' => 'banner']], 'expected_version' => 4], false);
        } catch (\Throwable $e) {
            $caught = $e;
        }
        self::assertInstanceOf($class, $caught, 'Maxx\'s answer became no exception, or the wrong one');
        if ($reason !== null) {
            self::assertTrue(method_exists($caught, 'getDetails'), $class . ' carries no details');
            self::assertSame($reason, $caught->getDetails()['reason'] ?? null);
        }
        if ($reason === 'version_conflict') {
            self::assertSame(5, $caught->getDetails()['current_version']);
            self::assertSame([['id' => 9]], $caught->getDetails()['changes_since']);
        }
        if ($caught instanceof ValidationException) {
            self::assertSame(['sections' => 'Each section needs variants'], $caught->getFieldErrors());
        }
    }

    /** @return iterable<string, array{0: array{0: int, 1: string}, 1: string}> */
    public static function readAnswers(): iterable
    {
        yield 'a 5xx' => [[500, '{"error":"boom"}'], 'http_500'];
        yield 'an answer that is not JSON' => [[200, '<html>'], 'http_200'];
        yield 'its answer lost' => [[-1, ''], 'unreachable'];
    }

    /**
     * A read changes nothing, so a lost or broken answer is only "ask again".
     *
     * @dataProvider readAnswers
     * @param array{0: int, 1: string} $answer
     */
    public function testAReadThatGotNoUsableAnswerIsARetry(array $answer, string $reason): void
    {
        try {
            $this->controller($answer)->stats(self::EXP, []);
            self::fail('no exception');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame($reason, $e->getDetails()['reason']);
        }
    }

    public function testResultsBySourceAskMaxxForTheWindowAndAnswerItsData(): void
    {
        $data = ['days_requested' => 7, 'sources' => [['key' => '12', 'account' => 'FB - Acct A']]];
        self::assertSame(['data' => $data], $this->controller(self::ok($data))->sources(self::EXP, ['days' => '7']));
        self::assertSame(['data' => $data], $this->controller(self::ok($data))->sources(self::EXP, []));
        self::assertSame([
            ['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/sources?days=7', null],
            ['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/sources?days=30', null],
        ], $this->sent);
    }

    public function testAListMaxxLeftOutIsItsFaultNotAnEmptyList(): void
    {
        try {
            $this->controller(self::ok(['count' => 0]))->listExperiments([]);
            self::fail('an answer without the list read as having none');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('bad_response', $e->getDetails()['reason']);
        }
    }

    public function testASiteCreatedWithoutTheSiteInTheAnswerSaysItExists(): void
    {
        try {
            $this->controller(self::ok(['created' => true]))->createSite(['name' => 'Docs'], false);
            self::fail('a site Maxx made answered as null');
        } catch (WriteCommittedException $e) {
            self::assertStringContainsString('p202 maxx site list', $e->getMessage());
        }
    }

    public function testAPauseWithoutAVersionToReadIsRefusedNotSentAsZero(): void
    {
        try {
            $this->controller(self::ok(['experiment' => ['key' => self::EXP, 'status' => 'running']]))->setStatus(self::EXP, 'pause', [], false);
            self::fail('no exception');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('bad_response', $e->getDetails()['reason']);
        }
        self::assertCount(1, $this->sent, 'only the read went out');
    }

    /** @return iterable<string, array{0: callable(MaxxController): array<string, mixed>}> */
    public static function previews(): iterable
    {
        yield 'update' => [fn (MaxxController $c): array => $c->updateExperiment(self::EXP, ['expected_version' => 4, 'name' => 'New'], true)];
        yield 'replace sections' => [fn (MaxxController $c): array => $c->replacePart(self::EXP, 'sections', ['sections' => [['id' => 'banner']], 'expected_version' => 4], true)];
        yield 'pause' => [fn (MaxxController $c): array => $c->setStatus(self::EXP, 'pause', [], true)];
        yield 'delete' => [fn (MaxxController $c): array => $c->deleteExperiment(self::EXP, [], true)];
        yield 'rotate a site\'s token' => [fn (MaxxController $c): array => $c->siteAction(self::SITE, 'rotate-ingest', [], true)];
    }

    /**
     * @dataProvider previews
     * @param callable(MaxxController): array<string, mixed> $preview
     */
    public function testEveryPreviewSendsMaxxOnlyReads(callable $preview): void
    {
        $answer = $preview($this->controller(
            self::ok(['experiment' => ['key' => self::EXP, 'version' => 4], 'sites' => [['site_key' => self::SITE]]]),
            self::ok(['experiment' => ['key' => self::EXP, 'version' => 4], 'sites' => [['site_key' => self::SITE]]])
        ));

        self::assertTrue($answer['data']['dry_run']);
        self::assertNotSame([], $this->sent);
        foreach ($this->sent as [$method]) {
            self::assertSame('GET', $method, 'a preview wrote to Maxx');
        }
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @return array{0: int, 1: string}
     */
    private static function config(array $sections, string $field = 'sections'): array
    {
        return self::ok(['experiment' => ['key' => self::EXP, 'name' => 'Hero', 'status' => 'running', 'version' => 3, $field => $sections]]);
    }

    /** @return array<string, mixed> */
    private static function statsRow(string $date, string $section, string $variant, int $assignments, int $conversions): array
    {
        return ['date' => $date, 'section_key' => $section, 'variant_key' => $variant, 'assignments' => $assignments, 'conversions' => $conversions];
    }

    public function testAPlanIsReadFromTheLiveSectionsStats(): void
    {
        $live = [['key' => 'headline', 'variants' => [['key' => 'a', 'control' => true], ['key' => 'b']]]];
        $draft = [['key' => 'draft_only', 'variants' => [['key' => 'x'], ['key' => 'y']]]];
        $rows = [];
        // Ten days, 2026-03-01 to 03-10: 100 visitors a day to each variant,
        // 3 conversions for a and 4 for b.
        for ($d = 1; $d <= 10; $d++) {
            $date = sprintf('2026-03-%02d', $d);
            $rows[] = self::statsRow($date, 'headline', 'a', 100, 3);
            $rows[] = self::statsRow($date, 'headline', 'b', $d === 10 ? 50 : 100, 4);
        }
        $rows[] = self::statsRow('2026-02-20', 'headline', 'retired', 900, 90); // a variant since removed
        $rows[] = self::statsRow('2026-02-20', 'other', 'a', 900, 90);          // another section
        $rows[] = self::statsRow('2026-02-21', 'headline', 'a', 0, 0);          // a day with nobody
        $answer = $this->controller(
            self::ok(['experiment' => ['key' => self::EXP, 'name' => 'Hero', 'status' => 'running', 'sections' => $live, 'sections_draft' => $draft]]),
            self::ok(['rows' => $rows])
        )->testPlan(self::EXP, [], '2026-03-10')['data'];

        self::assertSame(['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/config'], array_slice($this->sent[0], 0, 2));
        self::assertSame(['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/stats?days=180'], array_slice($this->sent[1], 0, 2));
        self::assertSame('headline', $answer['test']['section'], 'the one live section, not the draft');
        self::assertSame('adaptive', $answer['test']['allocation']);
        self::assertSame([['key' => 'a', 'control' => true, 'visitors' => 1000, 'conversions' => 30], ['key' => 'b', 'control' => false, 'visitors' => 950, 'conversions' => 40]], $answer['versions']);
        self::assertSame('2026-03-01', $answer['measured']['first_day'], 'the empty day and the removed variant do not start it');
        self::assertSame(10, $answer['measured']['days']);
        self::assertEqualsWithDelta(70 / 1950, $answer['measured']['baseline_rate'], 1e-12);
        self::assertEqualsWithDelta(200.0, $answer['measured']['visitors_per_day'], 1e-9, 'a week or more: the 7 whole days before today, not today\'s count so far');
        self::assertSame(['baseline' => 'measured', 'visitors_per_day' => 'measured'], $answer['source']);
        self::assertSame('2026-03-01', $answer['plan']['start']);
        self::assertSame(2, $answer['plan']['variants']);
        self::assertSame(950, $answer['plan']['progress']['visitors_per_variant'], 'the variant furthest behind');
    }

    public function testAnExperimentWithSeveralSectionsIsToldWhichToPlan(): void
    {
        $sections = [
            ['key' => 'headline', 'variants' => [['key' => 'a'], ['key' => 'b']]],
            ['key' => 'button', 'variants' => [['key' => 'red'], ['key' => 'green'], ['key' => 'blue']]],
        ];
        foreach ([[], ['section' => 'footer']] as $params) {
            try {
                $this->controller(self::config($sections))->testPlan(self::EXP, $params, '2026-03-10');
                self::fail('planned without knowing which section');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('section', $e->getFieldErrors());
                self::assertStringContainsString('headline, button', $e->getFieldErrors()['section']);
            }
        }
        $this->sent = [];
        $answer = $this->controller(self::config($sections), self::ok(['rows' => [self::statsRow('2026-03-09', 'headline', 'a', 500, 5)]]))
            ->testPlan(self::EXP, ['section' => 'button', 'baseline' => '2', 'visitors_per_day' => '900'], '2026-03-10')['data'];
        self::assertSame('button', $answer['test']['section']);
        self::assertSame(3, $answer['plan']['variants']);
        self::assertSame([0, 0, 0], array_column($answer['versions'], 'visitors'), "the other section's rows are not this one's");
    }

    public function testADraftWithNoStatsIsPlannedFromTheFiguresGiven(): void
    {
        $draft = [['key' => 'hero', 'variants' => [['key' => 'a'], ['key' => 'b']]]];
        try {
            $this->controller(self::config($draft, 'sections_draft'), self::ok(['rows' => []]))->testPlan(self::EXP, [], '2026-03-10');
            self::fail('planned with nothing to plan from');
        } catch (ValidationException $e) {
            self::assertSame(['baseline', 'visitors_per_day'], array_keys($e->getFieldErrors()));
        }

        $answer = $this->controller(self::config($draft, 'sections_draft'), self::ok(['rows' => []]))
            ->testPlan(self::EXP, ['baseline' => '3.2', 'visitors_per_day' => '4000'], '2026-03-10')['data'];
        self::assertSame(['baseline' => 'given', 'visitors_per_day' => 'given'], $answer['source']);
        self::assertSame('fixed', $answer['plan']['settings']['rule'], 'Maxx calls with its own rule, not the split test results\'');
        self::assertSame('hero', $answer['test']['section']);
        self::assertSame('2026-03-10', $answer['plan']['start'], 'no stats yet: it starts today');
        self::assertNull($answer['measured']['first_day']);
        self::assertArrayNotHasKey('progress', $answer['plan'], 'nobody has seen it yet');

        $oneSided = $this->controller(self::config($draft, 'sections_draft'), self::ok(['rows' => []]))
            ->testPlan(self::EXP, ['baseline' => '3.2', 'visitors_per_day' => '4000', 'one_sided' => '1', 'correction' => 'none'], '2026-03-10')['data'];
        self::assertSame(1, $oneSided['plan']['settings']['sides']);
        self::assertLessThan($answer['plan']['visitors_needed_per_variant'], $oneSided['plan']['visitors_needed_per_variant']);
        self::assertEqualsWithDelta(0.032, $answer['plan']['baseline_rate'], 1e-12);
    }

    public function testTodayListedApartCountsTowardTheTotalsAndNotTheRate(): void
    {
        $section = [['key' => 'hero', 'variants' => [['key' => 'a', 'control' => true], ['key' => 'b']]]];
        $rows = [];
        // Nine whole days, 2026-03-01 to 03-09, 100 visitors a day to each
        // variant, and today so far apart: 30 and 20.
        for ($d = 1; $d <= 9; $d++) {
            $rows[] = self::statsRow(sprintf('2026-03-%02d', $d), 'hero', 'a', 100, 2);
            $rows[] = self::statsRow(sprintf('2026-03-%02d', $d), 'hero', 'b', 100, 3);
        }
        $todayRows = [self::statsRow('2026-03-10', 'hero', 'a', 30, 1), self::statsRow('2026-03-10', 'hero', 'b', 20, 0)];
        $apart = $this->controller(self::config($section), self::ok(['rows' => $rows, 'today' => ['date' => '2026-03-10', 'partial' => true, 'rows' => $todayRows]]))
            ->testPlan(self::EXP, [], '2026-03-10')['data'];
        $listed = $this->controller(self::config($section), self::ok(['rows' => [...$rows, ...$todayRows]]))
            ->testPlan(self::EXP, [], '2026-03-10')['data'];

        self::assertEqualsWithDelta(200.0, $apart['measured']['visitors_per_day'], 1e-9, 'a week of whole days before today, today left out');
        self::assertSame([930, 920], array_column($apart['versions'], 'visitors'), "today's visitors are in the totals");
        self::assertSame([19, 27], array_column($apart['versions'], 'conversions'));
        self::assertSame(10, $apart['measured']['days']);
        self::assertSame($apart, $listed, 'today read the same whether listed apart or among the rows');
    }

    public function testBeforeAWeekTheRateIsOverItsWholeDays(): void
    {
        $section = [['key' => 'hero', 'variants' => [['key' => 'a'], ['key' => 'b']]]];
        $rows = [self::statsRow('2026-03-07', 'hero', 'a', 120, 2), self::statsRow('2026-03-08', 'hero', 'b', 90, 1), self::statsRow('2026-03-09', 'hero', 'a', 90, 1)];
        $answer = $this->controller(self::config($section), self::ok(['rows' => $rows, 'today' => ['date' => '2026-03-10', 'partial' => true, 'rows' => [self::statsRow('2026-03-10', 'hero', 'b', 5, 0)]]]))
            ->testPlan(self::EXP, [], '2026-03-10')['data'];
        self::assertEqualsWithDelta(100.0, $answer['measured']['visitors_per_day'], 1e-9, '300 visitors over the 3 whole days');
        self::assertSame(4, $answer['measured']['days']);

        $startedToday = $this->controller(self::config($section), self::ok(['rows' => [], 'today' => ['date' => '2026-03-10', 'partial' => true, 'rows' => [self::statsRow('2026-03-10', 'hero', 'a', 40, 1), self::statsRow('2026-03-10', 'hero', 'b', 35, 1)]]]))
            ->testPlan(self::EXP, [], '2026-03-10')['data'];
        self::assertEqualsWithDelta(75.0, $startedToday['measured']['visitors_per_day'], 1e-9, 'no whole day yet: today so far');
        self::assertSame('2026-03-10', $startedToday['measured']['first_day']);
    }

    /** @return iterable<string, array{0: list<array{0: int, 1: string}>, 1: class-string<\Throwable>}> */
    public static function plansMaxxCannotAnswer(): iterable
    {
        $section = [['key' => 'hero', 'variants' => [['key' => 'a'], ['key' => 'b']]]];
        yield 'a stats row with a count that is not a whole number' => [[self::config($section), self::ok(['rows' => [self::statsRow('2026-03-09', 'hero', 'a', 10, 1), ['date' => '2026-03-09', 'section_key' => 'hero', 'variant_key' => 'b', 'assignments' => '10', 'conversions' => 1]]])], UpstreamUnavailableException::class];
        yield 'a stats row with no date' => [[self::config($section), self::ok(['rows' => [['section_key' => 'hero', 'variant_key' => 'a', 'assignments' => 10, 'conversions' => 1]]])], UpstreamUnavailableException::class];
        yield 'stats with no rows list' => [[self::config($section), self::ok(['days' => 180])], UpstreamUnavailableException::class];
        yield 'a today that is not an object' => [[self::config($section), self::ok(['rows' => [], 'today' => 'none'])], UpstreamUnavailableException::class];
        yield 'a today with no rows list' => [[self::config($section), self::ok(['rows' => [], 'today' => ['date' => '2026-03-10', 'partial' => true]])], UpstreamUnavailableException::class];
        yield 'a today row with a count that is not a whole number' => [[self::config($section), self::ok(['rows' => [], 'today' => ['rows' => [['date' => '2026-03-10', 'section_key' => 'hero', 'variant_key' => 'a', 'assignments' => 1.5, 'conversions' => 0]]]])], UpstreamUnavailableException::class];
        yield 'a section with no variants list' => [[self::config([['key' => 'hero']])], UpstreamUnavailableException::class];
        yield 'a section with one variant' => [[self::config([['key' => 'hero', 'variants' => [['key' => 'a']]]])], ConflictException::class];
        yield 'an experiment with no sections' => [[self::config([])], ConflictException::class];
    }

    /**
     * @dataProvider plansMaxxCannotAnswer
     * @param list<array{0: int, 1: string}> $answers
     * @param class-string<\Throwable> $class
     */
    public function testAPlanMaxxCannotAnswerIsRefusedNotGuessed(array $answers, string $class): void
    {
        $this->expectException($class);
        $this->controller(...$answers)->testPlan(self::EXP, ['baseline' => '3', 'visitors_per_day' => '100'], '2026-03-10');
    }
}
