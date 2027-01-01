<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/**
 * Backups as objects in a bucket, sent as they are made: nothing is written
 * to this server's disk. A backup longer than one part is a multipart upload,
 * which appears in the bucket only when it is completed.
 */
final class S3Destination implements Destination
{
    /** A bucket takes 10,000 parts, so this is backups up to 156 GB. */
    private const PART = 16777216;
    private const MAX_PARTS = 10000;

    private string $key = '';
    private string $buffer = '';
    private ?string $upload = null;
    /** @var list<string> */
    private array $etags = [];
    private int $bytes = 0;

    public function __construct(
        private readonly S3Client $client,
        private readonly string $prefix = '',
        private readonly int $part = self::PART,
    ) {
    }

    #[\Override]
    public function kind(): string
    {
        return self::S3;
    }

    #[\Override]
    public function begin(string $name): void
    {
        $this->key = $this->prefix . $name;
        $this->buffer = '';
        $this->etags = [];
        $this->bytes = 0;
        // A small object first: a wrong key or bucket fails before the
        // database is read. It stays, since the key may not be allowed to delete.
        $this->client->send(
            'PUT',
            $this->prefix . 'prosper202-write-check',
            [],
            'Prosper202 can write here.',
            ['content-type' => 'text/plain'],
            'Writing to the bucket ' . $this->client->bucket
        );
    }

    #[\Override]
    public function put(string $bytes): void
    {
        $this->bytes += strlen($bytes);
        $this->buffer .= $bytes;
        while (strlen($this->buffer) > $this->part) {
            $part = substr($this->buffer, 0, $this->part);
            $this->buffer = substr($this->buffer, $this->part);
            $this->sendPart($part);
        }
    }

    #[\Override]
    public function finish(BackupKey $key): string
    {
        if ($this->upload === null) {
            $this->client->send('PUT', $this->key, [], $this->buffer, self::type(), 'Uploading the backup');
        } else {
            $this->sendPart($this->buffer);
            $xml = '<CompleteMultipartUpload>';
            foreach ($this->etags as $i => $etag) {
                $xml .= '<Part><PartNumber>' . ($i + 1) . '</PartNumber><ETag>'
                    . htmlspecialchars($etag, ENT_XML1) . '</ETag></Part>';
            }
            try {
                $answer = $this->client->send(
                    'POST',
                    $this->key,
                    ['uploadId' => $this->upload],
                    $xml . '</CompleteMultipartUpload>',
                    ['content-type' => 'application/xml'],
                    'Completing the upload'
                );
                // This request alone can answer 200 and then an error.
                if (!str_contains($answer['body'], '<CompleteMultipartUploadResult')) {
                    throw new BackupFailed('Completing the upload on ' . $this->client->host() . ' failed: the answer'
                        . ' was an error.');
                }
            } catch (BackupFailed $e) {
                // An answer lost on the way back says nothing about the upload: the object does.
                if (!$this->isThere()) {
                    throw $e;
                }
            }
            $this->upload = null;
        }
        $this->buffer = '';
        if (!$this->isThere()) {
            throw new BackupFailed('The uploaded backup is not in the bucket as the ' . $this->bytes . ' bytes that'
                . ' were sent.');
        }

        return 's3://' . $this->client->bucket . '/' . $this->key;
    }

    #[\Override]
    public function abort(): void
    {
        $this->buffer = '';
        if ($this->upload === null) {
            return;
        }
        try {
            $this->client->send('DELETE', $this->key, ['uploadId' => $this->upload], '', [], 'Dropping the unfinished'
                . ' upload', [200, 204, 404]);
        } catch (\Throwable $e) {
            error_log('Backups: ' . $e->getMessage() . ' Its parts stay in the bucket until a lifecycle rule for'
                . ' incomplete uploads removes them.');
        }
        $this->upload = null;
    }

    #[\Override]
    public function holds(string $location): bool
    {
        $base = 's3://' . $this->client->bucket . '/' . $this->prefix;

        return str_starts_with($location, $base) && BackupName::is(substr($location, strlen($base)));
    }

    #[\Override]
    public function remove(string $location): void
    {
        if (!$this->holds($location)) {
            throw new BackupFailed('That is not a backup in this bucket.');
        }
        $key = substr($location, strlen('s3://' . $this->client->bucket . '/'));
        $this->client->send('DELETE', $key, [], '', [], 'Deleting the old backup', [200, 204, 404]);
    }

    private function isThere(): bool
    {
        $there = $this->client->send('HEAD', $this->key, [], '', [], 'Checking the uploaded backup', [200, 404]);

        return $there['status'] === 200 && ($there['headers']['content-length'] ?? '') === (string) $this->bytes;
    }

    private function sendPart(string $part): void
    {
        if ($this->upload === null) {
            $answer = $this->client->send('POST', $this->key, ['uploads' => ''], '', self::type(), 'Starting the'
                . ' upload');
            if (preg_match('#<UploadId>([^<]{1,1024})</UploadId>#', $answer['body'], $m) !== 1) {
                throw new BackupFailed('Starting the upload on ' . $this->client->host() . ' failed: no upload id was'
                    . ' given.');
            }
            $this->upload = html_entity_decode($m[1], ENT_XML1);
        }
        $number = count($this->etags) + 1;
        if ($number > self::MAX_PARTS) {
            throw new BackupFailed('The backup is larger than one upload can be (' . self::MAX_PARTS . ' parts).');
        }
        $answer = $this->client->send(
            'PUT',
            $this->key,
            ['partNumber' => (string) $number, 'uploadId' => $this->upload],
            $part,
            [],
            'Uploading part ' . $number
        );
        $etag = $answer['headers']['etag'] ?? '';
        if ($etag === '') {
            throw new BackupFailed('Uploading part ' . $number . ' to ' . $this->client->host() . ' failed: no ETag'
                . ' was given.');
        }
        $this->etags[] = $etag;
    }

    /** @return array<string, string> */
    private static function type(): array
    {
        return ['content-type' => 'application/octet-stream'];
    }
}
