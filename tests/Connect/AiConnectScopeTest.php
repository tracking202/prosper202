<?php

declare(strict_types=1);

namespace Tests\Connect;

use Api\V3\Auth;
use Api\V3\Support\AiConnect;
use Tests\TestCase;

/**
 * What a key made for an AI connection can reach, read through the same
 * Auth the API answers with: the areas the hosted tools use, and nothing of
 * users, API keys or the install's settings, whatever the access.
 */
final class AiConnectScopeTest extends TestCase
{
    private function keyFor(string $access, bool $customerRecords = false): Auth
    {
        $scope = (string) AiConnect::scopeFor($access, $customerRecords);
        $db = $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'scope'" => ['Field' => 'scope'],
            '202_api_keys' => ['user_id' => 5, 'user_active' => 1, 'scope' => $scope],
            '202_user_role' => [['role_name' => 'admin']],
        ]);
        return Auth::fromRequest(['Authorization' => 'Bearer key'], $db);
    }

    public function testTheAreasAreKnownAndLeaveOutUsersSystemAndSync(): void
    {
        foreach (array_merge(AiConnect::READ_AREAS, AiConnect::WRITE_AREAS) as $area) {
            self::assertContains($area, Auth::KNOWN_SCOPE_AREAS, $area);
        }
        self::assertSame([], array_values(array_diff(AiConnect::WRITE_AREAS, AiConnect::READ_AREAS)));
        foreach (['users', 'system', 'sync'] as $area) {
            self::assertNotContains($area, AiConnect::READ_AREAS, $area);
        }
        foreach (AiConnect::ACCESSES as $access) {
            $tokens = explode(',', (string) AiConnect::scopeFor($access));
            self::assertSame($tokens, array_values(array_unique($tokens)), $access);
            foreach ($tokens as $token) {
                self::assertTrue(Auth::isValidScopeToken($token), "$access: $token");
            }
        }
    }

    public function testEachAccessReachesItsAreasAndNoOthers(): void
    {
        foreach (AiConnect::ACCESSES as $access) {
            $key = $this->keyFor($access);
            foreach (Auth::KNOWN_SCOPE_AREAS as $area) {
                $reads = in_array($area, AiConnect::READ_AREAS, true);
                $changes = in_array($area, AiConnect::WRITE_AREAS, true);
                self::assertSame($reads, $key->hasScope("$area:read"), "$access $area:read");
                self::assertSame(
                    $changes && $access !== 'read',
                    $key->hasScope("$area:stage"),
                    "$access $area:stage"
                );
                self::assertSame($changes && $access === 'write', $key->hasScope("$area:write"), "$access $area:write");
            }
            // It cannot hand out more than it holds: no global key, so no key
            // that reaches users, API keys or settings.
            foreach (['*', 'read', 'stage', 'write'] as $global) {
                self::assertFalse($key->coversScopeToken($global), "$access mints $global");
            }
        }
    }

    /**
     * Customer LTV carries each customer's personal details, so a connection
     * reads it only when the person approving ticked the customer records;
     * payback per source is a reports read, which every connection has.
     */
    public function testCustomerLtvIsReadOnlyWithTheCustomerRecords(): void
    {
        self::assertSame(['ltv'], AiConnect::OPT_IN_READ_AREAS);
        self::assertSame([], array_values(array_intersect(AiConnect::OPT_IN_READ_AREAS, AiConnect::READ_AREAS)));
        self::assertSame('reports', Auth::scopeAreaForPath('/reports/payback'));
        foreach (AiConnect::ACCESSES as $access) {
            $plain = $this->keyFor($access);
            $ticked = $this->keyFor($access, true);
            self::assertFalse($plain->hasScope('ltv:read'), "$access ltv:read unticked");
            self::assertTrue($ticked->hasScope('ltv:read'), "$access ltv:read ticked");
            foreach (['ltv:stage', 'ltv:write'] as $more) {
                self::assertFalse($ticked->hasScope($more), "$access $more");
            }
            foreach ([$plain, $ticked] as $key) {
                self::assertTrue($key->hasScope('reports:read'), "$access reports:read");
            }
            foreach (Auth::KNOWN_SCOPE_AREAS as $area) {
                if ($area === 'ltv') {
                    continue;
                }
                foreach (['read', 'stage', 'write'] as $kind) {
                    self::assertSame(
                        $plain->hasScope("$area:$kind"),
                        $ticked->hasScope("$area:$kind"),
                        "$access $area:$kind"
                    );
                }
            }
            foreach (['*', 'read', 'stage', 'write'] as $global) {
                self::assertFalse($ticked->coversScopeToken($global), "$access mints $global");
            }
        }
    }

    public function testAConnectRouteRefusesAFlagItCannotHonour(): void
    {
        self::assertSame('dry_run', AiConnect::withheldFlag(['dry_run' => '1']));
        self::assertSame('staged', AiConnect::withheldFlag(['staged' => '0']));
        self::assertSame('staged', AiConnect::withheldFlag(['staged' => '']));
        self::assertNull(AiConnect::withheldFlag([]));
        self::assertNull(AiConnect::withheldFlag(['other' => '1']));
    }
}
