<?php

declare(strict_types=1);

namespace Prosper202\Repository\Mysql;

use Prosper202\Database\Connection;
use Prosper202\Repository\DeviceRepositoryInterface;
use Prosper202\Repository\DeviceType;
use Prosper202\Repository\StoredText;

final readonly class MysqlDeviceRepository implements DeviceRepositoryInterface
{
    /** browser_name, platform_name and device_name. */
    public const NAME_CHARS = 50;

    private IdQuery $ids;

    public function __construct(private Connection $conn)
    {
        $this->ids = new IdQuery($conn);
    }

    /**
     * A name as its column keeps it. The parser copies it out of the
     * visitor's User-Agent header, so a byte that is no UTF-8 is '?', as
     * MysqlLocationRepository stores a referer's (invariants/click.md
     * CLICK-20): sent as it came, a utf8mb4 connection stored the server's
     * own copy, which no lookup found again, or refused the row.
     */
    public static function storedName(string $name): string
    {
        return StoredText::chars(mb_scrub($name, 'UTF-8'), self::NAME_CHARS);
    }

    #[\Override]
    public function findOrCreateBrowser(string $name): int
    {
        if ($name === '') {
            return 0;
        }
        $name = $this->fit(self::storedName($name), self::NAME_CHARS, false);

        return $this->ids->first(
            'SELECT browser_id FROM 202_browsers WHERE browser_name = ?',
            's',
            [$name],
            'browser_id'
        ) ?? $this->ids->insert(
            'INSERT INTO 202_browsers SET browser_name = ?',
            's',
            [$name]
        );
    }

    #[\Override]
    public function findOrCreatePlatform(string $name): int
    {
        if ($name === '') {
            return 0;
        }
        $name = $this->fit(self::storedName($name), self::NAME_CHARS, false);

        return $this->ids->first(
            'SELECT platform_id FROM 202_platforms WHERE platform_name = ?',
            's',
            [$name],
            'platform_id'
        ) ?? $this->ids->insert(
            'INSERT INTO 202_platforms SET platform_name = ?',
            's',
            [$name]
        );
    }

    /**
     * The catalog is 202_device_models (202_devices is created by no install
     * path). The reports count a click by its model's type, so the type is
     * part of what is looked up.
     */
    #[\Override]
    public function findOrCreateDevice(string $name, DeviceType $type): int
    {
        if ($name === '') {
            return 0;
        }
        $name = $this->fit(self::storedName($name), self::NAME_CHARS, false);

        return $this->ids->first(
            'SELECT device_id FROM 202_device_models'
                . ' WHERE device_name = ? AND device_type = ?',
            'si',
            [$name, $type->value],
            'device_id'
        ) ?? $this->ids->insert(
            'INSERT INTO 202_device_models SET device_name = ?, device_type = ?',
            'si',
            [$name, $type->value]
        );
    }

    /** A stored cut, as the column receives it through this connection (StoredText::forConnection()). */
    private function fit(string $stored, int $width, bool $bytesColumn): string
    {
        return StoredText::forConnection($this->conn, $stored, $width, $bytesColumn);
    }
}
