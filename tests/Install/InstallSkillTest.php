<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;

/**
 * Every installer command the docs, the install skill and the deployment
 * templates show is one the installer takes. The p202 commands of the skill
 * are held by TestInstallSkillCommandsExist in go-cli.
 */
final class InstallSkillTest extends TestCase
{
    private const SHOWN_IN = [
        '.claude/skills/install-prosper202/SKILL.md',
        'documentation/installing-from-a-terminal.md',
    ];

    public function testTheInstallerCommandsShownAreTheInstallers(): void
    {
        $root = dirname(__DIR__, 2);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/p202-install') . ' help', $help, $status);
        self::assertSame(0, $status);
        $options = [];
        $command = '';
        foreach ($help as $line) {
            if (preg_match('/^  ([a-z-]+)$/', $line, $m) === 1) {
                $command = $m[1];
            } elseif (preg_match_all('/--([a-z-]+)(=)?/', $line, $m, PREG_SET_ORDER) > 0 && $command !== '') {
                foreach ($m as $option) {
                    $options[$command][$option[1]] = isset($option[2]);
                }
            }
        }
        self::assertArrayHasKey('db-admin-user', $options['install'] ?? []);

        $checked = 0;
        foreach (self::SHOWN_IN as $file) {
            $text = str_replace("\\\n", ' ', (string) file_get_contents("{$root}/{$file}"));
            preg_match_all('#bin/p202-install ([^\n`]+)#', $text, $shown);
            foreach ($shown[1] as $line) {
                $words = preg_split('/\s+/', trim($line)) ?: [];
                $name = array_shift($words);
                self::assertArrayHasKey((string) $name, $options, "{$file} shows: {$line}");
                foreach ($words as $word) {
                    if (preg_match('/^--([a-z-]+)(=.+)?$/', $word, $m) !== 1) {
                        continue;
                    }
                    self::assertArrayHasKey($m[1], $options[$name], "{$file} shows: {$line}");
                    self::assertSame($options[$name][$m[1]], isset($m[2]), "{$file}: --{$m[1]} in {$line}");
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(15, $checked);
    }
}
