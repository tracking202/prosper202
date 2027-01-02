<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Redirects, pixels, postbacks and recording never read licence state: no
 * file but the listed ones names what reads it, and none of those is a click
 * script or a library one. A new reader is added here on purpose, after
 * asking what a licence that ran out would then stop.
 *
 * What a request loads and runs is LicenceServedIntegrationTest's to say.
 */
final class ClickPathNeverReadsTheLicenceTest extends TestCase
{
    /** Every way to read what this install is licensed for, by name, in any case. */
    private const string READS = '/InstallLicence|License\\\\+Entitlement|LicenceState|202_licence_|LICENCE_(?:ENTITLEMENT|REVOCATIONS|ANSWERS)'
        . '|licence(?:Entitlement|Revocations|Answers)\b|PaidLicence|ShellAccessCache|LicenceAnswerStore|ClickServerKeyValidator'
        . '|is_valid_api_key|require_valid_api_key|cliAccess/i';

    /** The files that name one of them, each with what it is for. */
    private const array READERS = [
        '202-account/administration.php' => 'Settings: shows the licence, and the paid-only sign-in ad switch',
        '202-account/ajax/messaging/_auth.php' => 'a comment: messaging is outside the licence gate',
        '202-account/licence.php' => 'Account › Licence',
        '202-config/Audit/AuditTables.php' => 'the tables\' names, which the audit log leaves out',
        '202-config/Database/Migration/Ladder.php' => 'names its tables in the plan of an upgrade',
        '202-config/Database/Schema/TableRegistry.php' => 'the tables\' names',
        '202-config/Database/Tables/SecretTables.php' => 'the tables',
        '202-config/Install/ConfigFile.php' => 'writes the two ids a hosted tenant\'s licence names',
        '202-config/Install/InstallerCommand.php' => 'p202-install licence: puts one in',
        '202-config/User/SignInPageAd.php' => 'the sign-in page\'s paid-only switch',
        '202-config/functions-account-ui.php' => 'the key forms\' recording of the answer',
        '202-config/functions-auth.php' => 'the web gate',
        '202-config/functions-tracking202.php' => 'the admin pages\' key check',
        '202-config/functions-upgrade.php' => 'the upgrade ladder',
        '202-config/install.php' => 'the installer',
        '202-cronjobs/index.php' => 'the renewal',
        'api-key-required.php' => 'the web gate\'s page',
        'api/v3/Controllers/CapabilitiesController.php' => 'the Go CLI\'s gate',
        'api/v3/Controllers/DiagnosticsController.php' => 'the support file says whether the licence is good',
        'api/v3/Controllers/LicenceController.php' => 'GET and POST /system/licence',
        'api/v3/Controllers/MeController.php' => 'what GET /me says of the licence',
        'api/v3/Support/AiConnect.php' => 'the AI connection\'s gate',
        'api/v3/index.php' => 'the Go CLI\'s gate and the licence routes',
    ];

    /** Where a click, a pixel or a postback starts, and what it loads. */
    private const string CLICK_PATH = '#^(?:tracking202/(?:redirect|static|postback)|202-config/(?:connect2\.php|functions-shared\.php'
        . '|static-endpoint-helpers\.php|class-dataengine|functions-tracking202api\.php|Click/|Conversion/|Attribution/|Repository/|DataEngine/|InboundLog/|Identity/|PaymentNotification/|Rotator)|r/|index\.php$)#';

    public function testOnlyTheListedFilesReadTheLicence(): void
    {
        $readers = [];
        $clickPath = 0;
        foreach (self::files() as $path => $code) {
            $clickPath += preg_match(self::CLICK_PATH, $path);
            if (preg_match(self::READS, $code) === 1) {
                $readers[] = $path;
            }
        }
        self::assertGreaterThan(100, $clickPath, 'the walk read the click path');
        sort($readers);
        $listed = array_keys(self::READERS);
        sort($listed);
        self::assertSame($listed, $readers);
        self::assertSame([], preg_grep(self::CLICK_PATH, $readers), 'the click path reads no licence');
    }

    /** `Pro` is decided once: nothing outside the class compares a licence's class. */
    public function testOnlyTheClassSaysWhatIsPro(): void
    {
        $where = [];
        foreach (self::files(true) as $path => $code) {
            if (preg_match('/clickserver_pro|LicenceClass::(?:ClickServerPro|ClickServer|Customer|Agency)|ClickServerPro\b/', $code) === 1) {
                $where[] = $path;
            }
        }
        self::assertSame(['202-config/License/Entitlement/LicenceClass.php'], $where);
    }

    /** @return iterable<string, string> path => source, comments left in: a name in one is worth asking about too */
    private static function files(bool $withLicence = false): iterable
    {
        foreach (SourceScan::phpFiles() as $path => $source) {
            if ($withLicence || !str_starts_with($path, '202-config/License/')) {
                yield $path => $source;
            }
        }
    }
}
