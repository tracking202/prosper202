<?php

declare(strict_types=1);

namespace Tests\Backup;

use PHPUnit\Framework\TestCase;
use Prosper202\Backup\BackupFailed;
use Prosper202\Backup\BackupRunner;
use Prosper202\Backup\BackupSettings;
use Prosper202\Backup\BackupStatus;
use Prosper202\Backup\BackupStore;
use Prosper202\Backup\Destination;
use Prosper202\Backup\S3Client;

/** When a backup is due, when its absence is said, what the settings take, and how a request to S3 is signed. */
final class BackupScheduleTest extends TestCase
{
    private const DAY = 1791417600; // 2026-10-08 00:00 UTC

    public function testTheDaysBackupIsDueOnceFromItsHour(): void
    {
        self::assertSame(0, self::DAY % 86400);
        $settings = new BackupSettings(true, 3);
        $at = self::DAY + 3 * 3600;
        $cases = [
            'never made' => [null, null, $at, true],
            'yesterday\'s stands until the hour' => [$at - 86400, $at - 86400, $at - 1, false],
            'the hour has come' => [$at - 86400, $at - 86400, $at, true],
            'made today' => [$at + 60, $at + 60, $at + 7200, false],
            'the hour was missed' => [$at - 86400, $at - 86400, $at + 40000, true],
            'yesterday was missed too' => [$at - 3 * 86400, $at - 3 * 86400, $at - 3600, true],
            'failed a moment ago' => [$at - 86400, $at + 60, $at + 3600, false],
            'failed an hour ago' => [$at - 86400, $at + 60, $at + 3660, true],
        ];
        foreach ($cases as $what => [$ok, $attempt, $now, $due]) {
            self::assertSame($due, BackupRunner::isDue($settings, $ok, $attempt, $now), $what);
        }
        self::assertFalse(BackupRunner::isDue(new BackupSettings(false, 3), null, null, $at), 'switched off');
    }

    public function testAFailedStoppedOrMissingBackupIsSaid(): void
    {
        $on = new BackupSettings(true, 3, enabledAt: self::DAY);
        $off = new BackupSettings();
        $run = static fn (string $status, ?string $error = null): array
            => ['status' => $status, 'started_at' => self::DAY, 'error' => $error];
        $now = self::DAY + 3600;

        self::assertNull(BackupStatus::problem($off, null, null, false, $now));
        self::assertNull(BackupStatus::problem($on, null, null, false, $now), 'just switched on');
        self::assertNull(BackupStatus::problem($on, $run('ok'), self::DAY, false, $now));
        self::assertNull(BackupStatus::problem($on, $run('running'), null, true, $now + 1000000), 'a long one is'
            . ' running');
        self::assertStringContainsString('failed: No'
            . ' room.', (string) BackupStatus::problem($off, $run('failed', 'No room.'), self::DAY, false, $now));
        self::assertStringContainsString('stopped before it'
            . ' finished', (string) BackupStatus::problem($on, $run('running'), null, false, $now));
        self::assertStringContainsString('Check that the cron job'
            . ' runs', (string) BackupStatus::problem($on, $run('ok'), self::DAY, false, $now + 2 * 86400));
        self::assertStringContainsString('since it was switched'
            . ' on', (string) BackupStatus::problem($on, null, null, false, $now + 2 * 86400));
    }

    public function testSettingsThatWouldNotWorkAreRefusedByField(): void
    {
        self::assertSame([], (new BackupSettings())->errors());
        self::assertSame([], (new BackupSettings(directory: '/var/backups/p202'))->errors());
        $s3 = static fn (
            string $endpoint = 'https://s3.example',
            string $region = 'auto',
            string $bucket = 'my-bucket',
            string $prefix = 'a/b/'
        ): array => array_keys(
            (new BackupSettings(true, 0, Destination::S3, '', $endpoint, $region, $bucket, $prefix))->errors()
        );
        self::assertSame([], $s3());
        self::assertSame(['backup_s3_endpoint'], $s3('http://s3.example'));
        self::assertSame(['backup_s3_endpoint'], $s3('https://user:pass@s3.example'));
        self::assertSame(['backup_s3_endpoint'], $s3('https://s3.example/bucket'));
        self::assertSame(['backup_s3_region'], $s3('https://s3.example', ''));
        self::assertSame(['backup_s3_bucket'], $s3('https://s3.example', 'auto', 'My/Bucket'));
        self::assertSame(['backup_s3_prefix'], $s3('https://s3.example', 'auto', 'my-bucket', '../up/'));
        foreach (['relative', '/a/../b', '/a//b', '/a/'] as $directory) {
            $errors = (new BackupSettings(directory: $directory))->errors();
            self::assertSame(['backup_directory'], array_keys($errors), $directory);
        }
        self::assertSame(['backup_hour', 'backup_keep'], array_keys((new BackupSettings(true, 24, keep: 0))->errors()));
        self::assertSame(['backup_destination'], array_keys((new BackupSettings(destination: 'ftp'))->errors()));
    }

    /** Amazon's published example: "Signature Calculations for the Authorization Header", GET Bucket Lifecycle. */
    public function testARequestIsSignedAsAmazonsExampleIs(): void
    {
        $client = new S3Client(
            'https://examplebucket.s3.amazonaws.com',
            'us-east-1',
            'examplebucket',
            'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'
        );
        $headers = $client->signed('GET', '/', ['lifecycle' => ''], [], hash('sha256', ''), 1369353600);
        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, '
            . 'SignedHeaders=host;x-amz-content-sha256;x-amz-date, '
            . 'Signature=fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543',
            $headers['authorization']
        );
        self::assertStringNotContainsString('wJalr', print_r($client, true));
    }

    public function testAnEndpointInsideTheNetworkIsRefusedUnlessTheOperatorAllowsIt(): void
    {
        $url = 'https://127.0.0.1:9000/b/k?uploadId=x';
        $client = static fn (string $allow): S3Client
            => new S3Client('https://127.0.0.1:9000', 'r', 'b', 'a', 's', $allow);
        $options = $client('127.0.0.0/8')->pinnedOptions($url);
        self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertArrayNotHasKey(CURLOPT_HTTPGET, $options);
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('P202_WEBHOOK_ALLOW_NETWORKS');
        $client('')->pinnedOptions($url);
    }
}
