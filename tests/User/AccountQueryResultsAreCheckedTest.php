<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Tests\Support\FakeMysqliConnection;

/**
 * The Account pages say "saved" only of what was written (CLAUDE.md #1).
 *
 * Their statements run through PageQueries, which throws on a failure
 * (LegacyDatabaseHelpersOnlyShrinkTest holds that no other call is left).
 * The two key handlers, which set the session beside the write, are pinned
 * by the first test; the currency re-pricing (a loop of writes) is executed
 * through the real Connection by the rest.
 */
final class AccountQueryResultsAreCheckedTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The two key handlers set the session and flash "updated" only after
     * the write, in its own try: a failed write throws past them.
     */
    public function testTheKeyChangesTellTheSessionOnlyWhatWasSaved(): void
    {
        $page = (string) file_get_contents(self::root() . '/202-account/account.php');
        $code = (string) preg_replace('/\s+/', '', implode('', array_map(static fn (\PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, \PhpToken::tokenize($page))));
        foreach ([
            "try{\$queries->write('UPDATE202_usersSETuser_api_key=?WHEREuser_id=?','si',[\$typedKey,(int)\$_SESSION['user_id']]);\$_SESSION['user_api_key']=\$typedKey;p202_account_flash('ok','YouhaveupdatedyourTracking202APIKey.');p202_account_redirect('202-account/account.php');}catch(\\Prosper202\\Database\\Exceptions\\QueryException\$failed){",
            "try{\$queries->write('UPDATE202_usersSETuser_stats202_app_key=?WHEREuser_id=?','si',[(string)\$_POST['user_stats202_app_key'],(int)\$_SESSION['user_id']]);\$_SESSION['user_stats202_app_key']=\$_POST['user_stats202_app_key'];p202_account_flash('ok','YouhaveupdatedyourStats202AppKey.');p202_account_redirect('202-account/account.php');}catch(\\Prosper202\\Database\\Exceptions\\QueryException\$failed){",
        ] as $shape) {
            self::assertStringContainsString($shape, $code);
        }
        self::assertSame(1, substr_count($code, "\$_SESSION['user_api_key']=\$typedKey"), 'the session key is set in one place');
        self::assertSame(1, substr_count($code, "\$_SESSION['user_stats202_app_key']=\$_POST"), 'and the app key in one');
        self::assertSame(1, preg_match_all('/\bp202_account_save_currency\(/', $page), 'the currency form saves through the one transaction');
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+`?202_aff_campaigns`?/i', $page, 'no campaign re-priced beside it');
    }

    private function campaigns(FakeMysqliConnection $db): void
    {
        $db->whenQueryContainsReturnRows('FROM `202_aff_campaigns`', [
            ['aff_campaign_id' => 1, 'aff_campaign_payout' => '10.00', 'aff_campaign_currency' => 'EUR', 'aff_campaign_foreign_payout' => '0.00'],
            ['aff_campaign_id' => 2, 'aff_campaign_payout' => '0.00', 'aff_campaign_currency' => 'EUR', 'aff_campaign_foreign_payout' => '0.00'],
            ['aff_campaign_id' => 3, 'aff_campaign_payout' => '5.00', 'aff_campaign_currency' => 'GBP', 'aff_campaign_foreign_payout' => '4.00'],
        ]);
    }

    public function testACurrencyChangeRepricesEveryCampaignInOneTransaction(): void
    {
        require_once self::root() . '/202-config/functions-account-ui.php';
        $db = new FakeMysqliConnection();
        $this->campaigns($db);
        $asked = [];
        p202_account_save_currency(new Connection($db), 7, 'USD', 'EUR', static function (string $currency, string $payout) use (&$asked): array {
            $asked[] = "$currency $payout";
            return ['exchange_payout' => (float) $payout * 1.1];
        });
        self::assertSame(['EUR 10.00', 'GBP 4.00'], $asked, 'a payout of 0 is not sent to the rate service');
        self::assertTrue($db->commitCalled);
        self::assertFalse($db->rollbackCalled);
        $updates = $db->statementsContaining('UPDATE `202_aff_campaigns`');
        self::assertCount(3, $updates);
        self::assertSame(['EUR', '10.00', '11', 1, 7], $updates[0]->boundValues, 'in the old account currency, which becomes the campaign\'s');
        self::assertSame(['EUR', '0.00', '0', 2, 7], $updates[1]->boundValues);
        self::assertSame(['4.4', 3, 7], $updates[2]->boundValues);
        self::assertSame(['USD', 7], $db->statementsContaining('UPDATE `202_users_pref`')[0]->boundValues);
        $recorded = $db->statementsContaining('INSERT INTO 202_currency_changes');
        self::assertCount(1, $recorded, 'the change is recorded in the same transaction');
        self::assertSame([7, 'EUR', 'USD'], [$recorded[0]->boundValues[0], $recorded[0]->boundValues[2], $recorded[0]->boundValues[3]]);
    }

    public function testARateTheServiceDidNotGiveWritesNothing(): void
    {
        require_once self::root() . '/202-config/functions-account-ui.php';
        // What getForeignPayout() answers for an unreachable service: the
        // missing value divided, so a payout of 0.
        foreach ([['exchange_payout' => 0], null, ['exchange_payout' => 'n/a'], []] as $answer) {
            $db = new FakeMysqliConnection();
            $this->campaigns($db);
            try {
                p202_account_save_currency(new Connection($db), 7, 'USD', 'EUR', static fn (): mixed => $answer);
                self::fail('a missing rate re-priced the campaigns: ' . json_encode($answer));
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                // A failed assertion is the test's verdict, never the error this catch is for.
                throw $failed;
            } catch (\RuntimeException $refused) {
                self::assertStringContainsString('did not answer with a payout', $refused->getMessage());
            }
            self::assertSame([], $db->statementsContaining('UPDATE'), 'nothing written, the currency included');
            self::assertFalse($db->beginTransactionCalled, 'and no transaction was opened for it');
        }
    }

    public function testAFailedCampaignWriteRollsTheCurrencyBack(): void
    {
        require_once self::root() . '/202-config/functions-account-ui.php';
        $db = new FakeMysqliConnection();
        $this->campaigns($db);
        $db->whenQueryContainsExecuteReturns('UPDATE `202_aff_campaigns` SET `aff_campaign_payout` = ? WHERE', false);
        try {
            p202_account_save_currency(new Connection($db), 7, 'USD', 'EUR', static fn (string $c, string $p): array => ['exchange_payout' => 2]);
            self::fail('a failed campaign write was reported as saved');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\Throwable $expected) {
        }
        self::assertSame(1, $db->statementsContaining('UPDATE `202_users_pref`')[0]->executeCount, 'the currency was written first');
        self::assertTrue($db->rollbackCalled, 'and rolled back with the campaigns');
        self::assertFalse($db->commitCalled);
    }
}
