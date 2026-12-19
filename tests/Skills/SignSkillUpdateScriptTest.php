<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;
use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillUpdate;

/**
 * build/scripts/sign-skill-update.php writes envelopes the installer accepts,
 * and refuses to write one a release shipping the --against skills would
 * refuse.
 */
final class SignSkillUpdateScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('no sodium');
        }
        $this->dir = sys_get_temp_dir() . '/p202-sign-skill-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->dir, 0700));
        foreach (['old', 'new'] as $copy) {
            mkdir($this->dir . "/$copy/skill-text", 0700, true);
            copy(dirname(__DIR__, 2) . '/202-config/Skills/skills.json', $this->dir . "/$copy/skills.json");
            foreach (glob(dirname(__DIR__, 2) . '/202-config/Skills/skill-text/*.md') ?: [] as $file) {
                copy($file, $this->dir . "/$copy/skill-text/" . basename($file));
            }
        }
        $data = json_decode((string)file_get_contents($this->dir . '/new/skills.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($data['skills'] as $i => $skill) {
            if ($skill['id'] === 'chatgpt-ads') {
                $data['skills'][$i]['version'] = '1.1.0';
            }
        }
        file_put_contents($this->dir . '/new/skills.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($this->dir . '/new/skill-text/chatgpt-ads.md', "\nUpdated step.\n", FILE_APPEND);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && str_starts_with($this->dir, sys_get_temp_dir() . '/p202-sign-skill-')) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testASignedUpdateIsOneTheInstallerAccepts(): void
    {
        [$code, $public] = $this->runScript(['keygen', $this->dir . '/k.key'], []);
        self::assertSame(0, $code, $public);
        $env = ['P202_SKILL_SIGNING_KEY' => (string)file_get_contents($this->dir . '/k.key'), 'P202_SKILL_SIGNING_KEY_ID' => 'k-test'];

        [$code, $output] = $this->runScript(['sign', 'chatgpt-ads', '--from', $this->dir . '/new', '--against', $this->dir . '/old',
            '--min-prosper202', '1.9.81', '--notes', 'Step 3 changed.', '--out', $this->dir . '/env.json'], $env);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('does not list k-test', $output);

        $answer = (new SkillUpdate(['k-test' => trim($public)]))
            ->verify(trim((string)file_get_contents($this->dir . '/env.json')), 'chatgpt-ads', SkillBundle::load($this->dir . '/old'), '1.9.81');
        self::assertTrue($answer['ok'], $answer['problem'] ?? '');
        self::assertSame('1.1.0', $answer['version']);
        self::assertSame('Step 3 changed.', $answer['notes']);
    }

    public function testItRefusesWhatTheReleaseWouldRefuse(): void
    {
        $this->runScript(['keygen', $this->dir . '/k.key'], []);
        $env = ['P202_SKILL_SIGNING_KEY' => (string)file_get_contents($this->dir . '/k.key'), 'P202_SKILL_SIGNING_KEY_ID' => 'k-test'];

        [$code, $output] = $this->runScript(['sign', 'chatgpt-ads', '--from', $this->dir . '/old', '--against', $this->dir . '/old',
            '--min-prosper202', '1.9.81', '--out', $this->dir . '/env.json'], $env);
        self::assertSame(1, $code);
        self::assertStringContainsString('not newer than the 1.0.0', $output);
        self::assertFileDoesNotExist($this->dir . '/env.json');

        [$code, $output] = $this->runScript(['sign', 'chatgpt-ads', '--from', $this->dir . '/new', '--against', $this->dir . '/old',
            '--min-prosper202', '1.9.81'], ['P202_SKILL_SIGNING_KEY_ID' => 'k-test']);
        self::assertSame(1, $code);
        self::assertStringContainsString('must both be set', $output);

        [$code, $output] = $this->runScript(['keygen', $this->dir . '/k.key'], []);
        self::assertSame(1, $code);
        self::assertStringContainsString('not overwriting a key', $output);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function runScript(array $args, array $env): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/build/scripts/sign-skill-update.php'], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string)getenv('PATH')] + $env);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), (string)$output];
    }
}
