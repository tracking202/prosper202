<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\CompanyConflictException;
use Prosper202\Ltv\MysqlCompanyRepository;

/**
 * Another request saves a company between this one's look for a clash and its
 * write: the refusal names the domain when the domain is what is taken and the
 * name when that is, in whatever language the server writes its messages.
 *
 * @group integration
 */
final class CompanyTakenMeanwhileIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990924;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_companies WHERE user_id = ' . self::USER);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_companies WHERE user_id = ' . self::USER);
    }

    protected function tearDown(): void
    {
        mysqli_report(MYSQLI_REPORT_STRICT);
    }

    private static function company(string $name, ?string $domain): int
    {
        return self::insert('INSERT INTO 202_companies SET user_id = ' . self::USER . ', name = ' . self::str($name)
            . ', normalized_name = ' . self::str(strtolower($name)) . ', domain = '
            . ($domain === null ? 'NULL' : self::str($domain)) . ', created_at = 1, updated_at = 1');
    }

    /** A connection on which $meanwhile runs just before the statement starting with $write is prepared. */
    private static function connection(string $language, int $mode, string $write, \Closure $meanwhile): Connection
    {
        $db = new class ($write, $meanwhile) extends \mysqli {
            public function __construct(private readonly string $write, private ?\Closure $meanwhile)
            {
                parent::__construct(
                    (string) getenv('P202_TEST_DB_HOST'),
                    (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                    (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
                );
            }

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->meanwhile !== null && str_starts_with(ltrim($query), $this->write)) {
                    ($this->meanwhile)();
                    $this->meanwhile = null;
                }

                return parent::prepare($query);
            }
        };
        self::assertTrue($db->query("SET SESSION lc_messages = '$language'"));
        mysqli_report($mode);

        return new Connection($db);
    }

    /** @return array<string, array{string, int}> the server's language, the error mode */
    public static function servers(): array
    {
        $api = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

        return [
            'English, a page' => ['en_US', MYSQLI_REPORT_STRICT],
            'English, the API' => ['en_US', $api],
            'German, a page' => ['de_DE', MYSQLI_REPORT_STRICT],
            'German, the API' => ['de_DE', $api],
        ];
    }

    private static function refusal(\Closure $write): string
    {
        try {
            $write();
        } catch (CompanyConflictException $taken) {
            return $taken->getMessage();
        }
        self::fail('the company was saved');
    }

    /** @dataProvider servers */
    public function testANewCompanyIsToldWhatIsTaken(string $language, int $mode): void
    {
        $create = static fn (string $name, string $domain, string $as) => self::refusal(
            static fn () => (new MysqlCompanyRepository(self::connection(
                $language,
                $mode,
                'INSERT INTO 202_companies',
                static fn () => self::company($as, $as === $name ? null : $domain)
            )))->create(self::USER, $name, $domain)
        );

        self::assertSame(
            'Domain acme.example already belongs to another company',
            $create('Acme', 'acme.example', 'Other')
        );
        self::assertSame('Company "Beta" already exists; use PATCH to modify it', $create('Beta', 'beta.example', 'Beta'));
    }

    /** @dataProvider servers */
    public function testAChangedCompanyIsToldWhatIsTaken(string $language, int $mode): void
    {
        $mine = self::company('Mine', 'mine.example');
        $change = static fn (string $name, string $domain, string $as, ?string $its) => self::refusal(
            static fn () => (new MysqlCompanyRepository(self::connection(
                $language,
                $mode,
                'UPDATE 202_companies SET',
                static fn () => self::company($as, $its)
            )))->update(self::USER, $mine, ['name' => $name, 'domain' => $domain])
        );

        self::assertSame(
            'Domain acme.example already belongs to another company',
            $change('Acme', 'acme.example', 'Other', 'acme.example')
        );
        // The domain sent is this company's own, so only the name is another's.
        self::assertSame(
            'Another company already uses that name; merge the two companies instead of renaming',
            $change('Beta', 'mine.example', 'Beta', null)
        );
    }
}
