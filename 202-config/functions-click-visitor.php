<?php

declare(strict_types=1);

/**
 * What a visitor's address and user agent say, for every reader of a click:
 * the click path (connect2.php) and the clicks an edge sends in
 * (Prosper202\Edge\EdgeVisitReader), which has no click-path bootstrap.
 */

use GeoIp2\Database\Reader;
use UAParser\Parser;

class PLATFORMS
{

    /**
     * The device for this click: the user agent's parse, cached per agent,
     * then this request's address verdict. botCheck() judges the address, so
     * its answer must stay out of an entry keyed by the agent, or the first
     * click from a listed range marks every later visitor with that agent as
     * a bot for as long as the entry lives.
     */
    public static function get_device_info($db, $detect, $ua_string = '')
    {
        global $memcacheWorking, $memcache;
        if (!$detect instanceof DeviceDetect) {
            $detect = new DeviceDetect();
        }

        if ($ua_string != '') {
            $detect->setUserAgent($ua_string);
        }
        $ua = $detect->getUserAgent();

        if ($memcacheWorking) {
            // Not "user-agent": entries under that subject name a device
            // model found by its name alone, of whatever type clicked first.
            // The code's version is in the namespace: the parse that makes
            // the entry is this code's, and it lives 30 days.
            $key = md5("user-agent-typed" . $ua . \Prosper202\Repository\LookupRepositoryFactory::cacheNamespace());
            $device_info = $memcache->get($key);

            // A miss as well: an entry without ua_device_family
            // (ClickBotDetector would parse the agent again), or without
            // ua_only, the mark of a parse with no address verdict in it
            // (another visitor's type 4).
            if (! is_array($device_info)
                || ! array_key_exists('ua_device_family', $device_info)
                || ! array_key_exists('ua_only', $device_info)
            ) {
                $device_info = PLATFORMS::parseUserAgentInfo($db, $detect);
                setCache($key, $device_info);
            }
        } else {
            $device_info = PLATFORMS::parseUserAgentInfo($db, $detect);
        }

        return PLATFORMS::applyAddressVerdict($db, $device_info, (string) $ua);
    }

    /**
     * What this request's address says: type 4 and the "Bot" device model
     * when it is in a range botCheck() lists, and, when $ua names an
     * assistant, whether the address is one its operator publishes
     * ('assistant', Prosper202\Click\AssistantClaim); the user agent's
     * parse unchanged otherwise. $arrived and $at are the visit's address and
     * time when it is not this request's (an edge click).
     */
    public static function applyAddressVerdict(
        $db,
        array $device_info,
        string $ua = '',
        ?string $arrived = null,
        ?int $at = null
    ): array {
        global $ip_address;

        if (!isset($ip_address) && $arrived === null) {
            $ip_address = \Prosper202\Http\VisitorIp::fromServer($_SERVER);
        }
        $address = $arrived ?? $ip_address;
        if (\Prosper202\Click\ClickBotDetector::isAgentForPerson($ua)) {
            // The address as the request gave it, not $ip_address, which the
            // privacy setting may have masked to a /24 or /48. With no
            // connection the lists cannot be read, so the claim is unknown.
            $device_info['assistant'] = ($db instanceof \mysqli
                ? \Prosper202\Click\AssistantClaim::forClick(
                    $db,
                    $ua,
                    $arrived ?? \Prosper202\Http\VisitorIp::fromServer($_SERVER),
                    $at ?? time()
                )
                : null) ?? \Prosper202\Click\AssistantClaim::UNKNOWN;
        }
        if (!$address || !PLATFORMS::botCheck($address)) {
            return $device_info;
        }

        $bot = \Prosper202\Repository\DeviceType::Bot;
        $device_info['device'] = \Prosper202\Repository\LookupRepositoryFactory::device($db)
            ->findOrCreateDevice('Bot', $bot);
        $device_info['type'] = (string) $bot->value;

        return $device_info;
    }

    /**
     * What the user agent alone says, as get_device_info() caches it per
     * agent: nothing here may depend on the request's address.
     */
    public static function parseUserAgentInfo($db, $detect)
    {
        $parser = Parser::create();
        $userAgent = $detect->getUserAgent() ?: '';
        $result = $parser->parse($userAgent);
        // Before the rewrite to Desktop/Bot below; ClickBotDetector reads it.
        $uaDeviceFamily = (string) $result->device->family;

        $device = $uaDeviceFamily;
        if ($detect->isTablet()) {
            $type = \Prosper202\Repository\DeviceType::Tablet;
        } elseif ($detect->isMobile()) {
            $type = \Prosper202\Repository\DeviceType::Mobile;
        } elseif ($uaDeviceFamily === 'Bot') {
            $type = \Prosper202\Repository\DeviceType::Bot;
        } else {
            $type = \Prosper202\Repository\DeviceType::Desktop;
            $device = 'Desktop';
        }

        $devices = \Prosper202\Repository\LookupRepositoryFactory::device($db);

        return [
            'browser' => $devices->findOrCreateBrowser((string) $result->ua->family),
            'platform' => $devices->findOrCreatePlatform((string) $result->os->family),
            'device' => $devices->findOrCreateDevice($device, $type),
            'type' => (string) $type->value,
            'ua_device_family' => $uaDeviceFamily,
            // Marks an entry with no address verdict in it; get_device_info()
            // treats a cached entry without it as a miss.
            'ua_only' => true,
        ];
    }

    /**
     * Whether the address is in a listed bot range. Takes the address as
     * ipAddress() returns it (an object with ->address) or as the plain string
     * VisitorIp::fromServer() returns, which rtr.php keeps in $ip_address: read
     * only as an object, a string answered "not a bot" on every rotator click.
     */
    public static function botCheck($ip)
    {
        global $memcacheWorking, $memcache;

        if (is_string($ip)) {
            $address = $ip;
            $ip = new stdClass();
            $ip->address = $address;
        }

        // The ranges below are this code's: its version is in the namespace.
        $ipBotKey = $ip && isset($ip->address)
            ? md5("ip-bot" . $ip->address . \Prosper202\Repository\LookupRepositoryFactory::cacheNamespace())
            : null;
        if ($memcacheWorking && $ipBotKey !== null) {
            $getFromCache = $memcache->get($ipBotKey);
        } else {
            $getFromCache = false;
        }

        if (!$getFromCache) {

            $ranges = [
                '199.60.28.0/24',
                '199.103.122.0/24',
                '192.197.157.0/24',
                '207.68.128.0/18',
                '157.54.0.0/15',
                '157.56.0.0/14',
                '157.60.0.0/16',
                '70.32.128.0/19',
                '172.253.0.0/16',
                '173.194.0.0/16',
                '209.85.128.0/17',
                '72.14.192.0/18',
                '66.249.64.0/19',
                '108.177.0.0/17',
                '64.233.160.0/19',
                '66.102.0.0/20',
                '216.239.32.0/19',
                '203.208.60.0/24',
                '66.249.64.0/19',
                '72.14.199.0/24',
                '209.85.238.0/24',
                '204.236.235.245',
                '75.101.186.145',
                '31.13.97.0/24',
                '31.13.99.0/24',
                '31.13.100.0/24',
                '66.220.144.0/20',
                '69.63.189.0/24',
                '69.63.190.0/24',
                '69.171.224.0/20',
                '69.171.240.0/21',
                '69.171.248.0/24',
                '173.252.73.0/24',
                '173.252.74.0/24',
                '173.252.77.0/24',
                '173.252.100.0/22',
                '173.252.104.0/21',
                '173.252.112.0/24',
                '17.0.0.0/8',
                '157.55.39.0/24'
            ];

            foreach ($ranges as $value) {
                if (PLATFORMS::check_ip_range($ip, $value)) {
                    if ($memcacheWorking && $ipBotKey !== null) {
                        setCache($ipBotKey, true);
                    }

                    return true;
                }
            }

            return false;
        }

        return true;
    }

    public static function check_ip_range($ip, $range)
    {
        // Check if IP object and address property exist
        if (!$ip || !isset($ip->address) || empty($ip->address)) {
            return false;
        }
        
        if (!str_contains((string) $range, '/')) {
            $range .= '/32';
        }
        [$range, $netmask] = explode('/', (string) $range, 2);
        $range_decimal = ip2long($range);
        $ip_decimal = ip2long($ip->address);
        $wildcard_decimal = 2 ** (32 - (int)$netmask) - 1;
        $netmask_decimal = ~$wildcard_decimal;
        return (($ip_decimal & $netmask_decimal) == ($range_decimal & $netmask_decimal));
    }
}

function getGeoData($ip)
{
    // Handle both string and object input
    if (is_string($ip)) {
        $ip_address = $ip;
    } else {
        $ip_address = $ip->address ?? '';
    }

    // Check if GeoIP2 Reader class exists
    if (!class_exists(\GeoIp2\Database\Reader::class)) {
        // Fallback to legacy method
        return [
            'country' => '',
            'country_code' => '',
            'is_european_union' => 'Unknown',
            'continent' => '',
            'city' => '',
            'region' => '',
            'region_code' => '',
            // The key every other answer carries (landing.php reads it): this
            // one said 'postal', so without the GeoIP library every landing
            // page script warned "Undefined array key".
            'postal_code' => ''
        ];
    }

    // Opened per lookup, so the lookup after a refresh's rename reads the new
    // file. One that will not open places nobody and the click goes on; the
    // log, Settings and the health probes say why.
    $reader = null;
    try {
        try {
            $reader = new Reader(\Prosper202\GeoIp\CityDatabase::PATH);
        } catch (\Exception $e) {
            error_log('getGeoData: the GeoIP database could not be opened (' . $e->getMessage()
                . '); this visitor is not placed');
            throw $e;
        }
        $record = $reader->city($ip_address);
        $country = $record->country->name;
        $country_code = $record->country->isoCode;
        // The library answers false for a country it does not know too.
        $is_european_union = $country === null ? null : $record->country->isInEuropeanUnion;
        $continent = $record->continent->name;
        $city = $record->city->name;
        $region = $record->mostSpecificSubdivision->name;
        $region_code = $record->mostSpecificSubdivision->isoCode;
        $postal = $record->postal->code;
    } catch (\Exception) {
        $record = '';
        $country = '';
        $country_code = '';
        $is_european_union = null;
        $continent = '';
        $city = '';
        $region = '';
        $region_code = '';
        $postal = '';
    }



    if ($record != "null") {
        if ($country == null) {
            $country = "Unknown country";
            $country_code = "non";
        }

        if ($is_european_union === null) {
            $is_european_union = "Unknown";

            //sometime continent is known as not Europe but EU status is still set as unknown
            if ($continent != null && $continent != 'Europe') {
                $is_european_union = false;
            }
        }

        if ($continent == null) {
            $continent = "Unknown continent";
        }

        if ($city == null) {
            $city = "Unknown city";
        }

        if ($region == null) {
            $region = "Unknown region";
            $region_code = 'non';
        }

        if ($postal == null) {
            $postal = "Unknown postal code";
        }
    }

    $geoData = [
        'country' => $country,
        'country_code' => $country_code,
        'is_european_union' => $is_european_union,
        'continent' => $continent,
        'region' => $region,
        'region_code' => $region_code,
        'city' => $city,
        'postal_code' => $postal
    ];

    $reader?->close();

    return $geoData;
}

function getIspData($ip)
{
    $ip_address = is_string($ip) ? $ip : ($ip->address ?? '');

    if ($ip_address === '') {
        return "Unknown ISP/Carrier";
    }

    // The ISP databases are user-uploaded (not shipped with the repo), so on
    // immutable container deployments P202_GEO_DIR points them at a persistent
    // volume instead of the ephemeral docroot. The shipped GeoLite2-City.mmdb
    // stays under CONFIG_PATH on purpose — it updates with the image.
    $geo_dir = getenv('P202_GEO_DIR') ?: CONFIG_PATH . '/geo';

    // Try GeoIP2 ISP database (.mmdb) first
    $mmdb_file = $geo_dir . '/GeoIP2-ISP.mmdb';
    if (file_exists($mmdb_file)) {
        try {
            $reader = new Reader($mmdb_file);
            $record = $reader->isp($ip_address);
            $isp = $record->isp ?: ($record->organization ?: 'Unknown ISP/Carrier');
            $reader->close();
            return $isp;
        } catch (\Exception) {
            // Fall through to legacy .dat fallback
        }
    }

    // Legacy GeoIPISP.dat fallback via PHP geoip extension
    $dat_file = $geo_dir . '/GeoIPISP.dat';
    if (file_exists($dat_file) && function_exists('geoip_org_by_name')) {
        $isp = @geoip_org_by_name($ip_address);
        if ($isp) {
            return $isp;
        }
    }

    return "Unknown ISP/Carrier";
}
