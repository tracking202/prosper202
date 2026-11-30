<?php

declare(strict_types=1);

namespace Tests\Database;

use Api\V3\Apps\Android\ClickToInstallTime;
use Api\V3\Apps\Android\InstallPayload;
use Api\V3\Apps\Android\Integrity\IntegrityMode;
use Api\V3\Apps\Android\Integrity\IntegrityState;
use Api\V3\Apps\Android\MatchState;
use Api\V3\Apps\AppIdentity;
use Api\V3\Apps\AppLimits;
use Api\V3\Apps\AppPolicy;
use Api\V3\Apps\AppToken;
use Api\V3\Apps\Apple\AdAttributionKitProtocol;
use Api\V3\Apps\Apple\PostbackFields;
use Api\V3\Apps\Apple\Protocols;
use Api\V3\Apps\Apple\SignatureState;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Tables\AppTables;
use Prosper202\Goals\FastGoalPolicy;
use Tests\Support\Property;

/**
 * Every word and number the app code stores fits the column it is stored in
 * (documentation/invariants/schema.md, SCHEMA-09 and -10).
 *
 * The pages run under an empty sql_mode, where a longer word is cut and a
 * larger number clamped with nothing said, and a reader's `from()` then
 * meets a state no writer wrote (`integrity_unverified` is 20 characters in
 * a varchar(20)); under a strict one the write fails. Widths are read from
 * the installer's own definitions.
 */
final class AppWordsFitTheirColumnsTest extends TestCase
{
    private const UNSIGNED_MAX = ['tinyint' => 255, 'smallint' => 65535, 'mediumint' => 16777215, 'int' => 4294967295];

    /** @return array<string, string> table.column => its definition */
    private static function columns(): array
    {
        $out = [];
        foreach (AppTables::getDefinitions() as $definition) {
            foreach (preg_split('/\R/', $definition->createStatement) ?: [] as $line) {
                if (preg_match('/^\s*`([^`]+)`\s+(.*?),?\s*$/', $line, $m) === 1) {
                    $out[$definition->tableName . '.' . $m[1]] = $m[2];
                }
            }
        }

        return $out;
    }

    private static function width(string $column): int
    {
        $sql = self::columns()[$column] ?? null;
        self::assertNotNull($sql, $column . ' is not a column of the app tables');
        self::assertSame(1, preg_match('/^(?:var)?char\((\d+)\)/i', $sql, $m), $column . ' is not a char column: ' . $sql);

        return (int) $m[1];
    }

    /** @return array<string, list<string>> table.column => every word a writer stores there */
    private static function words(): array
    {
        return [
            '202_app_installs.match_state' => MatchState::values(),
            '202_app_installs.integrity_state' => IntegrityState::values(),
            '202_app_installs.integrity_mode' => IntegrityMode::values(),
            '202_app_registrations.integrity_mode' => IntegrityMode::values(),
            '202_app_installs.ctit_flag' => [ClickToInstallTime::SHORT, ClickToInstallTime::OK, ClickToInstallTime::LONG],
            '202_app_installs.referrer_status' => InstallPayload::REFERRER_STATUSES,
            '202_app_installs.store' => InstallPayload::STORES,
            '202_app_registrations.platform' => AppIdentity::PLATFORMS,
            '202_app_registrations.fast_goal_policy' => [FastGoalPolicy::COUNT, FastGoalPolicy::HOLD],
            '202_app_registrations.app_token' => [AppToken::mint()],
            '202_app_postbacks.signature_state' => SignatureState::values(),
            '202_app_postbacks.protocol' => Protocols::NAMES,
            '202_app_postbacks.conversion_type' => AdAttributionKitProtocol::CONVERSION_TYPES,
            '202_app_postbacks.ad_interaction_type' => AdAttributionKitProtocol::INTERACTION_TYPES,
            '202_app_postbacks.coarse_conversion_value' => PostbackFields::COARSE_VALUES,
            '202_app_postbacks.dedupe_hash' => [sha1('')],
            '202_app_skan_encodings.coarse_value' => PostbackFields::COARSE_VALUES,
            '202_app_skan_encoding_history.coarse_value' => PostbackFields::COARSE_VALUES,
        ];
    }

    public function testEveryStoredWordFitsItsColumn(): void
    {
        $domain = [];
        foreach (self::words() as $column => $words) {
            self::assertNotSame([], $words, $column);
            foreach ($words as $word) {
                $domain[] = [$column, $word];
            }
        }
        $checked = Property::exhaust(
            'a word a writer stores is no longer than its column, and is not changed by the trailing-space rule of a comparison',
            $domain,
            static function (array $in): void {
                [$column, $word] = $in;
                self::assertLessThanOrEqual(self::width($column), strlen($word), $column . ' cannot hold "' . $word . '"');
                self::assertSame($word, trim($word));
                self::assertSame(1, preg_match('/^[a-z0-9_-]+$/D', $word), 'one spelling under a case-folding collation');
            }
        );
        self::assertGreaterThan(50, $checked);
        self::assertSame(20, strlen(MatchState::INTEGRITY_UNVERIFIED->value), 'the longest state fills the column exactly');
    }

    public function testEveryLimitAWriteAcceptsFitsItsColumn(): void
    {
        $ranges = AppLimits::RANGES + [
            'attribution_window_days' => [1, AppPolicy::MAX_WINDOW_DAYS],
            'fast_goal_seconds' => [0, FastGoalPolicy::MAX_SECONDS],
        ];
        $columns = self::columns();
        $checked = Property::exhaust(
            'the largest value a write accepts is one the unsigned column stores unchanged',
            array_keys($ranges),
            static function (string $name) use ($ranges, $columns): void {
                $sql = $columns['202_app_registrations.' . $name] ?? '';
                self::assertSame(1, preg_match('/^(tinyint|smallint|mediumint|int)\(\d+\) unsigned\b/', $sql, $m), $name . ': ' . $sql);
                self::assertGreaterThanOrEqual(0, $ranges[$name][0]);
                self::assertLessThanOrEqual(self::UNSIGNED_MAX[$m[1]], $ranges[$name][1]);
            }
        );
        self::assertSame(6, $checked);
        foreach (['202_app_postbacks.conversion_value', '202_app_skan_encodings.fine_value', '202_app_skan_encoding_history.fine_value',
            '202_app_postbacks.postback_sequence_index'] as $column) {
            self::assertStringStartsWith('tinyint(3) unsigned', $columns[$column], $column . ' holds 0 to 63 (and 0 to 2)');
        }
    }
}
