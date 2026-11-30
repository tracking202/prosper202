<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Destinations\SendResult;
use Tests\Apps\Android\AndroidDatabase;

/**
 * The account the queue's sequences run in: user 1 with three conversions
 * whose clicks they name, recorded as the API records one, and a platform
 * that answers every way a platform can (answer()).
 */
trait QueueWorld
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    /** @var list<int> the three conversions every sequence queues from */
    private static array $convs = [];

    private string $errorLog = '';

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    protected function setUp(): void
    {
        $this->databaseSetUp();
        // The queue logs every row it could not send; thousands of them are not this test's output.
        $this->errorLog = (string) ini_set('error_log', '/dev/null');
        foreach (['202_destinations', '202_destination_deliveries', '202_clicks_advance', '202_clicks_site', '202_site_urls', '202_ips', '202_ips_v6'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id = 1');
        self::fixture('DELETE FROM 202_users WHERE user_id = 1');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->campaign(31, null);
        self::$convs = [];
        foreach ([100, 101, 102] as $click) {
            $this->click($click);
            (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
                'click_id' => $click, 'payout' => '19.90', 'transaction_id' => 'ORD-' . $click, 'source' => 'api',
            ], MatchMethod::CLICK_ID);
        }
        self::$convs = array_map('intval', array_column(self::$db->query('SELECT conv_id FROM 202_conversion_logs WHERE user_id = 1 ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC), 'conv_id'));
        self::assertCount(3, self::$convs);
    }

    private static function answer(string $kind, int $now): SendResult
    {
        return match ($kind) {
            'D' => new SendResult(true, false, 204, ''),
            'R' => new SendResult(false, true, 503, 'the platform was busy'),
            'F' => new SendResult(false, false, 400, 'the platform refused: bad event'),
            'U' => new SendResult(false, true, null, 'no answer'),
            'W' => new SendResult(false, true, null, 'the click is too recent', [], [], $now + 900),
            'O' => new SendResult(false, true, null, SendResult::FOR_OPERATOR . 'connect the account', [], [], $now + 3600, true),
            'H' => new SendResult(false, false, null, 'withheld: nothing the platform could match', [], [], null, false, true),
            'X' => throw new \RuntimeException('the adapter broke'),
            'J' => throw new \JsonException('the body could not be encoded'),
            'C' => throw new QueryException('MySQL execute failed: Deadlock found when trying to get lock; try restarting transaction [errno 1213]'),
        };
    }
}
