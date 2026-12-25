<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Prosper202\Security\PlaceholderSecret;

require_once dirname(__DIR__, 2) . '/202-config/functions-install-helpers.php';

final class PlaceholderSecretTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('P202_SECRETS_KEY');
        putenv('P202_SECRETS_KEY_FILE');
    }

    public function testTheSampleFilesPasswordIsOne(): void
    {
        $sample = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config-sample.php');
        self::assertSame(1, preg_match('/\$dbpass = \'([^\']+)\'/', $sample, $m));
        self::assertTrue(PlaceholderSecret::isPassword($m[1]));
        foreach (['changeme', 'Change-Me', 'PASSWORD', 'your_password_here'] as $known) {
            self::assertTrue(PlaceholderSecret::isPassword($known), $known);
        }
        foreach (['', 'root', 'passwords', 'k3Fp-29x!'] as $other) {
            self::assertFalse(PlaceholderSecret::isPassword($other), $other);
        }
    }

    public function testAKeyThatRepeatsOrCountsIsOneAndARandomOneIsNot(): void
    {
        foreach (
            [
            str_repeat('0', 64), str_repeat('ab', 32), str_repeat('0123456789abcdef', 4),
            str_repeat('00112233445566778899aabbccddeeff', 2), strtoupper(str_repeat('00112233445566778899aabbccddeeff', 2)),
            '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f', '',
            ] as $known
        ) {
            self::assertTrue(PlaceholderSecret::isKey($known), $known);
        }
        self::assertFalse(PlaceholderSecret::isKey('9f8e1c0b7d2a4f63e5b1c8d70a9f3e42617bd05c8e9a41f2b36d7c0e5f8a1b24'));
        for ($i = 0; $i < 1000; $i++) {
            self::assertFalse(PlaceholderSecret::isKey(bin2hex(random_bytes(32))));
        }
    }

    public function testTheInstallerRefusesASampleKeyFromTheEnvironmentOrItsFile(): void
    {
        self::assertNull(PlaceholderSecret::installRefusal('k3Fp-29x!'));
        self::assertStringContainsString('database password', (string) PlaceholderSecret::installRefusal('yourpasswordhere'));
        putenv('P202_SECRETS_KEY=' . str_repeat('0', 64));
        $said = (string) PlaceholderSecret::installRefusal('k3Fp-29x!');
        self::assertStringStartsWith('P202_SECRETS_KEY is a sample key', $said);
        self::assertStringNotContainsString('0000', $said);
        putenv('P202_SECRETS_KEY');
        $file = (string) tempnam(sys_get_temp_dir(), 'p202key');
        try {
            file_put_contents($file, str_repeat('ab', 32) . "\n");
            putenv('P202_SECRETS_KEY_FILE=' . $file);
            self::assertStringStartsWith('P202_SECRETS_KEY_FILE is a sample key', (string) PlaceholderSecret::installRefusal('k3Fp-29x!'));
            file_put_contents($file, bin2hex(random_bytes(32)));
            self::assertNull(PlaceholderSecret::installRefusal('k3Fp-29x!'));
        } finally {
            unlink($file);
        }
    }

    public function testTheAdminPasswordCannotBeOne(): void
    {
        $post = ['user_email' => 'a@example.com', 'user_name' => 'admin', 'user_pass' => 'changeme', 'verify_user_pass' => 'changeme'];
        self::assertStringContainsString('anyone would guess', install_validate_account($post, install_default_rules())['user_pass']);
        $post['user_pass'] = $post['verify_user_pass'] = 'k3Fp-29x!';
        self::assertSame('', install_validate_account($post, install_default_rules())['user_pass']);
    }

    public function testTheInstallPageAsksBeforeItMakesTheTables(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/install.php');
        $asks = strpos($source, 'PlaceholderSecret::installRefusal(');
        self::assertNotFalse($asks);
        self::assertMatchesRegularExpression('/if \(\(\$error\[\'general\'\] \?\? \'\'\) === \'\' && \$csrf_ok && \$placeholder === null && /', $source);
        $makes = strpos($source, 'InstallSchema::createOwner(');
        self::assertNotFalse($makes);
        self::assertGreaterThan($asks, $makes);
        self::assertSame($makes, strpos($source, 'InstallSchema::'), 'the first thing made');
    }
}
