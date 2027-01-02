<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\PrereleaseRepair;

/** The code a plan is made for: its version, what its step makes, and the files that will do it. */
final readonly class Target
{
    /** What an upgrade runs, from the install's root: these files and every PHP file in these directories. */
    private const array FILES = [
        '202-config/version.php',
        '202-config/functions-upgrade.php',
        '202-config/Database',
        '202-config/PaymentNotification/Shopify/SettlementSchema.php',
        '202-config/PaymentNotification/ProviderReceiptSchema.php',
        '202-config/Destinations/OpenAiDeliverySchema.php',
        '202-config/Notifications/NotificationSchema.php',
        '202-config/Conversion/Ledger/IngestionTime.php',
        '202-config/Conversion/PostbackAuth/SavedPostbackSchema.php',
        '202-config/Attribution/RollupCurrencySchema.php',
        '202-config/Delivery/OutboxSchema.php',
    ];

    public function __construct(
        public string $version,
        public string $revision,
        public string $package,
    ) {
    }

    /**
     * The files as they are on disk now, which a 1-click upgrade can have
     * replaced since this process loaded them.
     *
     * @throws \RuntimeException when one of them cannot be read
     */
    public static function onDisk(?string $root = null): self
    {
        $root ??= dirname(__DIR__, 3);
        $files = [];
        foreach (self::FILES as $path) {
            if (!is_dir($root . '/' . $path)) {
                $files[] = $path;
                continue;
            }
            $in = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $path, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($in as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files, SORT_STRING);
        $parts = [];
        foreach ($files as $path) {
            $hash = @hash_file('sha256', $root . '/' . $path);
            if ($hash === false) {
                throw new \RuntimeException('could not read ' . $path . ', which the upgrade runs');
            }
            $parts[] = $path . ' ' . $hash;
        }

        return new self(PrereleaseRepair::VERSION, PrereleaseRepair::revision(), PrereleaseRepair::fingerprint($parts));
    }
}
