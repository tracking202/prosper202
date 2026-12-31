<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\ErrorCode;
use Api\V3\InsufficientScopeException;
use Api\V3\RequestContext;
use Api\V3\Controllers\StagedChangesController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\AgentRemovals;
use Api\V3\Support\ScopeRefusal;
use Api\V3\Support\ServerStateStore;
use Tests\Support\ScratchDir;
use Tests\TestCase;

final class StagedChangesControllerTest extends TestCase
{
    private string $tmpDir;
    private ServerStateStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/p202-staged-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
        $this->store = new ServerStateStore($this->tmpDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        ScratchDir::remove($dir);
    }

    private function authFor(int $userId, string $scope = '*', string $role = 'user', string $bearer = 'key'): Auth
    {
        $db = $this->createMysqliMock([
            "SHOW COLUMNS FROM 202_api_keys LIKE 'scope'" => ['Field' => 'scope'],
            '202_api_keys' => ['user_id' => $userId, 'user_active' => 1, 'scope' => $scope],
            '202_user_role' => [['role_name' => $role]],
        ]);
        return Auth::fromRequest(['Authorization' => 'Bearer ' . $bearer], $db);
    }

    private function controller(Auth $auth, bool $byAgent = false): StagedChangesController
    {
        return new StagedChangesController(
            $this->store,
            $auth,
            new AgentRemovals(static fn (): string => $byAgent ? ScopeRefusal::AI_CONNECTION : ScopeRefusal::API_KEY, false, null)
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function removingChanges(): array
    {
        return [
            'a delete' => ['DELETE', '/campaigns/42', []],
            'a merge' => ['POST', '/ltv/customers/9/merge', ['source_customer_id' => 4]],
            'an undo' => ['POST', '/conversions/uploads/3/undo', []],
        ];
    }

    /**
     * @dataProvider removingChanges
     * @param array<string, mixed> $body
     */
    public function testAnAgentCannotApplyAChangeThatRemovesAndAPersonCan(string $method, string $path, array $body): void
    {
        $id = (string) $this->controller($this->authFor(5), true)->stage($method, $path, $body, null)['data']['change_id'];
        $ran = 0;
        $run = static function () use (&$ran): array {
            $ran++;

            return ['data' => ['ok' => true]];
        };
        try {
            $this->controller($this->authFor(5), true)->apply($id, $run);
            $this->fail('an agent applied ' . $method . ' ' . $path);
        } catch (GuardRefusedException $e) {
            $this->assertSame(ErrorCode::PERSON_APPROVAL_REQUIRED, $e->errorCode());
            $this->assertStringContainsString('p202 change apply ' . $id, $e->getMessage());
        }
        $kept = $this->controller($this->authFor(5))->get($id)['data'];
        $this->assertSame([0, 'staged', null], [$ran, $kept['status'], $kept['last_error']]);

        $this->controller($this->authFor(5))->apply($id, $run);
        $this->assertSame(1, $ran);
    }

    public function testAnAgentStillAppliesAChangeThatRemovesNothing(): void
    {
        $id = (string) $this->controller($this->authFor(5), true)->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => 9], null)['data']['change_id'];
        $applied = $this->controller($this->authFor(5), true)->apply($id, static fn (): array => ['data' => ['ok' => true]]);
        $this->assertSame('applied', $applied['data']['change']['status']);
    }

    public function testStageRecordsAProposalWithServerIssuedId(): void
    {
        $ctl = $this->controller($this->authFor(5, 'read,stage'));
        $out = $ctl->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null);

        $change = $out['data'];
        $this->assertMatchesRegularExpression('/^chg_[0-9a-f]{24}$/', $change['change_id']);
        $this->assertSame('staged', $change['status']);
        $this->assertSame('PUT', $change['method']);
        $this->assertSame('/campaigns/42', $change['path']);
        $this->assertSame('campaigns', $change['resource_area']);
        $this->assertSame(5, $change['created_by']);
        $this->assertFalse($change['expired']);
        $this->assertGreaterThan(time(), $change['expires_at_epoch']);
        $this->assertStringContainsString('/apply', $out['hint']);
    }

    public function testListShowsOwnChangesOnlyUnlessAdminAsksForAll(): void
    {
        $this->controller($this->authFor(5))->stage('DELETE', '/campaigns/1', [], null);
        $this->controller($this->authFor(6))->stage('DELETE', '/campaigns/2', [], null);

        $own = $this->controller($this->authFor(5))->list([]);
        $this->assertCount(1, $own['data']);
        $this->assertSame('/campaigns/1', $own['data'][0]['path']);

        $admin = $this->controller($this->authFor(9, '*', 'Admin'))->list(['all' => '1']);
        $this->assertCount(2, $admin['data']);

        $this->expectException(AuthException::class);
        $this->controller($this->authFor(5))->list(['all' => '1']);
    }

    public function testGetRefusesOtherUsersChangesForNonAdmins(): void
    {
        $staged = $this->controller($this->authFor(6))->stage('DELETE', '/campaigns/2', [], null);
        $id = $staged['data']['change_id'];

        // Admin sees it.
        $got = $this->controller($this->authFor(9, '*', 'Admin'))->get($id);
        $this->assertSame($id, $got['data']['change_id']);

        // Another non-admin gets a 403, not a silent 404 lie... and never the record.
        $this->expectException(AuthException::class);
        $this->controller($this->authFor(5))->get($id);
    }

    /** A key that may not read an area sees no proposal there, even its own user's. */
    public function testAKeySeesOnlyTheProposalsOfAreasItReads(): void
    {
        $owner = $this->controller($this->authFor(5));
        $campaign = $owner->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        $user = $owner->stage('PUT', '/users/5', ['user_email' => 'a@example.com'], null)['data']['change_id'];

        $narrow = $this->controller($this->authFor(5, 'campaigns:read,reports:read'));
        $this->assertSame([$campaign], array_column($narrow->list([])['data'], 'change_id'));
        $this->assertSame($campaign, $narrow->get($campaign)['data']['change_id']);
        try {
            $narrow->get($user);
            $this->fail('a key without users:read read a users proposal');
        } catch (NotFoundException) {
        }

        foreach (['*', 'read', 'write', 'read,stage'] as $wide) {
            $all = $this->controller($this->authFor(5, $wide))->list([]);
            $this->assertCount(2, $all['data'], $wide);
        }
    }

    public function testGetUnknownIdIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->controller($this->authFor(5))->get('chg_' . str_repeat('a', 24));
    }

    /** A change recorded with no area (an older record) is held to the area its path names. */
    public function testAChangeWithNoRecordedAreaIsHeldToItsPathsArea(): void
    {
        $id = $this->controller($this->authFor(5))->stage('PUT', '/users/5', ['user_email' => 'a@example.com'], null)
            ['data']['change_id'];
        $this->store->updateStagedChange(5, $id, fn (array $c): array => ['resource_area' => ''] + $c);

        $narrow = $this->controller($this->authFor(5, 'campaigns:write,campaigns:read'));
        foreach (['apply', 'discard'] as $act) {
            try {
                $act === 'apply' ? $narrow->apply($id, fn () => ['data' => []]) : $narrow->discard($id);
                $this->fail("a campaigns key could $act a users change recorded with no area");
            } catch (AuthException $e) {
                $this->assertStringContainsString('users:', $e->getMessage(), $act);
            }
        }
        $out = $this->controller($this->authFor(5, 'users:write'))->discard($id);
        $this->assertSame('discarded', $out['data']['status']);
    }

    /** A change whose area cannot be told at all needs a key that writes every area, unless its own key withdraws it. */
    public function testAChangeWhoseAreaCannotBeToldNeedsAGlobalKey(): void
    {
        $owner = $this->controller($this->authFor(5, '*', 'user', 'owner-key'));
        $first = $owner->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        $second = $owner->stage('PUT', '/campaigns/43', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        foreach ([$first, $second] as $id) {
            $this->store->updateStagedChange(
                5,
                $id,
                fn (array $c): array => ['resource_area' => '', 'path' => '/no-such-area/1'] + $c
            );
        }

        foreach (['campaigns:write,campaigns:read', 'read,stage'] as $scope) {
            $other = $this->controller($this->authFor(5, $scope, 'user', 'other-key'));
            foreach (['apply', 'discard'] as $act) {
                try {
                    $act === 'apply' ? $other->apply($first, fn () => ['data' => []]) : $other->discard($first);
                    $this->fail("a $scope key could $act a change whose area cannot be told");
                } catch (AuthException $e) {
                    $this->assertStringContainsString('cannot be told', $e->getMessage(), "$scope $act");
                    // A scope refusal, answered naming the scope (ScopeRefusal).
                    $this->assertInstanceOf(InsufficientScopeException::class, $e, "$scope $act");
                    $this->assertSame('write', $e->requiredScope, "$scope $act");
                    $this->assertSame(403, $e->getCode(), "$scope $act");
                }
            }
        }
        $writer = $this->controller($this->authFor(5, 'write', 'user', 'other-key'));
        $this->assertSame('discarded', $writer->discard($first)['data']['status']);
        $applied = $writer->apply($second, fn () => ['data' => ['ok' => true]]);
        $this->assertSame('applied', $applied['data']['change']['status']);
    }

    /**
     * A propose-only key withdraws its own proposals; it cannot discard the
     * user's other ones. A key that may apply (`<area>:write`) may discard.
     */
    public function testOnlyTheProposingKeyOrAWriterMayDiscard(): void
    {
        $propose = 'campaigns:read,campaigns:stage';
        $mine = $this->controller($this->authFor(5, $propose, 'user', 'ai-key'));
        $own = $mine->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        $this->assertSame('discarded', $mine->discard($own)['data']['status'], 'its own proposal');
        foreach ($mine->list([])['data'] as $listed) {
            $this->assertArrayNotHasKey('staged_by_key_ref', $listed, 'a reader sees the key digest');
        }

        $theirs = $this->controller($this->authFor(5, '*', 'user', 'person-key'))
            ->stage('PUT', '/campaigns/43', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        try {
            $mine->discard($theirs);
            $this->fail('a propose-only key discarded a proposal another key made');
        } catch (AuthException $e) {
            $this->assertStringContainsString('campaigns:write', $e->getMessage());
        }
        $approver = $this->controller($this->authFor(5, 'read,campaigns:write', 'user', 'approver-key'));
        $this->assertSame('discarded', $approver->discard($theirs)['data']['status'], 'the approver key');
    }

    /** A key that may not apply or discard leaves a stale claim as it is. */
    public function testARefusedKeyChangesNothingOnAStaleClaim(): void
    {
        $id = $this->controller($this->authFor(5, '*', 'user', 'person-key'))
            ->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        $this->store->updateStagedChange(
            5,
            $id,
            fn (array $c): array => ['status' => 'applying', 'applying_since' => time() - 86400] + $c
        );
        $reader = $this->controller($this->authFor(5, 'read', 'user', 'reader-key'));
        foreach (['apply', 'discard'] as $act) {
            try {
                $act === 'apply' ? $reader->apply($id, fn () => ['data' => []]) : $reader->discard($id);
                $this->fail("a read key could $act");
            } catch (AuthException) {
            }
        }
        $this->assertSame('applying', $this->store->getStagedChangeForUser(5, $id)['status'] ?? null);
    }

    /** A proposal recorded before the staging key was kept needs write access to discard. */
    public function testAnOlderProposalWithNoKeyRecordNeedsWriteToDiscard(): void
    {
        $proposer = $this->controller($this->authFor(5, 'campaigns:read,campaigns:stage', 'user', 'ai-key'));
        $id = $proposer->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];
        $this->store->updateStagedChange(5, $id, function (array $c): array {
            unset($c['staged_by_key_ref']);
            return $c;
        });
        try {
            $proposer->discard($id);
            $this->fail('a stage key discarded a proposal that names no key');
        } catch (AuthException $e) {
            $this->assertStringContainsString('campaigns:write', $e->getMessage());
        }
        $writer = $this->controller($this->authFor(5, 'campaigns:write', 'user', 'ai-key'));
        $this->assertSame('discarded', $writer->discard($id)['data']['status']);
    }

    public function testStagedStrategyRemovalReplaysTheObservedSettings(): void
    {
        $proposer = $this->controller($this->authFor(5, 'read,stage'));
        $writer = $this->controller($this->authFor(5, 'write'));
        $current = ['enabled' => true, 'hold_days' => 2];
        foreach ([[$current, false], [null, false], [$current, true], [null, true]] as [$seen, $explicit]) {
            $preview = ['change' => ['optimize' => ['from' => $seen, 'to' => null]]];
            $payload = ['optimize' => null];
            if ($explicit) {
                $payload['expected_optimize'] = $seen;
                $preview = null;
            }
            $id = $proposer->stage('POST', '/destinations/3/strategy', $payload, $preview)['data']['change_id'];
            $sent = null;
            $writer->apply($id, static function (string $method, string $path, array $body) use (&$sent): array {
                $sent = $body;
                return ['data' => []];
            });
            self::assertSame(['optimize' => null, 'expected_optimize' => $seen], $sent);
        }
        $this->expectException(ValidationException::class);
        $proposer->stage('POST', '/destinations/3/strategy', ['optimize' => null], null);
    }

    public function testApplyDispatchesTheRecordedWriteAndStampsTheApplier(): void
    {
        $proposer = $this->controller($this->authFor(5, 'read,stage'));
        $id = $proposer->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];

        $dispatched = null;
        $applier = $this->controller($this->authFor(5, 'write'));
        $out = $applier->apply($id, function (string $m, string $p, array $body) use (&$dispatched) {
            $dispatched = [$m, $p, $body];
            return ['data' => ['aff_campaign_id' => 42, 'aff_campaign_payout' => '9.50']];
        });

        $this->assertSame(['PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50']], $dispatched);
        $this->assertSame('applied', $out['data']['change']['status']);
        $this->assertSame(5, $out['data']['change']['applied_by']);
        $this->assertSame(42, $out['data']['result']['aff_campaign_id']);
    }

    /** Who proposed it reaches the dispatcher, which the agents' kill switch needs; a proposal from before it was kept says "an agent". */
    public function testApplyTellsTheDispatcherWhichAgentProposedIt(): void
    {
        $controller = $this->controller($this->authFor(5));
        $agentOf = function (?string $agent, ?\Closure $older = null) use ($controller): ?string {
            $id = $controller->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null, $agent)['data']['change_id'];
            if ($older !== null) {
                $this->store->updateStagedChange(5, $id, $older);
            }
            $told = 'not dispatched';
            $controller->apply($id, function (string $m, string $p, array $body, int $proposer, ?string $by) use (&$told): array {
                $told = $by;

                return ['data' => []];
            });

            return $told;
        };
        $this->assertSame('AI: Claude', $agentOf('AI: Claude'));
        $this->assertNull($agentOf(null));
        $older = static fn (string $keyRef): \Closure => static fn (array $change): array => ['staged_by_key_ref' => $keyRef] + array_diff_key($change, ['agent' => 1]);
        $this->assertSame('an API key, before 1.9.80', $agentOf(null, $older('0123456789abcdef')));
        $this->assertNull($agentOf(null, $older('')), 'proposed by a person signed in');
    }

    public function testApplySuppliesTheStoredApprovalOnEveryAttempt(): void
    {
        $ctl = $this->controller($this->authFor(5));
        $path = '/ad-connections/7/campaigns/cmpn_a/ad-groups';
        $payload = ['name' => 'Budget trips', 'like_ad_group' => 'adgrp_a'];
        $preview = ['create' => ['name' => 'Budget trips', 'bidding_config' => ['target_micros' => 30_000_000]]];
        $id = $ctl->stage('POST', $path, $payload, $preview)['data']['change_id'];
        $expected = ['change_id' => $id, 'preview' => $preview];
        $calls = 0;
        $dispatch = function (string $method, string $requestPath, array $body, int $owner, ?string $agent, array $approval) use ($path, $payload, $expected, &$calls): array {
            self::assertSame(['POST', $path, $payload, 5, $expected], [$method, $requestPath, $body, $owner, $approval]);
            if (++$calls === 1) {
                throw new \RuntimeException('test transport failed on the first attempt');
            }

            return ['data' => ['id' => 'adgrp_new']];
        };
        try {
            $ctl->apply($id, $dispatch);
            self::fail('the first attempt should have failed');
        } catch (\PHPUnit\Framework\AssertionFailedError $f) {
            throw $f;
        } catch (\RuntimeException $e) {
            self::assertSame('test transport failed on the first attempt', $e->getMessage());
        }
        $done = $ctl->apply($id, $dispatch);
        self::assertSame('applied', $done['data']['change']['status']);
        self::assertSame('adgrp_new', $done['data']['result']['id']);
    }

    public function testApplyRequiresTheUnderlyingWriteScope(): void
    {
        $proposer = $this->controller($this->authFor(5, 'read,stage'));
        $id = $proposer->stage('DELETE', '/campaigns/7', [], null)['data']['change_id'];

        // The propose-only key cannot apply its own proposal.
        $this->expectException(AuthException::class);
        $this->expectExceptionMessageMatches("/campaigns:write/");
        $proposer->apply($id, fn() => $this->fail('dispatch must not run without the write scope'));
    }

    public function testApplyTwiceConflicts(): void
    {
        $ctl = $this->controller($this->authFor(5));
        $id = $ctl->stage('DELETE', '/campaigns/7', [], null)['data']['change_id'];
        $ctl->apply($id, fn() => null);

        $this->expectException(ConflictException::class);
        $ctl->apply($id, fn() => $this->fail('an applied change must not dispatch again'));
    }

    public function testFailedDispatchReturnsChangeToStagedWithTheError(): void
    {
        $ctl = $this->controller($this->authFor(5));
        $id = $ctl->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => 'x'], null)['data']['change_id'];

        try {
            $ctl->apply($id, function () {
                throw new \RuntimeException('validation failed downstream');
            });
            $this->fail('dispatch exception must propagate');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\RuntimeException) {
            // expected
        }

        $change = $ctl->get($id)['data'];
        $this->assertSame('staged', $change['status']);
        $this->assertSame('validation failed downstream', $change['last_error']);

        // Still applicable after the failure is corrected.
        $out = $ctl->apply($id, fn() => ['data' => ['ok' => true]]);
        $this->assertSame('applied', $out['data']['change']['status']);
        $this->assertNull($out['data']['change']['last_error']);
    }

    public function testExpiredChangesCannotApply(): void
    {
        $ctl = $this->controller($this->authFor(5));
        $id = $ctl->stage('DELETE', '/campaigns/7', [], null)['data']['change_id'];

        $this->store->updateStagedChange(5, $id, function (array $c): array {
            $c['expires_at_epoch'] = time() - 10;
            return $c;
        });

        $this->assertTrue($ctl->get($id)['data']['expired']);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessageMatches('/expired/');
        $ctl->apply($id, fn() => $this->fail('an expired change must not dispatch'));
    }

    public function testDiscardEndsTheProposalAndIsFinal(): void
    {
        $ctl = $this->controller($this->authFor(5, 'read,stage'));
        $id = $ctl->stage('DELETE', '/campaigns/7', [], null)['data']['change_id'];

        $out = $ctl->discard($id);
        $this->assertSame('discarded', $out['data']['status']);
        $this->assertSame(5, $out['data']['discarded_by']);

        $this->expectException(ConflictException::class);
        $ctl->discard($id);
    }

    public function testMalformedChangeIdIsAValidationError(): void
    {
        $this->expectException(\Api\V3\Exception\ValidationException::class);
        $this->controller($this->authFor(5))->get('not-a-change-id');
    }
    public function testBoundApprovalOnlyChangesProposalsOwnedByTheApprovedAccount(): void
    {
        $owner = $this->controller($this->authFor(5, '*'));
        $approver = $this->controller($this->authFor(1, '*', 'admin'));
        $id = $owner->stage('POST', '/campaigns', ['aff_campaign_name' => 'Proposed'], null)['data']['change_id'];
        $headers = RequestContext::headers();
        RequestContext::setHeaders(['X-P202-Task-Target' => str_repeat('a', 64)]);
        try {
            $dispatches = 0;
            $dispatch = static function (string $method, string $path, array $body, int $ownerId) use (&$dispatches): array {
                $dispatches++;
                return ['data' => ['owner_id' => $ownerId]];
            };
            foreach ([fn() => $approver->apply($id, $dispatch), fn() => $approver->discard($id)] as $action) {
                try {
                    $action();
                    $this->fail('A bound approval must match the proposal owner.');
                } catch (ConflictException $e) {
                    $this->assertStringContainsString('Task target changed', $e->getMessage());
                }
                $this->assertSame('staged', $owner->get($id)['data']['status']);
                $this->assertSame(0, $dispatches);
            }
            $result = $owner->apply($id, $dispatch);
            $this->assertSame(5, $result['data']['result']['owner_id']);
        } finally {
            RequestContext::setHeaders($headers);
        }
    }

    public function testApplyPassesTheProposerIdToTheDispatcher(): void
    {
        // The write must land in the account that proposed it, not the
        // applier's — an admin approving user 5's create must not create the
        // row under their own id.
        $proposer = $this->authFor(5, 'read,stage');
        $id = $this->controller($proposer)->stage(
            'POST',
            '/campaigns',
            ['aff_campaign_name' => 'Proposed'],
            null
        )['data']['change_id'];

        $seen = null;
        $admin = $this->authFor(1, '*', 'admin');
        $this->controller($admin)->apply(
            $id,
            function (string $m, string $p, array $body, int $proposerId) use (&$seen) {
                $seen = [$m, $p, $body, $proposerId];
                return ['data' => ['ok' => true]];
            }
        );

        $this->assertSame(
            ['POST', '/campaigns', ['aff_campaign_name' => 'Proposed'], 5],
            $seen
        );
    }

    public function testStagingRefusesAPayloadCarryingASecret(): void
    {
        $ctl = $this->controller($this->authFor(5));
        $this->expectException(ValidationException::class);
        $ctl->stage('POST', '/users', [
            'user_name' => 'x',
            'user_pass' => 'SuperSecret123!',
        ], null);
    }

    public function testStagedRecordNeverPersistsASecretValue(): void
    {
        $ctl = $this->controller($this->authFor(5));
        try {
            $ctl->stage('POST', '/users', ['user_pass' => 'SuperSecret123!'], null);
            $this->fail('staging a secret-bearing payload must throw');
        } catch (ValidationException) {
            // expected
        }
        $onDisk = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $onDisk .= (string)file_get_contents($file->getPathname());
            }
        }
        $this->assertStringNotContainsString('SuperSecret123!', $onDisk);
    }

    public function testApplyRejectsAMalformedStoredPayload(): void
    {
        $auth = $this->authFor(5);
        $id = $this->controller($auth)->stage('PUT', '/campaigns/42', ['x' => 1], null)['data']['change_id'];
        $this->store->updateStagedChange(5, $id, function (array $c): array {
            $c['payload'] = 'not-an-array';
            return $c;
        });

        // Applying an empty body would execute a different write than the
        // one reviewed, so this must fail rather than dispatch.
        $this->expectException(ConflictException::class);
        $this->controller($auth)->apply($id, fn() => $this->fail('must not dispatch a malformed payload'));
    }

    /**
     * Simulate a process killed mid-dispatch: the claim was taken and never
     * resolved, so whether the handler committed is unknowable.
     */
    private function stageThenStrandInApplying(Auth $auth, string $method = 'POST', string $path = '/campaigns'): string
    {
        $id = $this->controller($auth)->stage($method, $path, ['a' => 1], null)['data']['change_id'];
        $this->store->updateStagedChange(5, $id, function (array $c): array {
            $c['status'] = StagedChangesController::STATUS_APPLYING;
            $c['applying_since'] = time() - (StagedChangesController::STALE_APPLYING_SECONDS + 60);
            return $c;
        });
        return $id;
    }

    public function testAStaleApplyingClaimIsNeverRedispatched(): void
    {
        $auth = $this->authFor(5);
        $id = $this->stageThenStrandInApplying($auth);

        // The dead process may have committed its write before dying, so a
        // second dispatch could duplicate the create. Refuse instead.
        try {
            $this->controller($auth)->apply($id, fn() => $this->fail('an interrupted apply must not be re-dispatched'));
            $this->fail('apply() must refuse a stale applying claim');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('never finished', $e->getMessage());
        }

        $stored = $this->store->getStagedChangeForUser(5, $id);
        $this->assertSame(StagedChangesController::STATUS_APPLY_INTERRUPTED, $stored['status']);
        $this->assertNotEmpty($stored['interrupted_at']);
    }

    public function testAStaleApplyingClaimCannotBeDiscardedEither(): void
    {
        $auth = $this->authFor(5);
        $id = $this->stageThenStrandInApplying($auth);

        // Discarding would file an audit record saying a write that may have
        // executed was abandoned.
        $this->expectException(ConflictException::class);
        try {
            $this->controller($auth)->discard($id);
        } finally {
            $stored = $this->store->getStagedChangeForUser(5, $id);
            $this->assertSame(StagedChangesController::STATUS_APPLY_INTERRUPTED, $stored['status']);
        }
    }

    public function testAnInterruptedChangeStaysTerminal(): void
    {
        $auth = $this->authFor(5);
        $id = $this->stageThenStrandInApplying($auth);

        try {
            $this->controller($auth)->apply($id, fn() => $this->fail('must not dispatch'));
        } catch (ConflictException) {
            // expected; the record is now apply_interrupted
        }

        // A second attempt gets the ordinary "not staged" conflict — the
        // record does not cycle back through the interrupted transition.
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessageMatches('/is apply_interrupted, not staged/');
        $this->controller($auth)->apply($id, fn() => $this->fail('must not dispatch'));
    }

    public function testStagingAnApiKeyDeleteIsRefusedBecauseThePathIsTheKey(): void
    {
        $ctl = $this->controller($this->authFor(5, 'read,stage'));

        // The key is the last path segment, and a staged change stores and
        // displays `path`, so staging would park a live credential in the
        // queue. The key's ref names it instead.
        try {
            $ctl->stage('DELETE', '/users/5/api-keys/live-secret-key-value', [], null);
            $this->fail('staging an API key delete must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('carries a secret', $e->getMessage());
            $this->assertStringContainsString('/api-keys/by-ref/{ref}', $e->getFieldErrors()['staged']);
        }
        $byRef = '/users/5/api-keys/by-ref/' . str_repeat('ab', 32);
        foreach ([$byRef . 'c', $byRef . '/x', str_replace('ab', 'AB', $byRef), $byRef] as $unchecked) {
            try {
                $ctl->stage('DELETE', $unchecked, [], null);
                $this->fail("$unchecked was staged with nothing to say what it names");
            } catch (ValidationException) {
            }
        }
        $this->assertSame([], $this->store->listStagedChangesForUser(5));

        $id = $ctl->stage('DELETE', $byRef, [], ['label' => 'Old'])['data']['change_id'];
        $this->assertSame($byRef, $ctl->get($id)['data']['path']);
    }

    public function testPresentRedactsASecretPathRecordedByAnOlderBuild(): void
    {
        $auth = $this->authFor(5);
        $id = $this->controller($auth)->stage('DELETE', '/campaigns/42', [], null)['data']['change_id'];
        // Rewrite the record the way a build without the path check wrote it.
        $this->store->updateStagedChange(5, $id, function (array $c): array {
            $c['method'] = 'DELETE';
            $c['path'] = '/users/5/api-keys/live-secret-key-value';
            $c['summary'] = 'DELETE /users/5/api-keys/live-secret-key-value';
            return $c;
        });

        $shown = $this->controller($auth)->get($id)['data'];
        $this->assertSame('/users/5/api-keys/[redacted]', $shown['path']);
        $this->assertSame('DELETE /users/5/api-keys/[redacted]', $shown['summary']);
        $this->assertStringNotContainsString('live-secret-key-value', json_encode($shown));

        // The stored record keeps the key, so such a change stays applicable.
        $this->assertSame(
            '/users/5/api-keys/live-secret-key-value',
            $this->store->getStagedChangeForUser(5, $id)['path']
        );
    }

    /**
     * The exact-name secret list missed the credential fields that actually
     * exist on `202_users_pref`, both writable through the stageable
     * PUT /users/{id}/preferences.
     */
    public function testStagingRefusesCredentialFieldsTheExactNameListMisses(): void
    {
        $ctl = $this->controller($this->authFor(5, 'read,stage'));

        foreach ([
            'ipqs_api_key' => 'ipqs-live-secret',
            'user_slack_incoming_webhook' => 'https://hooks.slack.com/services/T0/B0/xxxxxxxx',
            'user_telegram_bot' => '123456789:AAliveTokenPart_-liveTokenPart123456 42',
            'webhook_url' => 'https://example.com/hook/secret-token',
            // The rest of the credential columns on that same table: the
            // ClickBank key, the Zaxaa signing signature, and the two LPO
            // bridge fields (lpo_bridge_config's value is JSON holding the
            // derived t202ctx signing key, so the column goes whole).
            'cb_key' => 'clickbank-live-secret',
            'zaxaa_api_signature' => 'zaxaa-live-signature',
            'lpo_site_key' => 'lpo-live-site-key',
            'lpo_bridge_config' => '{"webhook_id":3,"ctx_key":"deadbeef"}',
            'paykickstart_ipn_secret_keys' => 'pk-campaign-key-0001,pk-campaign-key-0002',
        ] as $field => $value) {
            try {
                $ctl->stage('PUT', '/users/5/preferences', [$field => $value], null);
                $this->fail("staging a payload carrying $field must be refused");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('carries a secret', $e->getMessage());
                $this->assertStringContainsString($field, $e->getFieldErrors()['staged'] ?? '');
            }
        }

        $this->assertSame([], $this->store->listStagedChangesForUser(5));
    }

    /**
     * The false-positive direction. Substring matching is deliberately
     * broad, so this pins that it does not swallow the ordinary write
     * surface sitting next to those fields — add a field here when adding
     * one to a stageable route.
     */
    public function testOrdinaryWriteFieldsAreNotMistakenForSecrets(): void
    {
        $ctl = $this->controller($this->authFor(5, 'read,stage'));

        $payload = [];
        foreach ([
            'user_pref_limit', 'user_pref_time_predefined', 'user_tracking_domain',
            'user_cpc_or_cpv', 'user_account_currency', 'user_pref_cloak_referer',
            'user_daily_email', 'chart_time_range', 'aff_campaign_name',
            'aff_campaign_url', 'aff_campaign_payout', 'aff_network_id',
            'user_name', 'user_email', 'text_ad_id', 'keyword_id',
            'rotator_name', 'model_name', 'scope_type', 'requested_format',
            // Names the broader forms of the credential needles would have
            // swallowed, kept here so a later widening fails loudly:
            // '_key' takes the keyword columns, 'signature' takes the
            // attribution verification columns, 'config' takes these two.
            'user_pref_keyword', 'user_keyword_searched_or_bidded',
            'export_keyword_status', 'signature_valid', 'signature_state',
            'attribution_signature', 'weighting_config', 'config',
        ] as $field) {
            $payload[$field] = 'x';
        }

        $this->assertSame([], $this->invokeSecretKeysIn($payload));

        $out = $ctl->stage('PUT', '/users/5/preferences', [
            'user_tracking_domain' => 'track.example.com',
            'user_account_currency' => 'USD',
        ], null);
        $this->assertSame(StagedChangesController::STATUS_STAGED, $out['data']['status']);
    }

    /** @param array<string, mixed> $payload @return string[] */
    private function invokeSecretKeysIn(array $payload): array
    {
        $m = new \ReflectionMethod(StagedChangesController::class, 'secretKeysIn');
        $m->setAccessible(true);
        return $m->invoke(null, $payload);
    }

    /**
     * A handler that throws *after* its write commits must not put the
     * proposal back on the queue: applying it again would perform the write
     * a second time. The handler says which case it is by the exception type.
     */
    public function testAnApplyThatFailedAfterItsWriteLandedIsNotRestaged(): void
    {
        $auth = $this->authFor(5);
        $id = $this->controller($auth)->stage('POST', '/campaigns', ['a' => 1], null)['data']['change_id'];

        try {
            $this->controller($auth)->apply($id, function (): void {
                throw new WriteCommittedException('campaign', new \RuntimeException('read-back failed'));
            });
            $this->fail('the WriteCommittedException must propagate');
        } catch (WriteCommittedException) {
            // expected
        }

        $stored = $this->store->getStagedChangeForUser(5, $id);
        $this->assertSame(StagedChangesController::STATUS_APPLY_INTERRUPTED, $stored['status']);
        $this->assertNotEmpty($stored['interrupted_at']);
    }

    public function testAnApplyThatFailedBeforeAnyWriteIsStillRestaged(): void
    {
        // The ordinary failure: nothing was written, so the proposal is still
        // applicable and must come back with the error recorded.
        $auth = $this->authFor(5);
        $id = $this->controller($auth)->stage('POST', '/campaigns', ['a' => 1], null)['data']['change_id'];

        try {
            $this->controller($auth)->apply($id, function (): void {
                throw new ValidationException('aff_campaign_name is required');
            });
            $this->fail('the ValidationException must propagate');
        } catch (ValidationException) {
            // expected
        }

        $stored = $this->store->getStagedChangeForUser(5, $id);
        $this->assertSame(StagedChangesController::STATUS_STAGED, $stored['status']);
        $this->assertStringContainsString('aff_campaign_name', $stored['last_error']);
    }

    /** A refusal that says what the applier's role may read is kept in the words the proposer's may. */
    public function testWhatIsKeptOfARefusalIsItsTextForTheRecord(): void
    {
        $auth = $this->authFor(5);
        foreach ([
            StagedChangesController::STATUS_STAGED => new ConflictException('a.example earned 40.00 more'),
            StagedChangesController::STATUS_APPLY_INTERRUPTED => new WriteCommittedException('rule', new \RuntimeException('a.example earned 40.00 more')),
        ] as $status => $refusal) {
            $id = $this->controller($auth)->stage('POST', '/campaigns', ['a' => 1], null)['data']['change_id'];
            $refusal->recordedAs('another version earned more');
            try {
                $this->controller($auth)->apply($id, static fn () => throw $refusal);
                $this->fail('the refusal must propagate');
            } catch (ConflictException | WriteCommittedException $e) {
                $this->assertSame($refusal, $e);
            }
            $stored = $this->store->getStagedChangeForUser(5, $id);
            $this->assertSame([$status, 'another version earned more'], [$stored['status'], $stored['last_error']]);
        }
    }

    /**
     * An approval queue an approver can only ever approve is not an approval
     * queue. The granular approver key the apply path exists to support must
     * be able to reject a proposal too.
     */
    public function testAGranularApproverKeyCanDiscardAsWellAsApply(): void
    {
        $proposer = $this->controller($this->authFor(5, 'read,stage'));
        $id = $proposer->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];

        $approver = $this->controller($this->authFor(5, 'read,campaigns:write'));
        $out = $approver->discard($id);

        $this->assertSame(StagedChangesController::STATUS_DISCARDED, $out['data']['status']);
    }

    public function testDiscardStillRefusesAKeyWithNoAuthorityOverTheArea(): void
    {
        $proposer = $this->controller($this->authFor(5, 'read,stage'));
        $id = $proposer->stage('PUT', '/campaigns/42', ['aff_campaign_payout' => '9.50'], null)['data']['change_id'];

        // Read-only over a different area: no claim on this change at all.
        $outsider = $this->controller($this->authFor(5, 'reports:read'));
        $this->expectException(AuthException::class);
        $outsider->discard($id);
    }

    public function testACredentialNestedInThePayloadIsStillRefused(): void
    {
        // The guard was top-level only, so a credential one level down went
        // straight into the ledger. Rotator rules already carry a nested
        // `redirects` array.
        $ctl = $this->controller($this->authFor(5, 'read,stage'));

        try {
            $ctl->stage('POST', '/rotators/7/rules', [
                'rule_name' => 'geo',
                'redirects' => [
                    ['name' => 'us', 'webhook_url' => 'https://hooks.example.com/T0/B0/secret'],
                ],
            ], null);
            $this->fail('a nested credential must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('carries a secret', $e->getMessage());
            $this->assertStringContainsString('redirects.0.webhook_url', $e->getFieldErrors()['staged'] ?? '');
        }

        $this->assertSame([], $this->store->listStagedChangesForUser(5));
    }

    public function testAMistypedListFilterIsRejectedRatherThanReturningNothing(): void
    {
        // `?all=true` quietly returned only the caller's own changes, so an
        // approver read an empty queue as "nothing pending".
        $ctl = $this->controller($this->authFor(5));

        foreach ([['all' => 'true'], ['status' => 'aplied']] as $params) {
            try {
                $ctl->list($params);
                $this->fail('mistyped filter must be rejected: ' . json_encode($params));
            } catch (ValidationException) {
                // expected
            }
        }

        // The valid forms still work.
        $this->assertIsArray($ctl->list(['status' => 'staged'])['data']);
        $this->assertIsArray($ctl->list([])['data']);
    }

    public function testAFreshApplyingClaimIsStillProtected(): void
    {
        $auth = $this->authFor(5);
        $id = $this->controller($auth)->stage('POST', '/campaigns', ['a' => 1], null)['data']['change_id'];
        $this->store->updateStagedChange(5, $id, function (array $c): array {
            $c['status'] = StagedChangesController::STATUS_APPLYING;
            $c['applying_since'] = time();
            return $c;
        });

        $this->expectException(ConflictException::class);
        $this->controller($auth)->apply($id, fn() => $this->fail('a live apply must not be double-dispatched'));
    }

}
