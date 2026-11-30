<?php

declare(strict_types=1);

namespace Tests\Apps\Android;

use Api\V3\Apps\Android\InstallClassifier;
use Api\V3\Apps\Android\InstallPayload;
use Api\V3\Apps\Android\InstallVerdict;
use Api\V3\Apps\Android\MatchState;
use Api\V3\Apps\AppPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * The classifier's second step and the trust bit, on every member of a
 * boundary grid (documentation/invariants/schema.md, SCHEMA-01 and -02).
 *
 * An install is paid only as `attributed` with trust 1, so the rule is
 * written here a second time as one conjunction, with no order to get
 * wrong, and the real code is run against it on every combination of each
 * input at, one below and one above each threshold it reads.
 */
final class InstallClassifierIsTotalAndExclusiveTest extends TestCase
{
    private const OURS = 1_727_200_000;
    private const USER = 1;
    private const REGISTRATION = 5;
    private const CLICK = 42;
    private const RECEIVED = self::OURS + 90;

    private static function payload(?int $googleClick, ?int $installBegin): InstallPayload
    {
        return InstallPayload::fromDecoded([
            'install_uuid' => '11111111-2222-4333-8444-555555555555',
            'app_key' => 'com.example.app',
            'store' => 'google_play',
            'test' => false,
            'referrer' => [
                'status' => 'ok',
                'install_referrer' => 'p202=42.AAAAAAAAAAAAAAAA',
                'referrer_click_timestamp_seconds' => self::OURS + 5,
                'install_begin_timestamp_seconds' => self::OURS + 60,
                'referrer_click_timestamp_server_seconds' => $googleClick ?? 0, // 0 is the wire's "Play gave none"
                'install_begin_timestamp_server_seconds' => $installBegin ?? 0,
            ],
        ]);
    }

    /** @return \Generator<int, array{bool, int, ?int, ?int, ?int, int, bool, int}> */
    private static function grid(): \Generator
    {
        $skew = InstallClassifier::CLOCK_SKEW;
        $delay = InstallClassifier::MAX_STORE_DELAY;
        $ttl = InstallClassifier::PENDING_CLICK_TTL;
        foreach ([true, false] as $recorded) {
            foreach ([self::USER, 2] as $owner) {
                foreach ([null, self::REGISTRATION, 4, 6] as $linked) {
                    foreach ([null, -$skew - 1, -$skew, -$skew + 1, 0, $delay - 1, $delay, $delay + 1] as $googleOffset) {
                        foreach ([0, 1, 7, AppPolicy::MAX_WINDOW_DAYS, -1] as $window) {
                            $edge = $window * 86400;
                            foreach ([null, -$skew - 2, -$skew - 1, -$skew, 0, $delay, $delay + 1, $edge - 1, $edge, $edge + 1] as $beginOffset) {
                                foreach ([false, true] as $hasInstall) {
                                    foreach ([0, $ttl - 1, $ttl] as $age) {
                                        yield [$recorded, $owner, $linked, $googleOffset, $beginOffset, $window, $hasInstall, $age];
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    public function testEveryCombinationLandsInExactlyTheStateTheRuleNames(): void
    {
        $seen = [];
        $checked = Property::exhaust(
            'withClick() answers the one state the written rule names, and names the click only when attributed',
            self::grid(),
            static function (array $in) use (&$seen): void {
                [$recorded, $owner, $linked, $googleOffset, $beginOffset, $window, $hasInstall, $age] = $in;
                $google = $googleOffset === null ? null : self::OURS + $googleOffset;
                $begin = $beginOffset === null ? null : self::OURS + $beginOffset;
                $click = $recorded
                    ? ['user_id' => $owner, 'campaign_id' => 3, 'click_time' => self::OURS, 'campaign_registration_id' => $linked]
                    : null;
                $got = InstallClassifier::withClick(
                    self::payload($google, $begin), self::CLICK, $click, self::USER, self::REGISTRATION,
                    $window, $hasInstall, self::RECEIVED, self::RECEIVED + $age
                );

                // The rule, as conditions that either hold or do not.
                $mine = $recorded && $owner === self::USER && ($linked === null || $linked === self::REGISTRATION);
                $placed = $google !== null && $begin !== null && $begin >= $google
                    && $google >= self::OURS - InstallClassifier::CLOCK_SKEW
                    && $google <= self::OURS + InstallClassifier::MAX_STORE_DELAY;
                $inWindow = $placed && $window > 0 && $begin - self::OURS < $window * 86400;
                $attributed = $mine && $placed && $inWindow && !$hasInstall;

                self::assertSame($attributed, $got['state'] === MatchState::ATTRIBUTED);
                self::assertSame($attributed ? self::CLICK : null, $got['click_id']);

                $expected = match (true) {
                    !$recorded => $age >= InstallClassifier::PENDING_CLICK_TTL ? MatchState::BAD_TOKEN : MatchState::PENDING_CLICK,
                    !$mine => MatchState::FOREIGN_CLICK,
                    !$placed => MatchState::IMPLAUSIBLE,
                    !$inWindow => MatchState::OUTSIDE_WINDOW,
                    $hasInstall => MatchState::DUPLICATE_CLICK,
                    default => MatchState::ATTRIBUTED,
                };
                self::assertSame($expected, $got['state']);
                self::assertNotSame('', $got['reason']);
                $seen[$got['state']->value] = true;
            }
        );
        self::assertSame(2 * 2 * 4 * 8 * 5 * 10 * 2 * 3, $checked);
        ksort($seen);
        self::assertSame(
            ['attributed', 'bad_token', 'duplicate_click', 'foreign_click', 'implausible', 'outside_window', 'pending_click'],
            array_keys($seen),
            'the grid reaches every state the second step can answer'
        );
    }

    public function testOnlyAnAttributedInstallIsTrustedAndATestOneOnlyWhereTestSignalsCount(): void
    {
        $domain = [];
        foreach (MatchState::cases() as $state) {
            foreach ([false, true] as $test) {
                foreach ([false, true] as $accept) {
                    $domain[] = [$state, $test, $accept];
                }
            }
        }
        $checked = Property::exhaust(
            'trust is 1 exactly for attributed (and, for a test install, an accepting registration); a refuted state is 0 whatever the flags',
            $domain,
            static function (array $in): void {
                [$state, $test, $accept] = $in;
                $policy = AppPolicy::withTestSignals($accept);
                $bit = (new InstallVerdict($state, $test))->trustBit($policy);
                self::assertSame($state === MatchState::ATTRIBUTED && (!$test || $accept), $bit === 1);
                $refuted = in_array($state, [MatchState::BAD_TOKEN, MatchState::FOREIGN_CLICK, MatchState::IMPLAUSIBLE, MatchState::INTEGRITY_FAILED], true);
                self::assertSame($refuted, $bit === 0);
                self::assertSame($refuted, $state->isRefuted());
                // Trusted, refuted and pending are three disjoint sets of states.
                self::assertLessThanOrEqual(1, (int) ($bit === 1) + (int) $state->isRefuted() + (int) $state->isPending());
                self::assertSame($state, MatchState::from($state->value));
            }
        );
        self::assertSame(13 * 2 * 2, $checked);
    }
}
