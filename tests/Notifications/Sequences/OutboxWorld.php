<?php

declare(strict_types=1);

namespace Tests\Notifications\Sequences;

use Prosper202\Database\Connection;
use Prosper202\Notifications\NotificationOutbox;
use Tests\Apps\Android\AndroidDatabase;

/**
 * The account the outbox's sequences run in: user 1's click 100, whose
 * traffic source has three places a postback goes. A and B are the two URLs
 * of one server pixel and each has a correction URL; C is a second pixel's
 * and has none, so its amendments are stored suppressed.
 *
 * A URL carries everything the network is told (which conversion, which
 * kind, what value), so what a network holds is read from the URLs fetched.
 */
trait OutboxWorld
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    /** [pixel, destination, host, has a correction URL] */
    private const PLACES = ['A' => [124, 0, 'a.example', true], 'B' => [124, 1, 'b.example', true], 'C' => [125, 0, 'c.example', false]];

    private string $errorLog = '';

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    protected function setUp(): void
    {
        $this->databaseSetUp();
        // The outbox logs every postback its sender refused; hundreds of them are not a test's output.
        $this->errorLog = (string) ini_set('error_log', '/dev/null');
        $this->click(100);
        self::fixture('DELETE FROM 202_ppc_account_pixels WHERE ppc_account_id = 70 AND pixel_type_id = 4');
        self::fixture("INSERT INTO 202_ppc_account_pixels SET pixel_id=124, ppc_account_id=70, pixel_type_id=4,
            pixel_code='https://a.example/r?conv=[[transactionid]]&v=[[payout]] https://b.example/r?conv=[[transactionid]]&v=[[payout]]'");
        self::fixture("INSERT INTO 202_ppc_account_pixels SET pixel_id=125, ppc_account_id=70, pixel_type_id=4, pixel_code='https://c.example/r?conv=[[transactionid]]&v=[[payout]]'");
    }

    /** @param callable(string): (bool|\Prosper202\Notifications\PostbackResult) $fetch */
    private static function outbox(\mysqli $db, \Closure $clock, callable $fetch): NotificationOutbox
    {
        return new NotificationOutbox(new Connection($db), $clock, $fetch, static function (int $pixel, int $destination): ?string {
            foreach (self::PLACES as [$p, $d, $host, $corrects]) {
                if ($p === $pixel && $d === $destination) {
                    return $corrects ? "https://$host/fix?conv=[[p202_conv_id]]&v=[[p202_goal_value]]&k=[[p202_notification]]&prev=[[p202_previous_value]]" : null;
                }
            }

            return null;
        });
    }

    /** An outbox for a write on the request path, which calls no one. */
    private static function writer(\mysqli $db, int $now): NotificationOutbox
    {
        return self::outbox($db, static fn (): int => $now, static fn (string $url) => throw new \LogicException("a write to the outbox fetched $url"));
    }

    private static function ledgerRow(int $conv, string $value): void
    {
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id = $conv, click_id = 100, campaign_id = 30, user_id = 1, click_payout = $value,
            click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:$conv:e', payable = 1, consent_withheld = 0");
    }

    /**
     * What a URL tells a network: at which place, about which conversion, what kind, and the value it should now hold.
     *
     * @return array{place: string, conv: int, kind: string, value: string}
     */
    private static function told(string $url): array
    {
        $parts = parse_url($url);
        parse_str((string) ($parts['query'] ?? ''), $q);
        foreach (self::PLACES as $place => [, , $host]) {
            if ($host === ($parts['host'] ?? '')) {
                return ['place' => $place, 'conv' => (int) $q['conv'], 'kind' => ($parts['path'] ?? '') === '/r' ? NotificationOutbox::KIND_REACHED : (string) $q['k'], 'value' => (string) $q['v']];
            }
        }
        throw new \LogicException("a postback went to $url, which is no place of this account");
    }

    /** @param array<string, mixed> $row */
    private static function placeOf(array $row): string
    {
        foreach (self::PLACES as $place => [$p, $d]) {
            if ($p === $row['pixel'] && $d === $row['destination']) {
                return $place;
            }
        }
        throw new \LogicException('a notification for pixel ' . $row['pixel'] . ' destination ' . $row['destination']);
    }
}
