<?php

declare(strict_types=1);

namespace Prosper202\Cron;

use Prosper202\Http\FixedHostRoute;

/**
 * The hosted AutoCron service as this install calls it: Account › Settings,
 * the installer and the upgrade through autoCronUrl() and autoCronClient()
 * (functions-tracking202.php), and PUT /system/autocron.
 */
final class AutoCronService
{
    private const BASE = 'https://my.tracking202.com/api/v2/autocron/';

    /** @param string $installAddress the install owner's stored address (TrackingBaseUrl::build()), never the request's */
    public static function url(string $endpoint, string $installAddress): string
    {
        return self::BASE . $endpoint . '/' . base64_encode($installAddress);
    }

    /** @param ?\mysqli $db null when the database that keeps the switch-off key cannot be had */
    public static function client(?\mysqli $db): AutoCronClient
    {
        $keys = $db === null ? null : new MysqlAutoCronKeyStore($db);

        return new AutoCronClient($keys, static function (string $url, array $headers): string|false {
            $ch = curl_init();
            $result = FixedHostRoute::exec($ch, [
                CURLOPT_URL => $url,
                // The token and nonce go in headers, out of URL logs.
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RETURNTRANSFER => true,
                // Bound the wait so a slow/unreachable service can't hang the caller (e.g. install)
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
            ]);
            curl_close($ch);

            return is_string($result) ? $result : false;
        });
    }
}
