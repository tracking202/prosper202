<?php

declare(strict_types=1);

namespace Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * The app image runs what README's "Apache tuned for click traffic" says: the
 * event MPM with PHP-FPM, no .htaccess lookups, short keep-alive, buffered
 * access logs. What it does under load is tests/live/image-load.sh, which the
 * Docker Image workflow runs; this holds what that run cannot see change.
 */
final class ProductionImageTuningTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function read(string $path): string
    {
        $source = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($source, $path);

        return $source;
    }

    /** @return list<string> the directives of an Apache file, comments and spacing aside */
    private static function directives(string $source): array
    {
        $lines = array_map(
            static fn (string $l): string => trim((string) preg_replace('/\s+/', ' ', $l)),
            explode("\n", $source)
        );

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== '' && $l[0] !== '#'));
    }

    /** @return list<string> the directives directly inside <$section> */
    private static function section(string $source, string $section): array
    {
        $lines = self::directives($source);
        $from = array_search("<$section>", $lines, true);
        self::assertIsInt($from, "<$section> is in the file");
        $name = explode(' ', $section)[0];
        $to = array_search("</$name>", array_slice($lines, $from, null, true), true);
        self::assertIsInt($to);

        return array_slice($lines, $from + 1, $to - $from - 1);
    }

    /** With AllowOverride None nothing reads a .htaccess file, so each one's rules are in the image's own. */
    public function testEveryShippedHtaccessIsInTheImagesConfiguration(): void
    {
        exec('git -C ' . escapeshellarg(self::ROOT) . " ls-files '*.htaccess'", $files, $status);
        self::assertSame(0, $status);
        self::assertGreaterThanOrEqual(3, count($files), 'the .htaccess files were found');
        $production = self::read('build/docker/apache-production.conf');
        $common = self::directives(self::read('build/docker/apache-common.conf'));
        self::assertContains('AllowOverride None', self::section($production, 'Directory /var/www/html'));

        foreach ($files as $file) {
            $directory = 'Directory /var/www/html/' . dirname($file);
            // Options +FollowSymLinks is the parent directory's; the engine's name is not case-sensitive.
            $rules = array_values(array_filter(
                self::directives(self::read($file)),
                static fn (string $l): bool => $l !== 'Options +FollowSymLinks'
            ));
            $rules = str_ireplace('RewriteEngine on', 'RewriteEngine On', $rules);
            if (in_array("<$directory>", $common, true)) {
                self::assertSame(['RewriteEngine On', 'RewriteRule .* - [F]'], $rules, "$file refuses every request");
                $section = self::section(self::read('build/docker/apache-common.conf'), $directory);
                self::assertContains('Require all denied', $section);
            } else {
                self::assertSame($rules, self::section($production, $directory), $file);
            }
        }
    }

    public function testTheAppStageRunsTheTuningAndTheDevelopmentStageDoesNot(): void
    {
        $production = self::directives(self::read('build/docker/apache-production.conf'));
        foreach (['KeepAlive On', 'MaxKeepAliveRequests 1000', 'BufferedLogs On', 'CGIPassAuth On'] as $directive) {
            self::assertContains($directive, $production);
        }
        self::assertContains('KeepAliveTimeout 2', self::directives(self::read('build/docker/apache-common.conf')));

        [$base, $app] = explode("\nFROM base AS app\n", self::read('Dockerfile'), 2);
        self::assertStringContainsString('a2enconf prosper202-common prosper202-development', $base);
        self::assertStringNotContainsString('prosper202-production', $base);
        foreach (
            ['a2dismod php mpm_prefork', 'a2enmod mpm_event proxy_fcgi', 'a2disconf docker-php prosper202-development',
                'a2enconf prosper202-production', "\nCMD [\"docker-serve.sh\"]\n"] as $line
        ) {
            self::assertStringContainsString($line, $app);
        }
    }

    /** php-fpm runs on the base image's libraries and extensions, so both are one PHP release. */
    public function testFpmIsTheBaseImagesRelease(): void
    {
        $dockerfile = self::read('Dockerfile');
        self::assertSame(1, preg_match('/^FROM php:(\d+\.\d+\.\d+)-apache AS base$/m', $dockerfile, $base));
        self::assertSame(1, preg_match('/^FROM php:(\d+\.\d+\.\d+)-fpm AS fpm-bin$/m', $dockerfile, $fpm));
        self::assertSame($base[1], $fpm[1]);
    }

    /** Each PHP worker holds one connection: MySQL takes them all, with room for the cron jobs. */
    public function testMysqlTakesEveryWorker(): void
    {
        self::assertSame(1, preg_match('/^ENV P202_PHP_WORKERS=(\d+)$/m', self::read('Dockerfile'), $workers));
        $fpm = self::read('build/docker/php-fpm.conf');
        self::assertStringContainsString("\npm.max_children = \${P202_PHP_WORKERS}\n", $fpm);
        self::assertSame(1, preg_match('/--max-connections=(\d+)/', self::read('docker-compose.coolify.yaml'), $mysql));
        self::assertGreaterThanOrEqual(2 * (int) $workers[1], (int) $mysql[1]);
    }
}
