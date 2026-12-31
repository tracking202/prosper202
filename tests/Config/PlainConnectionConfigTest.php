<?php

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\ConnectionFactory;
use Tests\Support\ScratchDir;

/**
 * The audit log opens the application's connection again, from the host, user,
 * password and database. A config that sets more than those up (TLS, a port,
 * a session setting) keeps its own connection, and every config this app has
 * shipped is one it may open again.
 */
final class PlainConnectionConfigTest extends TestCase
{
    private const OPEN = '$this->_connection = new mysqli($dbhost, $dbuser, $dbpass, $dbname);';

    private static int $made = 0;
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-plain-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        ScratchDir::remove($this->dir);
    }

    /** @return iterable<string, array{string}> */
    public static function shipped(): iterable
    {
        $root = dirname(__DIR__, 2);
        foreach (
            ['202-config-sample.php', 'build/staging-config.sample.php', 'build/test-install-config.php',
                'tests/Config/fixtures/202-config-sample-1.9.79.php.txt'] as $file
        ) {
            yield $file => [(string) file_get_contents($root . '/' . $file)];
        }
        yield 'errors silenced, no replica' => [self::config('@' . self::OPEN)];
        yield 'a fully qualified mysqli' => [self::config(str_replace('new mysqli', 'new \mysqli', self::OPEN))];
    }

    /** @dataProvider shipped */
    public function testAShippedConfigOpensPlainly(string $source): void
    {
        self::assertTrue(ConnectionFactory::opensPlainly($this->load($source)));
    }

    /** @return iterable<string, array{string}> */
    public static function customised(): iterable
    {
        yield 'a port' => [self::config('$this->_connection = new mysqli($dbhost, $dbuser, $dbpass, $dbname, 3307);')];
        yield 'another host variable' => [self::config('$this->_connection = new mysqli($writer, $dbuser, $dbpass, $dbname);')];
        yield 'a persistent host' => [self::config('$this->_connection = new mysqli("p:" . $dbhost, $dbuser, $dbpass, $dbname);')];
        yield 'a class of its own' => [self::config('$this->_connection = new MyDb($dbhost, $dbuser, $dbpass, $dbname);')];
        yield 'TLS' => [self::config('$this->_connection = mysqli_init(); $this->_connection->ssl_set(null, null, "ca.pem", null, null);'
            . ' $this->_connection->real_connect($dbhost, $dbuser, $dbpass, $dbname);')];
        yield 'a session setting' => [self::config(self::OPEN . ' $this->_connection->query("SET time_zone = \'+03:00\'");')];
        yield 'a setting inside an if' => [self::config(self::OPEN . ' if (true) { $this->_connection->foo(); }')];
        yield 'a host changed first' => [self::config('$dbhost = "db.internal"; ' . self::OPEN)];
        yield 'a helper called after' => [self::config(self::OPEN . ' $this->tune();')];
        yield 'no connection opened there' => [self::config('global $dbhost;')];
        yield 'a setting after the class' => [self::config(self::OPEN) . "\n\$db = null; \$db?->query('SET time_zone = \"+03:00\"');"];
        yield 'an option after the class, as a function' => [self::config(self::OPEN) . "\nif (false) { \\mysqli_options(\$db, 1, 1); }"];
    }

    /** @dataProvider customised */
    public function testAConfigThatSetsMoreUpDoesNot(string $source): void
    {
        self::assertFalse(ConnectionFactory::opensPlainly($this->load($source)));
    }

    public function testAClassThatIsNotThereIsNotPlain(): void
    {
        self::assertFalse(ConnectionFactory::opensPlainly('NoSuchConfigClass'));
    }

    private static function config(string $constructor): string
    {
        return "<?php\nclass DB {\n    private \$_connection;\n    private function __construct() {\n        // Opens the connection.\n"
            . '        global $dbhost; global $dbuser; global $dbpass; global $dbname;' . "\n        " . $constructor
            . "\n    }\n    public function getConnection() { return \$this->_connection; }\n}\n";
    }

    /** Load $source with its class under a name of its own, and without the part that connects. */
    private function load(string $source): string
    {
        $class = 'P202PlainConfig' . ++self::$made;
        $source = (string) preg_replace('/^class DB\b/m', 'class ' . $class, $source, -1, $renamed);
        self::assertSame(1, $renamed);
        $source = str_replace('DB::getInstance()', 'null', $source);
        file_put_contents($this->dir . '/' . $class . '.php', $source);
        (static function (string $p202File): void {
            try {
                require $p202File;
            } catch (\Error $e) {
                self::assertStringContainsString('on null', $e->getMessage());
            }
        })($this->dir . '/' . $class . '.php');

        return $class;
    }
}
