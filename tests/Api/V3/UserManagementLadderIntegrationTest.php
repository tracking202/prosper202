<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Auth;
use Api\V3\AuthException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\Property;

/**
 * The user-management rules of the v3 API, executed for every set of roles
 * an actor can hold (documentation/invariants/auth.md, AUTH-08 to AUTH-10).
 *
 * Auth's own checks run on a real server over the seeded role tables: every
 * subset of the six roles for the actor, the actor as user 1 and as another
 * user, the target as user 1, the actor itself and a third user holding each
 * of seven role sets, and every role to grant or none. What the checks
 * answer is compared with the rule written out here, and the three things
 * the rule is for are asserted of the answers themselves:
 *
 *  - without add_edit_delete_admin nobody grants Admin or Super user, and
 *    nobody changes the roles of an account that holds either, so the set of
 *    Admin and Super user accounts is the same after any number of such
 *    changes;
 *  - user 1's roles are changed by nobody, and user 1 is acted on by user 1;
 *  - a role more never takes an answer away (the ladder is monotone).
 *
 * @group integration
 */
final class UserManagementLadderIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACTOR = 995021;
    private const OTHER = 995022;
    private const ROLES = [1, 2, 3, 4, 5, 6];

    /** Role sets a third user is given: none, each rung that matters, and mixes. */
    private const OTHER_ROLE_SETS = [[], [1], [2], [3], [6], [2, 3], [1, 2]];

    private static bool $madeUserOne = false;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        (new DataSeeder(self::$db))->seed();
        self::q('DELETE FROM 202_user_role WHERE user_id IN (1, ' . self::ACTOR . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_users WHERE user_id IN (' . self::ACTOR . ', ' . self::OTHER . ')');
        $one = self::$db->query('SELECT 1 FROM 202_users WHERE user_id = 1');
        if ($one instanceof \mysqli_result && $one->num_rows === 0) {
            self::user(1);
            self::$madeUserOne = true;
        }
        self::user(self::ACTOR);
        self::user(self::OTHER);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::q('DELETE FROM 202_user_role WHERE user_id IN (1, ' . self::ACTOR . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_users WHERE user_id IN (' . self::ACTOR . ', ' . self::OTHER
            . (self::$madeUserOne ? ', 1' : '') . ')');
    }

    /** @param list<int> $roles */
    private static function give(int $userId, array $roles): void
    {
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . $userId);
        foreach ($roles as $role) {
            self::q("INSERT INTO 202_user_role (user_id, role_id) VALUES ($userId, $role)");
        }
    }

    /** @return iterable<list<int>> every subset of the six roles */
    private static function roleSets(): iterable
    {
        for ($mask = 0; $mask < 64; $mask++) {
            yield array_values(array_filter(self::ROLES, static fn (int $r): bool => (($mask >> ($r - 1)) & 1) === 1));
        }
    }

    private static function passes(callable $check): bool
    {
        try {
            $check();
        } catch (AuthException $e) {
            self::assertSame(403, $e->getCode(), $e->getMessage());

            return false;
        }

        return true;
    }

    public function testEachRungHoldsEveryPermissionOfTheRungsBelowIt(): void
    {
        $db = self::requireScratch();
        $held = [];
        // DISTINCT: the table has no unique key, so a second seeding repeats every row (AUTH-18).
        $rows = $db->query('SELECT DISTINCT rp.role_id, p.permission_description FROM 202_role_permission rp'
            . ' JOIN 202_permissions p ON p.permission_id = rp.permission_id');
        self::assertInstanceOf(\mysqli_result::class, $rows);
        foreach ($rows as $row) {
            $held[(int) $row['role_id']][] = (string) $row['permission_description'];
        }
        self::assertNotEmpty($held[1]);
        for ($higher = 1; $higher <= 5; $higher++) {
            self::assertSame(
                [],
                array_values(array_diff($held[$higher + 1] ?? [], $held[$higher] ?? [])),
                "role " . ($higher + 1) . " holds a permission role $higher does not"
            );
        }
        // The one permission that tells Super user from Admin.
        self::assertSame(['add_edit_delete_admin'], array_values(array_diff($held[1], $held[2])));
    }

    /** isAdmin() reads role names and the management rules read role ids: on the seeded roles they name the same two. */
    public function testTheRolesReadAsAdminByNameAreTheTwoReadById(): void
    {
        $db = self::requireScratch();
        foreach (self::ROLES as $role) {
            self::give(self::ACTOR, [$role]);
            self::assertSame(in_array($role, [1, 2], true), Auth::forSignedInUser(self::ACTOR, $db)->isAdmin(), "role $role");
        }
    }

    public function testTheChecksAnswerTheRuleForEveryActorTargetAndGrant(): void
    {
        $db = self::requireScratch();
        $cases = static function (): iterable {
            foreach ([1, self::ACTOR] as $actor) {
                foreach (self::roleSets() as $actorRoles) {
                    yield [$actor, $actorRoles, $actor, $actorRoles];
                    if ($actor !== 1) {
                        // User 1 as it is installed, and holding nothing.
                        yield [$actor, $actorRoles, 1, [1]];
                        yield [$actor, $actorRoles, 1, []];
                    }
                    foreach (self::OTHER_ROLE_SETS as $otherRoles) {
                        yield [$actor, $actorRoles, self::OTHER, $otherRoles];
                    }
                }
            }
        };
        $answers = [];
        $count = Property::exhaust(
            'requireMayManageUser, requireMayChangeRoles and requireMayDeleteUser answer the written rule',
            $cases(),
            static function (array $case) use ($db, &$answers): void {
                [$actor, $actorRoles, $target, $targetRoles] = $case;
                // The target first: when it is the actor, the actor's roles are the ones that stand.
                self::give($target, $targetRoles);
                self::give($actor, $actorRoles);
                $auth = Auth::forSignedInUser($actor, $db);

                $admin = array_intersect($actorRoles, [1, 2]) !== [];
                $managesAdmins = in_array(1, $actorRoles, true);
                $targetIsAdmin = array_intersect($targetRoles, [1, 2]) !== [];
                $manage = $admin && ($target !== 1 || $actor === 1) && ($managesAdmins || !$targetIsAdmin);
                $key = json_encode([$actor, $target, $targetRoles]) . '|' . implode(',', $actorRoles);

                self::assertSame($manage, self::passes(static fn () => $auth->requireMayManageUser($db, $target)), 'manage');
                self::assertSame(
                    $admin && $managesAdmins && $target > 1 && $target !== $actor,
                    self::passes(static fn () => $auth->requireMayDeleteUser($db, $target)),
                    'delete'
                );
                self::assertSame(
                    $actor === $target || $manage,
                    self::passes(static fn () => $auth->requireSelfOrMayManageUser($db, $target)),
                    'self or manage'
                );
                foreach ([null, ...self::ROLES] as $grant) {
                    $expected = $manage && $target !== 1 && $grant !== 1 && ($grant !== 2 || $managesAdmins);
                    $got = self::passes(static fn () => $auth->requireMayChangeRoles($db, $target, $grant));
                    self::assertSame($expected, $got, 'grant ' . var_export($grant, true));
                    $answers[$key . '|' . ($grant ?? 'none')] = $got;

                    // What the rule is for, asked of the answer itself.
                    if ($got && !$managesAdmins) {
                        self::assertNotContains($grant, [1, 2], 'Admin or Super user granted without add_edit_delete_admin');
                        self::assertFalse($targetIsAdmin, 'an Admin or Super user account changed without add_edit_delete_admin');
                    }
                    if ($got) {
                        self::assertNotSame(1, $target, "user 1's roles changed");
                        self::assertNotSame(1, $grant, 'Super user granted');
                    }
                }
            }
        );
        self::assertSame(64 * (1 + 7) + 64 * (1 + 2 + 7), $count);

        // A role more never takes an answer away, for a target that is not the actor.
        $compared = 0;
        foreach ($answers as $key => $allowed) {
            [$who, $rolesText, $grant] = explode('|', $key);
            [$actor, $target] = json_decode($who, true);
            if (!$allowed || $actor === $target) {
                continue;
            }
            $roles = $rolesText === '' ? [] : array_map('intval', explode(',', $rolesText));
            foreach (array_diff(self::ROLES, $roles) as $more) {
                $wider = [...$roles, $more];
                sort($wider);
                $compared++;
                self::assertTrue($answers[$who . '|' . implode(',', $wider) . '|' . $grant], "$key with role $more more");
            }
        }
        self::assertGreaterThan(1000, $compared);
    }
}
