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
use Prosper202\Stats\SplitTestAnalysis;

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
        yield 'a results window Maxx does not keep' => [fn (MaxxController $c) => $c->results(self::EXP, ['days' => '181']), 'days'];
        yield 'a results window that is not a number' => [fn (MaxxController $c) => $c->results(self::EXP, ['days' => '30d']), 'days'];
        yield 'a results confidence that is not a percent' => [fn (MaxxController $c) => $c->results(self::EXP, ['confidence' => '0.95']), 'confidence'];
        yield 'a results setting it does not take' => [fn (MaxxController $c) => $c->results(self::EXP, ['control' => 'b']), 'control'];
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

    /** @return array<string, mixed> */
    private static function experimentConfig(): array
    {
        return ['experiment' => [
            'key' => self::EXP, 'name' => 'Headline', 'status' => 'running', 'version' => 9, 'attribution_window_hours' => 24,
            'sections' => [['key' => 'hero', 'variants' => [['key' => 'new', 'control' => false], ['key' => 'old', 'control' => true]]]],
        ]];
    }

    /**
     * @param list<array{0: string, 1: string, 2: int, 3: int, 4: int}> $rows date, variant, assignments, conversions, config_version
     * @return array<string, mixed>
     */
    private static function statsOf(array $rows, ?int $version, ?string $at): array
    {
        return [
            'experiment_key' => self::EXP, 'days' => 180, 'results_version' => $version, 'results_changed_at' => $at,
            'rows' => array_map(static fn (array $r): array => [
                'date' => $r[0], 'section_key' => 'hero', 'variant_key' => $r[1], 'assignments' => $r[2],
                'conversions' => $r[3], 'reward_sum' => (float) $r[3], 'config_version' => $r[4],
            ], $rows),
        ];
    }

    /**
     * @param list<array{0: string, 1: string, 2: int, 3: int, 4: int}> $rows
     * @return array<string, mixed>
     */
    private static function settledStatsOf(array $rows, int $version, string $at, string $completeThrough): array
    {
        $stats = self::statsOf($rows, $version, $at) + ['complete_through' => $completeThrough];
        foreach ($stats['rows'] as &$row) {
            $row['current_setup'] = $row['config_version'] >= $version && $row['date'] > substr($at, 0, 10);
            $row['final'] = $row['date'] <= $completeThrough;
        }
        unset($row);

        return $stats;
    }

    private const SETTINGS = ['confidence' => 0.95, 'mde' => 0.1];

    public function testResultsReadTheConfigAndTheStatsAndCompareFromTheControl(): void
    {
        $rows = [];
        for ($d = 1; $d <= 9; $d++) {
            $date = sprintf('2026-12-%02d', $d);
            // Before the change on the 3rd, the variants converted otherwise. The
            // 3rd ends under version 9 but mixes both; the 4th is still version
            // 7, the edge not yet sent the change.
            $before = $d <= 4;
            $version = $d === 3 || $d >= 5 ? 9 : 7;
            $rows[] = [$date, 'old', 400, $before ? 80 : 20, $version];
            $rows[] = [$date, 'new', 1600, $before ? 20 : 104, $version];
        }
        $answer = $this->controller(self::ok(self::experimentConfig()), self::ok(self::settledStatsOf($rows, 9, '2026-12-03T15:30:00Z', '2026-12-09')))
            ->results(self::EXP, ['confidence' => '90']);

        self::assertSame(['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/config'], array_slice($this->sent[0], 0, 2));
        self::assertSame(['GET', MaxxClient::PATH . '/experiments/' . self::EXP . '/stats?days=180'], array_slice($this->sent[1], 0, 2));
        $data = $answer['data'];
        self::assertSame('2026-12-03', $data['counted_after']);
        self::assertSame(9, $data['results_version']);
        self::assertSame(5, $data['days_counted']);
        self::assertSame(4, $data['days_left_out']);
        $section = $data['sections'][0];
        self::assertSame('hero', $section['section_key']);
        self::assertSame(
            [['variant_key' => 'old', 'control' => true, 'visitors' => 2000, 'conversions' => 100], ['variant_key' => 'new', 'control' => false, 'visitors' => 8000, 'conversions' => 520]],
            $section['versions']
        );
        $analysis = $section['analysis'];
        self::assertSame('old', $analysis['versions'][0]['name']);
        self::assertTrue($analysis['settings']['adaptive']);
        self::assertSame(0.9, $analysis['settings']['confidence']);
        self::assertArrayNotHasKey('sample_ratio', $analysis);
        self::assertNotSame('srm', $analysis['verdict']['kind']);
        self::assertNotContains('edits_unknown', $data['warnings']);
    }

    public function testDaysLeftComeFromEachVariantsRecentWholeDays(): void
    {
        $now = gmmktime(12, 0, 0, 12, 10, 2026);
        $rows = [];
        for ($d = 1; $d <= 10; $d++) {
            // The 10th is today: half over, it would understate the traffic.
            $rows[] = [sprintf('2026-12-%02d', $d), 'old', $d === 10 ? 5 : 100, $d === 10 ? 0 : 5, 1];
            $rows[] = [sprintf('2026-12-%02d', $d), 'new', $d === 10 ? 5 : 300, $d === 10 ? 0 : 17, 1];
        }
        $data = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], self::settledStatsOf($rows, 1, '2026-11-01T00:00:00Z', '2026-12-09'), self::SETTINGS, 180, $now);
        $plan = $data['sections'][0]['analysis']['plan'];
        $need = $plan['visitors_needed_per_version'];
        self::assertGreaterThan(2700, $need);
        self::assertSame((int) max(ceil(($need - 900) / 100), ceil(($need - 2700) / 300)), $plan['more_days']);
        self::assertSame(400.0, $plan['visitors_per_day']);
        // Only the nine settled days count toward the runtime.
        self::assertSame(9.0, $plan['days_run']);
    }

    public function testADayWithoutRowsIsADayWithoutVisitorsAndStoppedTrafficHasNoDaysLeft(): void
    {
        $now = gmmktime(12, 0, 0, 12, 10, 2026);
        $rows = [];
        // Rows on the 1st to the 6th only: the 7th to the 9th had no visitors.
        for ($d = 1; $d <= 6; $d++) {
            $rows[] = [sprintf('2026-12-%02d', $d), 'old', 140, 7, 1];
            $rows[] = [sprintf('2026-12-%02d', $d), 'new', 420, 24, 1];
        }
        $data = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], self::settledStatsOf($rows, 1, '2026-11-01T00:00:00Z', '2026-12-09'), self::SETTINGS, 180, $now);
        // The 3rd to the 9th: four days of 140 and three of none.
        self::assertSame(320.0, $data['sections'][0]['analysis']['plan']['visitors_per_day']);

        $stopped = [];
        for ($d = 1; $d <= 2; $d++) {
            $stopped[] = [sprintf('2026-12-%02d', $d), 'old', 1400, 70, 1];
            $stopped[] = [sprintf('2026-12-%02d', $d), 'new', 4200, 240, 1];
        }
        $plan = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], self::settledStatsOf($stopped, 1, '2026-11-01T00:00:00Z', '2026-12-09'), self::SETTINGS, 180, $now)['sections'][0]['analysis']['plan'];
        self::assertNull($plan['visitors_per_day']);
        self::assertNull($plan['more_days']);
        self::assertNull($plan['more_days_to_call']);
    }

    public function testResultsWithoutChangeMetadataShowDescriptiveCountsAndWarn(): void
    {
        $rows = [['2026-12-01', 'old', 500, 25, 3], ['2026-12-01', 'new', 500, 30, 3], ['2026-12-01', 'gone', 50, 9, 3]];
        $stats = self::statsOf($rows, null, null);
        unset($stats['results_version'], $stats['results_changed_at']);
        $data = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], $stats, self::SETTINGS, 30, gmmktime(0, 0, 0, 12, 2, 2026));
        self::assertSame(1, $data['days_counted']);
        self::assertNull($data['counted_after']);
        self::assertContains('edits_unknown', $data['warnings']);
        self::assertContains('variants_not_in_config', $data['warnings']);
        self::assertContains('comparison_unconfirmed', $data['warnings']);
        self::assertNull($data['sections'][0]['analysis']);
        self::assertSame(500, $data['sections'][0]['versions'][1]['visitors']);
    }

    public function testAChangeInsideTheAttributionWindowIsWarnedOf(): void
    {
        $rows = [['2026-12-02', 'old', 500, 25, 4], ['2026-12-02', 'new', 500, 30, 4]];
        $stats = self::statsOf($rows, 4, '2026-12-01T20:00:00Z') + ['results_settle_hours' => 24];
        $data = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], $stats, self::SETTINGS, 30, gmmktime(12, 0, 0, 12, 2, 2026));
        self::assertContains('conversions_from_before_change', $data['warnings']);
        $later = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], $stats, self::SETTINGS, 30, gmmktime(12, 0, 0, 12, 4, 2026));
        self::assertNotContains('conversions_from_before_change', $later['warnings']);
    }

    public function testResultsUseOnlyFinalRowsOfTheCurrentSetup(): void
    {
        $stats = self::statsOf([
            ['2026-12-04', 'old', 50, 10, 9],
            ['2026-12-04', 'new', 200, 50, 9],
            ['2026-12-05', 'old', 200, 50, 9],
            ['2026-12-05', 'new', 50, 5, 9],
            ['2026-12-06', 'old', 70, 0, 9],
            ['2026-12-06', 'new', 160, 0, 9],
        ], 9, '2026-12-03T20:00:00Z') + [
            'complete_through' => '2026-12-05',
            'results_settle_hours' => 168,
        ];
        // The arrival-dated rows have the new version but can still include sales from earlier visits.
        $current = ['visit_dated' => true, 'final' => true, 'current_setup' => true];
        $earlier = ['visit_dated' => false, 'final' => true, 'current_setup' => false];
        $collecting = ['visit_dated' => true, 'final' => false, 'current_setup' => true];
        foreach ([$current, $current, $earlier, $earlier, $collecting, $collecting] as $i => $state) {
            $stats['rows'][$i] += $state;
        }
        $data = MaxxController::resultsOf(
            self::EXP,
            self::experimentConfig()['experiment'],
            $stats,
            self::SETTINGS,
            30,
            gmmktime(12, 0, 0, 12, 8, 2026)
        );
        $section = $data['sections'][0];
        self::assertSame(1, $data['days_counted']);
        self::assertSame(1, $data['days_left_out']);
        self::assertSame([50, 200], array_column($section['versions'], 'visitors'));
        self::assertSame([10, 50], array_column($section['versions'], 'conversions'));
        self::assertSame(250.0, $section['analysis']['plan']['visitors_per_day']);
        self::assertSame(2.0, $section['analysis']['plan']['days_run']);
        self::assertContains('conversions_from_before_change', $data['warnings']);
        self::assertContains('days_still_collecting', $data['warnings']);
    }

    public function testOlderStatsCannotCallAWinnerFromUnclassifiedMeasurements(): void
    {
        // A 168-hour window changed to 24 hours. All versions already match the newest config.
        $rows = [
            ['2026-12-04', 'old', 1000, 50, 9],
            ['2026-12-04', 'new', 1000, 200, 9],
            ['2026-12-05', 'old', 1000, 200, 9],
            ['2026-12-05', 'new', 1000, 50, 9],
            ['2026-12-06', 'old', 1000, 70, 9],
            ['2026-12-06', 'new', 1000, 160, 9],
        ];
        $legacy = self::statsOf($rows, 9, '2026-12-03T20:00:00Z');
        $classified = $legacy + ['results_settle_hours' => 168, 'complete_through' => '2026-12-05'];
        foreach ($classified['rows'] as $i => &$row) {
            $row['current_setup'] = $i < 2 || $i >= 4;
            $row['final'] = $i < 4;
        }
        unset($row);

        $experiment = self::experimentConfig()['experiment'];
        $now = gmmktime(12, 0, 0, 12, 13, 2026);
        $older = MaxxController::resultsOf(self::EXP, $experiment, $legacy, self::SETTINGS, 30, $now);
        $modern = MaxxController::resultsOf(self::EXP, $experiment, $classified, self::SETTINGS, 30, $now);
        $section = $older['sections'][0];
        self::assertSame(3, $older['days_counted']);
        self::assertSame([320, 410], array_column($section['versions'], 'conversions'));
        self::assertNull($section['analysis']);
        self::assertStringContainsString('final and from the current setup', $section['problems'][0]);
        self::assertContains('comparison_unconfirmed', $older['warnings']);
        self::assertSame(1, $modern['days_counted']);
        self::assertSame([50, 200], array_column($modern['sections'][0]['versions'], 'conversions'));
        self::assertNotNull($modern['sections'][0]['analysis']);
        self::assertNotContains('comparison_unconfirmed', $modern['warnings']);

        $masked = MaxxController::resultsAsSeenBy(['data' => $older], false);
        self::assertTrue($masked['masked']);
        $maskedSection = $masked['data']['sections'][0];
        self::assertSame([null, null], array_column($maskedSection['versions'], 'conversions'));
        self::assertSame([null, null], array_column($maskedSection['versions'], 'visitors'));
        self::assertNull($maskedSection['analysis']);
    }

    public function testOneMissingClassificationPreventsAComparison(): void
    {
        $stats = self::settledStatsOf([
            ['2026-12-04', 'old', 1000, 50, 9],
            ['2026-12-04', 'new', 1000, 200, 9],
        ], 9, '2026-12-03T20:00:00Z', '2026-12-04');
        foreach (['current_setup', 'final'] as $flag) {
            $incomplete = $stats;
            unset($incomplete['rows'][1][$flag]);
            $data = MaxxController::resultsOf(
                self::EXP,
                self::experimentConfig()['experiment'],
                $incomplete,
                self::SETTINGS,
                30,
                gmmktime(12, 0, 0, 12, 6, 2026)
            );
            self::assertSame([50, 200], array_column($data['sections'][0]['versions'], 'conversions'));
            self::assertNull($data['sections'][0]['analysis'], $flag);
            self::assertContains('comparison_unconfirmed', $data['warnings']);
        }
    }

    public function testExplicitCurrentSetupAllowsFinalRowsFromTheCreationDay(): void
    {
        $stats = self::statsOf([
            ['2026-12-03', 'old', 120, 10, 9],
            ['2026-12-03', 'new', 300, 20, 9],
        ], 9, '2026-12-03T20:00:00Z') + ['results_settle_hours' => 0];
        $stats['rows'][0] += ['current_setup' => true, 'final' => true];
        $stats['rows'][1] += ['current_setup' => true, 'final' => true];
        $data = MaxxController::resultsOf(
            self::EXP,
            self::experimentConfig()['experiment'],
            $stats,
            self::SETTINGS,
            30,
            gmmktime(12, 0, 0, 12, 4, 2026)
        );
        self::assertSame(1, $data['days_counted']);
        self::assertSame([120, 300], array_column($data['sections'][0]['versions'], 'visitors'));
        self::assertNotContains('conversions_from_before_change', $data['warnings']);
    }

    public function testExplicitUnknownSetupGivesFinalCountsWithoutComparingThem(): void
    {
        $stats = self::statsOf([
            ['2026-12-03', 'old', 120, 10, 9],
            ['2026-12-03', 'new', 300, 20, 9],
            ['2026-12-04', 'old', 90, 3, 9],
        ], null, null);
        $stats['rows'][0] += ['current_setup' => null, 'final' => true];
        $stats['rows'][1] += ['current_setup' => null, 'final' => true];
        $stats['rows'][2] += ['current_setup' => null, 'final' => false];
        $data = MaxxController::resultsOf(
            self::EXP,
            self::experimentConfig()['experiment'],
            $stats,
            self::SETTINGS,
            30,
            gmmktime(12, 0, 0, 12, 5, 2026)
        );
        self::assertSame([120, 300], array_column($data['sections'][0]['versions'], 'visitors'));
        self::assertNull($data['sections'][0]['analysis']);
        self::assertContains('edits_unknown', $data['warnings']);
        self::assertContains('days_still_collecting', $data['warnings']);
    }

    public function testAVariantWithNoVisitorsSinceTheChangeIsAProblemNotAnAnswer(): void
    {
        $rows = [['2026-12-05', 'old', 500, 25, 4]];
        $data = MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], self::settledStatsOf($rows, 4, '2026-12-01T20:00:00Z', '2026-12-05'), self::SETTINGS, 30, gmmktime(12, 0, 0, 12, 6, 2026));
        self::assertNull($data['sections'][0]['analysis']);
        self::assertSame(['new has no visitors yet.'], $data['sections'][0]['problems']);
    }

    public function testAnExperimentNotPublishedYetHasNoResultsToRead(): void
    {
        foreach ([null, []] as $sections) {
            try {
                MaxxController::resultsOf(self::EXP, ['sections' => $sections] + self::experimentConfig()['experiment'], self::statsOf([], null, null), self::SETTINGS, 30, gmmktime(12, 0, 0, 12, 6, 2026));
                self::fail('read ' . var_export($sections, true));
            } catch (ConflictException $e) {
                self::assertStringContainsString('no published sections', $e->getMessage());
            }
        }
    }

    public function testResultsForARoleWithoutCampaignDataHaveNoCounts(): void
    {
        $rows = [];
        for ($d = 1; $d <= 9; $d++) {
            $rows[] = [sprintf('2026-12-%02d', $d), 'old', 400, 20, 1];
            $rows[] = [sprintf('2026-12-%02d', $d), 'new', 1600, 107, 1];
        }
        $answer = ['data' => MaxxController::resultsOf(self::EXP, self::experimentConfig()['experiment'], self::settledStatsOf($rows, 1, '2026-11-01T00:00:00Z', '2026-12-09'), self::SETTINGS, 180, gmmktime(12, 0, 0, 12, 10, 2026))];
        self::assertSame($answer, MaxxController::resultsAsSeenBy($answer, true));

        $seen = MaxxController::resultsAsSeenBy($answer, false);
        self::assertTrue($seen['masked']);
        foreach ($seen['data']['sections'][0]['versions'] as $v) {
            self::assertNull($v['visitors']);
            self::assertNull($v['conversions']);
        }
        $analysis = $seen['data']['sections'][0]['analysis'];
        foreach ($analysis['versions'] as $v) {
            self::assertNull($v['visitors']);
            self::assertNull($v['conversions']);
        }
        self::assertNull($analysis['plan']['more_visitors']);
        self::assertNull($analysis['plan']['visitors_per_day']);
        // Rates as the reports show them: two decimals of a percent.
        self::assertSame(0.0669, $analysis['versions'][1]['conversion_rate']);
        self::assertSame(SplitTestAnalysis::masked($answer['data']['sections'][0]['analysis']), $analysis);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function unreadableResults(): iterable
    {
        $config = self::experimentConfig()['experiment'];
        $stats = self::statsOf([['2026-12-05', 'old', 500, 25, 4]], 4, '2026-12-01T20:00:00Z');
        yield 'sections that are not a list' => [['sections' => ['hero' => []]] + $config, $stats];
        yield 'a variant without its key' => [['sections' => [['key' => 'hero', 'variants' => [['control' => true]]]]] + $config, $stats];
        yield 'two variants with one key' => [['sections' => [['key' => 'hero', 'variants' => [['key' => 'a'], ['key' => 'a']]]]] + $config, $stats];
        yield 'two sections with one key' => [['sections' => [['key' => 'hero', 'variants' => [['key' => 'a']]], ['key' => 'hero', 'variants' => [['key' => 'b']]]]] + $config, $stats];
        yield 'no rows' => [$config, array_diff_key($stats, ['rows' => 1])];
        yield 'a change time in another form' => [$config, ['results_changed_at' => '2026-12-01 20:00:00'] + $stats];
        yield 'a change time missing' => [$config, ['results_changed_at' => null] + $stats];
        yield 'a version as text' => [$config, ['results_version' => '4'] + $stats];
        yield 'a date outside the calendar' => [$config, ['complete_through' => '2026-02-30'] + $stats];
        yield 'a negative settlement window' => [$config, ['results_settle_hours' => -1] + $stats];
        $row = $stats['rows'][0];
        foreach (['assignments' => '500', 'conversions' => -1, 'section_key' => null, 'date' => '2026-02-30', 'config_version' => null, 'variant_key' => 3, 'final' => null, 'current_setup' => 'false'] as $field => $value) {
            yield 'a row with ' . $field . ' ' . var_export($value, true) => [$config, ['rows' => [[$field => $value] + $row]] + $stats];
        }
        yield 'a row with assignments -1' => [$config, ['rows' => [['assignments' => -1] + $row]] + $stats];
    }

    /**
     * @dataProvider unreadableResults
     * @param array<string, mixed> $config
     * @param array<string, mixed> $stats
     */
    public function testAnswersResultsCannotReadAreMaxxsFaultNotAnEmptyTest(array $config, array $stats): void
    {
        try {
            MaxxController::resultsOf(self::EXP, $config, $stats, self::SETTINGS, 30, gmmktime(12, 0, 0, 12, 6, 2026));
            self::fail('read');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame('bad_response', $e->getDetails()['reason'] ?? null);
        }
    }
}
