<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\PurLinkProof;
use Prosper202\Click\PurLinkSubid;
use Prosper202\Click\RecordedClicks;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A proof says what it was issued for and nothing else
 * (documentation/invariants/click.md, CLICK-16): verify() answers the click,
 * page, account and expiry issue() was given, for that purpose, until that
 * time; and a proof with any one field changed to another valid value
 * verifies as nothing. The proof is what lets a browser record an exit or
 * fire pixels for a click.
 */
final class PurLinkProofRoundTripTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';
    private const PURPOSES = [PurLinkProof::EXIT, PurLinkProof::PIXELS, PurLinkProof::UPDATE, PurLinkProof::BROWSER_REF];

    protected function tearDown(): void
    {
        RecordedClicks::reset();
    }

    public function testAProofVerifiesAsExactlyWhatItWasIssuedFor(): void
    {
        Property::forAll(
            'verify(issue(fields)) is fields, and a proof with one field replaced verifies as nothing',
            static function (Randomizer $r): array {
                $id = static fn (): int => $r->getInt(0, 3) === 0 ? $r->getInt(1, 9) : $r->getInt(1, 99_999_999_999);

                return [
                    self::PURPOSES[$r->getInt(0, 3)], $id(), $id(), $id(),
                    $r->getInt(1, 2_000_000_000), $r->getInt(1, PurLinkProof::MAX_LIFETIME),
                    $r->getInt(0, 4), $r->getInt(1, 99_999_999_999),
                ];
            },
            static function (array $case): void {
                [$purpose, $click, $page, $user, $now, $lifetime, $field, $other] = $case;
                RecordedClicks::reset();
                RecordedClicks::note($click);
                $proof = PurLinkProof::issue($purpose, $click, $page, $user, $now, $lifetime, self::KEY);

                $claims = ['click_id' => $click, 'landing_page_id' => $page, 'user_id' => $user, 'expires' => $now + $lifetime];
                self::assertSame($claims, PurLinkProof::verify($proof, $purpose, $now, self::KEY));
                self::assertSame($claims, PurLinkProof::verify($proof, $purpose, $now + $lifetime - 1, self::KEY));
                self::assertNull(PurLinkProof::verify($proof, $purpose, $now + $lifetime, self::KEY), 'expired');
                self::assertNull(PurLinkProof::verify($proof, $purpose, $now, strrev(self::KEY)), 'another key');
                foreach (self::PURPOSES as $another) {
                    if ($another !== $purpose) {
                        self::assertNull(PurLinkProof::verify($proof, $another, $now, self::KEY), $another);
                    }
                }

                $parts = explode('.', $proof);
                self::assertCount(6, $parts);
                $changed = $parts;
                $changed[$field] = $field === 0
                    ? self::PURPOSES[(array_search($purpose, self::PURPOSES, true) + 1) % 4]
                    : (string) ($parts[$field] === (string) $other ? $other + 1 : $other);
                $forged = implode('.', $changed);
                foreach (self::PURPOSES as $asked) {
                    self::assertNull(PurLinkProof::verify($forged, $asked, $now, self::KEY), $forged);
                }
                // A noncanonical spelling of a signed number is no proof either.
                $padded = $parts;
                $padded[2] = '0' . $padded[2];
                self::assertNull(PurLinkProof::verify(implode('.', $padded), $purpose, $now, self::KEY));

                if ($purpose !== PurLinkProof::EXIT) {
                    return;
                }
                // The SubID issued from an exit proof checks against its click's page and account only.
                $subid = PurLinkSubid::issue($proof, (string) $other, $now, self::KEY);
                $parsed = PurLinkSubid::parse($subid);
                self::assertSame([$click, $other], [$parsed['click_id'] ?? null, $parsed['campaign_public_id'] ?? null]);
                self::assertTrue(PurLinkSubid::check($parsed, $page, $user, self::KEY));
                self::assertFalse(PurLinkSubid::check($parsed, $page + 1, $user, self::KEY));
                self::assertFalse(PurLinkSubid::check($parsed, $page, $user + 1, self::KEY));
                self::assertFalse(PurLinkSubid::check(['click_id' => $click + 1] + $parsed, $page, $user, self::KEY));
                self::assertFalse(PurLinkSubid::check(['campaign_public_id' => $other + 1] + $parsed, $page, $user, self::KEY));
            },
            400
        );
    }
}
