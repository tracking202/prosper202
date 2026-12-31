<?php

declare(strict_types=1);

namespace Tests\Agent;

use Api\V3\Controllers\JournalController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/** @group integration */
final class JournalIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 9881;
    private const OTHER = 9882;
    private const DAY = 86400;

    private JournalController $api;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_agent_journal WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        self::q('DELETE FROM 202_agent_journal WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        $this->api = new JournalController($db, self::USER);
    }

    public function testAProposalAChangeAndAnExperimentAreListedByStatusAndDateAndFoundByKeyword(): void
    {
        $now = time();
        $proposal = $this->add(['kind' => 'proposal', 'title' => 'Raise the Lisbon budget', 'tags' => ['budget', 'pt'], 'occurred_at' => $now - 3 * self::DAY]);
        $change = $this->add(['kind' => 'applied_change', 'title' => 'Budget up 20%', 'body' => 'From 50 to 60 a day', 'subject_type' => 'campaign',
            'subject_ref' => '7', 'related_id' => $proposal['id'], 'occurred_at' => $now - 2 * self::DAY]);
        $experiment = $this->add(['kind' => 'experiment', 'title' => 'Shorter headline', 'hypothesis' => 'A shorter headline lifts click-through',
            'metric' => 'ctr', 'expected' => '+10%', 'horizon_days' => 14, 'occurred_at' => $now - self::DAY]);

        self::assertSame(['proposed', 'applied', 'running'], [$proposal['status'], $change['status'], $experiment['status']]);
        self::assertSame($now + 13 * self::DAY, $experiment['ends_at']);
        self::assertSame([$experiment['id'], $change['id'], $proposal['id']], $this->ids([]));
        self::assertSame([$proposal['id']], $this->ids(['status' => 'proposed']));
        self::assertSame([$change['id']], $this->ids(['time_from' => (string) ($now - 2 * self::DAY - 5), 'time_to' => (string) ($now - self::DAY - 5)]));
        self::assertSame([$change['id'], $proposal['id']], $this->ids(['q' => 'BUDGET']));
        self::assertSame([$proposal['id']], $this->ids(['q' => 'budget lisbon']), 'every word must be there');
        self::assertSame([$proposal['id']], $this->ids(['tag' => 'pt']));
        self::assertSame([], $this->ids(['tag' => 'p']), 'a tag is matched whole');
        self::assertSame([$change['id']], $this->ids(['subject_type' => 'campaign', 'subject_ref' => '7']));
        self::assertSame([$change['id']], $this->ids(['q' => '20%']));
        self::assertSame([], $this->ids(['q' => '2%d']), 'a percent sign is itself');
        self::assertSame([], $this->ids(['q' => 'año']));

        $this->api->update($proposal['id'], ['status' => 'accepted', 'outcome' => 'Applied as entry ' . $change['id']]);
        self::assertSame([$proposal['id']], $this->ids(['status' => 'accepted']));
        self::assertSame('Raise the Lisbon budget', $this->api->get($proposal['id'])['data']['title'], 'what was not sent stays');
    }

    public function testRevenueIsProvisionalUntilThirtyDaysHavePassed(): void
    {
        $now = time();
        $young = $this->add(['kind' => 'applied_change', 'title' => 'New', 'revenue' => 120.5, 'currency' => 'USD', 'occurred_at' => $now - 29 * self::DAY]);
        $old = $this->add(['kind' => 'applied_change', 'title' => 'Old', 'revenue' => 80, 'currency' => 'USD', 'occurred_at' => $now - 31 * self::DAY]);
        self::assertSame(['provisional', $now + self::DAY, $now + 31 * self::DAY], [$young['revenue_state'], $young['confirm_from'], $young['confirm_by']]);
        self::assertSame([$old['id']], $this->ids(['confirm_due' => '1']));
        self::assertSame(['revenue_state'], $this->refused(fn () => $this->api->update($young['id'], ['revenue_state' => 'confirmed'])));

        self::assertSame('confirmed', $this->api->update($old['id'], ['revenue_state' => 'confirmed'])['data']['revenue_state']);
        self::assertSame([], $this->ids(['confirm_due' => '1']));
        self::assertSame(['revenue_state'], $this->refused(fn () => $this->api->update($old['id'], ['occurred_at' => $now])), 'a confirmed entry is not dated into the wait');
        $changed = $this->api->update($old['id'], ['revenue' => 70])['data'];
        self::assertSame(['provisional', 'USD', 70.0], [$changed['revenue_state'], $changed['currency'], $changed['revenue']], 'a new amount waits for its own confirmation');
        $none = $this->api->update($old['id'], ['revenue' => null])['data'];
        self::assertSame([null, null, null], [$none['revenue'], $none['currency'], $none['revenue_state']]);
    }

    /** @dataProvider refusedBodies */
    public function testABodyThatIsNotAnEntryIsRefusedByField(array $body, array $fields): void
    {
        self::assertSame($fields, $this->refused(fn () => $this->api->create($body)));
        self::assertSame([], $this->ids([]));
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function refusedBodies(): array
    {
        $note = ['kind' => 'note', 'title' => 'x'];

        return [
            'no kind' => [['title' => 'x'], ['kind']],
            'no title' => [['kind' => 'note', 'title' => ' '], ['title']],
            'a key it does not know' => [$note + ['colour' => 'red'], ['colour']],
            'another kind\'s status' => [$note + ['status' => 'running'], ['status']],
            'an experiment without its plan' => [['kind' => 'experiment', 'title' => 'x'], ['expected', 'horizon_days', 'hypothesis', 'metric']],
            'a horizon as text' => [$note + ['horizon_days' => '14'], ['horizon_days']],
            'revenue without a currency' => [$note + ['revenue' => 5], ['currency']],
            'a currency without revenue' => [$note + ['currency' => 'USD'], ['currency']],
            'a relation to no entry' => [$note + ['related_id' => 4294967295], ['related_id']],
            'tags as text' => [$note + ['tags' => 'a,b'], ['tags']],
            'a tag with a quote' => [$note + ['tags' => ['a"b']], ['tags.0']],
            'a date to come' => [$note + ['occurred_at' => 4102444800], ['occurred_at']],
            'a null body' => [$note + ['body' => null], ['body']],
        ];
    }

    public function testAnotherAccountsEntriesAreNotThere(): void
    {
        $entry = $this->add(['kind' => 'note', 'title' => 'Mine']);
        $other = new JournalController(self::$db, self::OTHER);
        self::assertSame([], $other->list([])['data']);
        self::assertSame([], $other->export([])['data']);
        self::assertSame(['related_id'], $this->refused(fn () => $other->create(['kind' => 'note', 'title' => 'x', 'related_id' => $entry['id']])));
        foreach ([fn () => $other->get($entry['id']), fn () => $other->update($entry['id'], ['title' => 'x']), fn () => $other->delete($entry['id'])] as $act) {
            try {
                $act();
                self::fail('another account\'s entry was reached');
            } catch (NotFoundException) {
            }
        }
        self::assertSame('Mine', $this->api->get($entry['id'])['data']['title']);
        $this->api->delete($entry['id']);
        self::assertSame([], $this->ids([]));
    }

    public function testTheExportIsTheWholeJournalInPages(): void
    {
        self::q('INSERT INTO 202_agent_journal (user_id, kind, status, title, body, tags, occurred_at, created_at, updated_at)'
            . " VALUES " . implode(', ', array_map(static fn (int $n): string => '(' . self::USER . ", 'note', 'noted', 'n$n', '', '[]', 1, 1, 1)", range(1, 1001))));
        $first = $this->api->export([]);
        self::assertCount(1000, $first['data']);
        $last = $this->api->export(['after_id' => (string) $first['export']['next_after_id']]);
        self::assertSame([['n1001'], null], [array_column($last['data'], 'title'), $last['export']['next_after_id']]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function add(array $body): array
    {
        return $this->api->create($body)['data'];
    }

    /**
     * @param array<string, string> $params
     * @return list<int>
     */
    private function ids(array $params): array
    {
        return array_column($this->api->list($params)['data'], 'id');
    }

    /** @return list<string> */
    private function refused(\Closure $act): array
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return array_map(strval(...), array_keys($e->getFieldErrors()));
        }
        self::fail('nothing was refused');
    }
}
