<?php

declare(strict_types=1);

namespace Tests\Identity;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\Identity\VisitorWithdrawal;
use Prosper202\Security\PlaceholderSecret;

/** @group integration */
final class IdentityKeyRotationIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const NOW = 1_800_000_000;
    private const DAY = 86400;
    private Connection $conn;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        $db = self::requireScratch();
        foreach (['keys', 'visitors', 'signals', 'observations', 'merges'] as $table) {
            $db->query('TRUNCATE TABLE 202_identity_' . $table);
        }
        $db->query('TRUNCATE TABLE 202_clicks_visitor');
        $this->conn = new Connection($db);
    }

    /** A click with these signals, by an object of its own as a request is. */
    private function attach(int $click, IdentitySignal ...$signals): ?int
    {
        return $this->conn->transaction(
            fn (): ?int => (new IdentityGraph($this->conn))->attachClick(1, $click, self::NOW, array_values($signals))
        );
    }

    private static function vid(int $n): IdentitySignal
    {
        return new IdentitySignal(SignalType::VISITOR_COOKIE, sprintf('%032x', $n));
    }

    private static function one(string $sql): ?string
    {
        return self::requireScratch()->query($sql)->fetch_row()[0] ?? null;
    }

    private function rotateAt(int $now): array
    {
        return (new IdentityKeys($this->conn))->rotateDue($now, INF);
    }

    private function mintedAt(int $at): void
    {
        (new IdentityKeys($this->conn))->forUser(1);
        self::q('UPDATE 202_identity_keys SET created_at = ' . $at);
    }

    public function testAKeyIsReplacedWhenDueAndAReturningVisitorStaysOnePerson(): void
    {
        $this->mintedAt(self::NOW - IdentityKeys::HASH_KEY_LIFE);
        $person = $this->attach(1, self::vid(1));
        $this->attach(2, self::vid(2));
        self::assertSame(0, $this->rotateAt(self::NOW)['rotated'], 'not due yet');
        self::assertSame(1, $this->rotateAt(self::NOW + 1)['rotated']);
        self::assertSame($person, $this->attach(3, self::vid(1)), 'found under the old key');
        self::assertSame('1', self::one('SELECT COUNT(*) FROM 202_identity_signals WHERE key_no = 1'));

        self::assertSame(['rotated' => 0, 'retired' => 0, 'errors' => []], $this->rotateAt(self::NOW + IdentityKeys::OLD_KEY_KEPT));
        $report = $this->rotateAt(self::NOW + IdentityKeys::OLD_KEY_KEPT + 2);
        self::assertSame(['rotated' => 1, 'retired' => 1, 'errors' => []], $report);
        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_identity_signals WHERE key_no = 0'), 'the old rows aged out');
        self::assertSame($person, $this->attach(4, self::vid(1)), 'the row written under the new key carried them over');
        self::assertNotNull($this->attach(5, self::vid(2)));
        self::assertSame(
            '2',
            self::one("SELECT COUNT(DISTINCT visitor_key) FROM 202_clicks_visitor WHERE click_id IN (2, 5)"),
            'one who did not come back is a new visitor'
        );
    }

    public function testTheOldKeyIsGoneFromTheTableOnceItsRowsAre(): void
    {
        $this->mintedAt(self::NOW - IdentityKeys::HASH_KEY_LIFE - 1);
        $old = self::one('SELECT hash_key FROM 202_identity_keys');
        $this->rotateAt(self::NOW);
        self::assertSame($old, self::one('SELECT old_hash_key FROM 202_identity_keys'));
        $this->rotateAt(self::NOW + IdentityKeys::OLD_KEY_KEPT + 1);
        self::assertSame('0', self::one("SELECT COUNT(*) FROM 202_identity_keys WHERE '$old' IN (hash_key, old_hash_key, link_key)"));
    }

    public function testAQuarantineIsCarriedOver(): void
    {
        $this->mintedAt(self::NOW);
        $this->attach(1, self::vid(1));
        self::q('UPDATE 202_identity_signals SET quarantined_at = 5, merges = 9');
        (new IdentityKeys($this->conn))->rotateHashKey(1, self::NOW);
        $this->attach(2, self::vid(1));
        self::assertSame(['5', '9'], [self::one('SELECT quarantined_at FROM 202_identity_signals WHERE key_no = 1'), self::one('SELECT merges FROM 202_identity_signals WHERE key_no = 1')]);
        self::assertSame('2', self::one('SELECT COUNT(DISTINCT visitor_key) FROM 202_clicks_visitor'));
    }

    public function testOneWhoWithdrewBeforeOrAfterStaysOut(): void
    {
        $this->mintedAt(self::NOW);
        $this->attach(1, self::vid(1));
        $this->attach(2, self::vid(2));
        $before = new VisitorWithdrawal($this->conn);
        $before->ofClick(1, 1, sprintf('%032x', 1), self::NOW);
        (new IdentityKeys($this->conn))->rotateHashKey(1, self::NOW);

        self::assertTrue((new VisitorWithdrawal($this->conn))->isWithdrawn(1, sprintf('%032x', 1)));
        self::assertNull($this->attach(3, self::vid(1)));

        self::assertFalse((new VisitorWithdrawal($this->conn))->isWithdrawn(1, sprintf('%032x', 2)));
        (new VisitorWithdrawal($this->conn))->ofClick(1, 9, sprintf('%032x', 2), self::NOW);
        self::assertNull($this->attach(4, self::vid(2)));
        self::assertSame('0', self::one('SELECT COUNT(*) FROM 202_clicks_visitor'), 'the click linked under the old key was unlinked');
    }

    public function testASampleHashingKeyIsReplacedAtOnceAndASampleSigningKeyIsReported(): void
    {
        $this->mintedAt(self::NOW);
        self::q("UPDATE 202_identity_keys SET hash_key = '" . str_repeat('0', 64) . "'");
        self::assertSame(1, $this->rotateAt(self::NOW)['rotated']);
        self::assertFalse(PlaceholderSecret::isKey((string) self::one('SELECT hash_key FROM 202_identity_keys')));
        self::assertSame([], PlaceholderSecret::warnings($this->conn, 'k3Fp-29x!'));

        self::q("UPDATE 202_identity_keys SET link_key = '" . str_repeat('ab', 32) . "'");
        self::q("INSERT INTO 202_deployment_secrets SET secret_name = 'postback_token', secret_value = '" . str_repeat('1', 64)
            . "', created_at = 1 ON DUPLICATE KEY UPDATE secret_value = VALUES(secret_value)");
        $said = implode("\n", PlaceholderSecret::warnings($this->conn, 'yourpasswordhere'));
        self::assertStringContainsString('database password', $said);
        self::assertStringContainsString('not random: postback_token', $said);
        self::assertStringContainsString('identity-key rotate', $said);
        self::assertStringNotContainsString('abab', $said);
    }

    /** Whoever hashes a signal asks for both keys' hashes, or a rotation hides the old rows from them. */
    public function testNoReaderHashesUnderOneKeyOnly(): void
    {
        $found = [];
        foreach (['202-config', 'api', 'tracking202', '202-cronjobs', '202-account'] as $dir) {
            $files = new \RecursiveIteratorIterator(\Tests\Support\SourceScan::tree(dirname(__DIR__, 2) . '/' . $dir));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/\bIdentityGraph::hash\(|\bSELECT\b[^\'"]*\bhash_key\b/i', $source) === 1) {
                    $found[] = substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1);
                }
            }
        }
        self::assertSame(['202-config/Identity/IdentityKeys.php'], $found);
    }
}
