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
}
