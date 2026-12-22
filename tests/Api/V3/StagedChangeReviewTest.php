<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\StagedChangeReview;
use PHPUnit\Framework\TestCase;

final class StagedChangeReviewTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> every write index.php lets a caller stage, its ids filled in */
    private static function stageable(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/api/v3/index.php');
        $from = strpos($source, '$stageableRouter = new Router();');
        $to = strpos($source, '$stagedChanges = fn()');
        self::assertIsInt($from);
        self::assertIsInt($to);
        $block = substr($source, $from, $to - $from);
        $routes = [];
        $registered = preg_match_all('/\$(?:r|stageableRouter)->(post|put|patch|delete)\(/', $block);
        $prefix = '';
        foreach (explode("\n", $block) as $line) {
            if (preg_match('/->group\(["\']([^"\']+)["\']/', $line, $m) === 1) {
                $prefix = $m[1];
            } elseif (preg_match('/\$(r|stageableRouter)->(post|put|patch|delete)\(\'([^\']*)\', \$stageable\)/', $line, $m) === 1) {
                $routes[] = [strtoupper($m[2]), ($m[1] === 'r' ? $prefix : '') . $m[3]];
            }
        }
        self::assertCount($registered, $routes, 'every registration was read');
        self::assertGreaterThan(70, count($routes));
        self::assertSame(1, preg_match('/\$crudMap = \[(.*?)\];/s', $source, $crud));
        preg_match_all("/'([a-z-]+)'\s*=>/", $crud[1], $resources);
        $out = [];
        foreach ($routes as [$method, $path]) {
            foreach (str_contains($path, '$resource') ? $resources[1] : [''] as $resource) {
                $out[] = [$method, (string) preg_replace('/\{[^}]+\}/', '7', str_replace('$resource', $resource, $path))];
            }
        }

        return $out;
    }

    public function testEveryWriteThatCanBeStagedHasWords(): void
    {
        $missing = [];
        foreach (self::stageable() as [$method, $path]) {
            $words = StagedChangeReview::describe($method, $path);
            if ($words === null) {
                $missing[] = "$method $path";
                continue;
            }
            self::assertStringNotContainsString('{', $words['action'] . $words['noun'] . ($words['read'] ?? ''), "$method $path");
        }
        self::assertSame([], $missing, 'StagedChangeReview::ROUTES has no words for these');
    }

    public function testEveryRecordIsReadByAPathTheApiServes(): void
    {
        $served = array_flip(RouteInventory::served());
        $unserved = [];
        foreach (self::stageable() as [$method, $path]) {
            $read = StagedChangeReview::describe($method, $path)['read'] ?? null;
            if ($read !== null && !isset($served['GET ' . preg_replace('#/7(?=/|$)#', '/{}', $read)])) {
                $unserved[] = "$method $path reads $read";
            }
        }
        self::assertSame([], $unserved);
    }

    /** @return array<string, mixed> */
    private static function current(array $record, array $changes = []): array
    {
        return ['state' => 'read', 'record' => $record, 'note' => null, 'changes' => $changes, 'also' => null];
    }

    private static function change(array $payload, string $method = 'PUT', string $path = '/campaigns/7'): array
    {
        return ['change_id' => 'chg_' . str_repeat('a', 24), 'method' => $method, 'path' => $path, 'payload' => $payload];
    }

    /** @return array<string, array<string, mixed>> */
    private static function rows(array $change, array $current): array
    {
        return array_column(StagedChangeReview::build($change, $current, static fn (): ?string => null)['changes'], null, 'field');
    }

    public function testAFieldTheRecordDoesNotShowIsNotCalledEmpty(): void
    {
        $rows = self::rows(self::change(['unseen' => 'x', 'aff_campaign_url_2' => 'https://b.example/']), self::current(['aff_campaign_url_2' => null]));
        self::assertFalse($rows['unseen']['old_known']);
        self::assertTrue($rows['aff_campaign_url_2']['old_known']);
        self::assertNull($rows['aff_campaign_url_2']['old']);
    }

    public function testOnlyEqualValuesAreCalledTheSame(): void
    {
        $record = ['a' => '9.50000', 'b' => '0', 'c' => null, 'd' => '1e1', 'e' => ['y' => 1, 'x' => 2], 'f' => '0123', 'g' => true, 'name' => '1.10'];
        $rows = self::rows(
            self::change(['a' => 9.5, 'b' => '', 'c' => '', 'd' => '10', 'e' => ['x' => 2, 'y' => 1], 'f' => '123', 'g' => 1, 'name' => '1.1']),
            self::current($record)
        );
        self::assertSame(
            ['a' => true, 'b' => false, 'c' => false, 'd' => false, 'e' => true, 'f' => false, 'g' => true, 'name' => false],
            array_map(static fn (array $row): bool => $row['same'], $rows)
        );
    }

    public function testASecretIsNotShown(): void
    {
        $review = StagedChangeReview::build(
            self::change([], 'DELETE', '/users/7'),
            self::current(['user_name' => 'ann', 'ipqs_api_key' => 'live-secret']),
            static fn (): ?string => null
        );
        self::assertStringNotContainsString('live-secret', (string) json_encode($review));
        self::assertSame('ann', $review['record_name']);
    }

    public function testWhatAWriteEmptiesUnaskedIsShown(): void
    {
        $emptied = static fn (string $path, array $payload, array $record): array => array_map(
            static fn (array $row): array => [$row['old'], $row['new']],
            array_diff_key(self::rows(self::change($payload, 'PUT', $path), self::current($record)), $payload)
        );
        $link = ['click_cpc' => 0.5, 'click_cpa' => null];
        self::assertSame(['click_cpc' => ['0.5', null]], $emptied('/trackers/7', ['click_cpa' => '3'], $link));
        self::assertSame([], $emptied('/trackers/7', ['click_cpc' => '3'], $link), 'the other is empty already');
        self::assertSame([], $emptied('/trackers/7', ['click_cpa' => null], $link), 'none is set, so none is emptied');
        foreach ([0, '0', 0.0] as $zero) {
            self::assertSame(['click_cpc' => ['0.5', null]], $emptied('/trackers/7', ['click_cpa' => $zero], $link), 'a cost of 0 is a cost');
        }
        self::assertSame(['click_cpa' => ['0', null]], $emptied('/trackers/7', ['click_cpc' => '1'], ['click_cpc' => null, 'click_cpa' => 0]));
        $redirector = ['default_url' => 'https://d.example/', 'default_campaign' => null, 'default_lp' => null];
        self::assertSame(['default_url' => ['https://d.example/', null]], $emptied('/rotators/7', ['default_campaign' => 9], $redirector));
        self::assertSame([], $emptied('/rotators/7', ['name' => 'x'], $redirector));
        self::assertSame([], $emptied('/campaigns/7', ['default_campaign' => 9], $redirector));
        self::assertSame([], $emptied('/rotators/7', ['default_campaign' => 0, 'default_lp' => ''], $redirector), 'no default named');
        $monetized = ['default_url' => null, 'default_campaign' => 0, 'default_lp' => null, 'auto_monetizer' => 'true'];
        self::assertSame(['auto_monetizer' => ['true', null]], $emptied('/rotators/7', ['default_url' => 'https://e.example/'], $monetized));
        self::assertSame([], $emptied('/rotators/7', ['name' => 'x', 'default_url' => '', 'default_campaign' => null], $monetized));
        $both = ['default_url' => 'https://d.example/', 'default_campaign' => 9, 'default_lp' => null, 'auto_monetizer' => 'true'];
        self::assertSame([], $emptied('/rotators/7', ['default_campaign' => '9'], $both), 'the default it holds, sent again');
        self::assertSame(
            ['default_url' => ['https://d.example/', null], 'auto_monetizer' => ['true', null]],
            $emptied('/rotators/7', ['default_campaign' => 0], $both),
            'taking the campaign off takes the whole default'
        );
    }

    public function testANewAccountCurrencySaysThatPayoutsAreConverted(): void
    {
        $note = static fn (array $payload): ?string => StagedChangeReview::build(
            self::change($payload, 'PUT', '/users/7/preferences'),
            self::current(['user_account_currency' => 'USD', 'user_pref_limit' => 50]),
            static fn (): ?string => null
        )['note'];
        self::assertStringContainsString('payout is also converted', (string) $note(['user_account_currency' => 'EUR']));
        self::assertNull($note(['user_account_currency' => 'USD']));
        self::assertNull($note(['user_pref_limit' => 25]));
    }

    public function testALongValueIsShownWhole(): void
    {
        $long = str_repeat('x', 20000) . 'END';
        self::assertSame($long, self::rows(self::change(['n' => $long]), self::current([]))['n']['new']);
    }

    public function testTheDigestNamesTheChangeAndTheRecord(): void
    {
        $change = self::change(['aff_campaign_payout' => '1.00']);
        $current = self::current(['aff_campaign_payout' => '2.00', 'aff_campaign_url' => 'https://a.example/']);
        $shown = StagedChangeReview::digest($change, $current);
        $reordered = self::current(['aff_campaign_url' => 'https://a.example/', 'aff_campaign_payout' => '2.00']);
        self::assertSame($shown, StagedChangeReview::digest($change, $reordered), 'the order of the keys is no difference');

        $others = [
            'the write' => [self::change(['aff_campaign_payout' => '1.01']), $current],
            'the method' => [self::change(['aff_campaign_payout' => '1.00'], 'DELETE'), $current],
            'the path' => [self::change(['aff_campaign_payout' => '1.00'], 'PUT', '/campaigns/8'), $current],
            'another change' => [['change_id' => 'chg_' . str_repeat('b', 24)] + $change, $current],
            'the record' => [$change, self::current(['aff_campaign_payout' => '2.00', 'aff_campaign_url' => 'https://b.example/'])],
            'what a dry run says' => [$change, self::current($current['record'], ['status' => ['from' => 'active', 'to' => 'paused']])],
            'a record that went' => [$change, ['state' => 'gone', 'record' => null] + $current],
            'what a delete takes' => [$change, ['also' => ['cascade' => [['resource' => 'rules', 'count' => 1]]]] + $current],
        ];
        foreach ($others as $what => [$otherChange, $otherCurrent]) {
            self::assertNotSame($shown, StagedChangeReview::digest($otherChange, $otherCurrent), $what);
        }
    }

    public function testCountsThatMoveWithTrafficDoNotUndoAnApproval(): void
    {
        $goal = self::change(['payout' => '4'], 'PUT', '/goals/7/campaigns/9');
        self::assertSame(
            StagedChangeReview::digest($goal, self::current(['name' => 'Signup', 'live_outcomes' => 4])),
            StagedChangeReview::digest($goal, self::current(['name' => 'Signup', 'live_outcomes' => 5]))
        );
        $test = self::change(['goal' => ['type' => 'conversion']], 'PUT', '/maxx/experiments/exp_abcdefgh/goal');
        $record = ['key' => 'exp_abcdefgh', 'version' => 3, 'goal' => null, 'visitors' => 10];
        $shown = StagedChangeReview::digest($test, self::current($record));
        self::assertSame($shown, StagedChangeReview::digest($test, self::current(['visitors' => 11] + $record)));
        self::assertNotSame($shown, StagedChangeReview::digest($test, self::current(['version' => 4] + $record)));
        self::assertNotSame($shown, StagedChangeReview::digest($test, self::current(['goal' => ['type' => 'payout']] + $record)));
    }

    public function testCreditsAddedByTrafficDoNotUndoTheApprovalOfAModelsDelete(): void
    {
        $digest = static fn (int $credits, int $exports = 2): string => StagedChangeReview::digest(
            self::change([], 'DELETE', '/attribution/models/7'),
            ['also' => ['cascade' => [
                ['resource' => 'attribution-credits', 'count' => $credits],
                ['resource' => 'attribution-exports', 'count' => $exports],
            ]]] + self::current(['model_name' => 'Linear'])
        );
        self::assertSame($digest(4), $digest(5));
        self::assertNotSame($digest(0), $digest(1), 'none was shown, and now there are some');
        self::assertNotSame($digest(4), $digest(4, 3));
    }

    public function testFieldsReadAsWords(): void
    {
        self::assertSame(
            ['Payout', 'URL', 'Name', 'Category', 'URL 2', 'User'],
            array_map(StagedChangeReview::label(...), ['aff_campaign_payout', 'aff_campaign_url', 'aff_campaign_name', 'aff_network_id', 'landing_page_url_2', 'user_'])
        );
    }
}
