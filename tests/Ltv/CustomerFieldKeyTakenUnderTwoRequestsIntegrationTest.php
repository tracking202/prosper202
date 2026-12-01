<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Tests\Support\StatementSchedules;
use Tests\Support\SteppedActors;

/**
 * Two requests that define one customer field key at once (POST /ltv/fields
 * twice): under every order of their statements one field is made and the
 * other request gets the refusal a request after it gets (field_key
 * already exists), never a server failure. Both pass findByKey() before
 * either writes; the UNIQUE key decides, and the loser asks the table with a
 * locking read.
 *
 * @group integration
 */
final class CustomerFieldKeyTakenUnderTwoRequestsIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use SteppedActors;

    private const USER = 874201;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            self::openActors('A', 'B');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::restActors();
            self::q('DELETE FROM 202_customer_fields WHERE user_id = ' . self::USER);
        }
        self::closeActors();
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    public function testTwoFieldsDefinedWithOneKeyAreOneFieldAndOneRefusal(): void
    {
        $define = static fn (string $who): callable => static fn (\ArrayObject $w): int => (new MysqlCustomerFieldRepository(new Connection(self::actor($who))))
            ->create(self::USER, ['field_key' => 'plan_tier', 'label' => 'Plan tier ' . $who]);
        $seen = StatementSchedules::explore(
            'two fields defined with one key are one field and one refusal',
            static function (): \ArrayObject {
                self::restActors();
                self::q('DELETE FROM 202_customer_fields WHERE user_id = ' . self::USER);

                return new \ArrayObject();
            },
            ['A' => $define('A'), 'B' => $define('B')],
            static function (\ArrayObject $w, array $ended): void {
                $refused = array_filter($ended, static fn (array $e): bool => $e[0] === 'threw');
                self::assertCount(1, $refused, 'one of the two is answered');
                $e = array_values($refused)[0][1];
                self::assertInstanceOf(LtvInputException::class, $e, $e::class . ': ' . $e->getMessage());
                self::assertSame('field_key', $e->field);
                self::assertStringContainsString('already exists', $e->getMessage());
                self::assertSame('1', (string) self::$db->query("SELECT COUNT(*) FROM 202_customer_fields WHERE user_id = " . self::USER . " AND field_key = 'plan_tier'")->fetch_row()[0]);
            },
            null,
            static fn (string $statement): bool => $statement === 'COMMIT' || str_contains($statement, '202_customer_fields')
        );
        // Each insert commits alone, so nothing waits: some schedule has both pass findByKey() and the second meet the key.
        self::assertGreaterThanOrEqual(6, $seen['schedules']);
    }
}
