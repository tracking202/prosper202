<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** The install's backup settings, as stored (202_backup_settings). The storage's keys are not among them. */
final class BackupSettings
{
    public const DEFAULT_KEEP = 7;
    public const MAX_KEEP = 365;

    public function __construct(
        public readonly bool $enabled = false,
        public readonly int $hour = 3,
        public readonly string $destination = Destination::LOCAL,
        public readonly string $directory = '',
        public readonly string $endpoint = '',
        public readonly string $region = '',
        public readonly string $bucket = '',
        public readonly string $prefix = '',
        public readonly int $keep = self::DEFAULT_KEEP,
        public readonly ?int $enabledAt = null,
        public readonly ?int $requestedAt = null,
        public readonly string $copiedKeyId = '',
    ) {
    }

    /**
     * What is wrong with settings typed into the form, by field.
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        $errors = [];
        if ($this->hour < 0 || $this->hour > 23) {
            $errors['backup_hour'] = 'Choose an hour from 0 to 23.';
        }
        if ($this->keep < 1 || $this->keep > self::MAX_KEEP) {
            $errors['backup_keep'] = 'Keep from 1 to ' . self::MAX_KEEP . ' backups.';
        }
        if ($this->destination === Destination::LOCAL) {
            if ($this->directory !== '' && preg_match('#^/[^\x00-\x1f]{1,499}$#D', $this->directory) !== 1) {
                $errors['backup_directory'] = 'Enter the directory\'s absolute path, such as /var/backups/prosper202.';
            } elseif (preg_match('#(^|/)\.\.?(/|$)|//|/$#', $this->directory) === 1) {
                $errors['backup_directory'] = 'Enter the path without "..", "//" or a "/" at its end.';
            }
        } elseif ($this->destination === Destination::S3) {
            $address = '#^https://[a-z0-9.-]+(:[0-9]{1,5})?$#D';
            if (strlen($this->endpoint) > 255 || preg_match($address, $this->endpoint) !== 1) {
                $errors['backup_s3_endpoint'] = 'Enter the storage\'s address as https://host, such as'
                    . ' https://s3.us-east-1.amazonaws.com, with no bucket or path.';
            }
            if (preg_match('/^[a-z0-9-]{1,64}$/D', $this->region) !== 1) {
                $errors['backup_s3_region'] = 'Enter the region as the storage names it, such as us-east-1 (auto on'
                    . ' Cloudflare R2).';
            }
            if (preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $this->bucket) !== 1) {
                $errors['backup_s3_bucket'] = 'Enter the bucket\'s name: 3 to 63 lower-case letters, digits, dots'
                    . ' and hyphens.';
            }
            if ($this->prefix !== '' && preg_match('#^([A-Za-z0-9_-][A-Za-z0-9._-]*/){1,8}$#D', $this->prefix) !== 1) {
                $errors['backup_s3_prefix'] = 'Enter a folder such as prosper202/, ending in "/", or leave it empty.';
            }
        } else {
            $errors['backup_destination'] = 'Choose where backups go: this server or S3-compatible storage.';
        }

        return $errors;
    }
}
