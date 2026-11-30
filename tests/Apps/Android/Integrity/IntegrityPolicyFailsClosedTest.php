<?php

declare(strict_types=1);

namespace Tests\Apps\Android\Integrity;

use Api\V3\Apps\Android\Integrity\IntegrityMode;
use Api\V3\Apps\Android\Integrity\IntegrityPolicy;
use Api\V3\Apps\Android\Integrity\IntegrityState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * A Play Integrity verdict passes only when every field says what the
 * policy asks for (documentation/invariants/schema.md, SCHEMA-07): each
 * field is given every shape Google's JSON could arrive in, and every
 * combination is judged. The first member of each list is the only
 * passing one, or the list says which members pass.
 */
final class IntegrityPolicyFailsClosedTest extends TestCase
{
    private const PACKAGE = 'com.example.summit';
    private const RECEIVED = 1_727_200_200;
    private const HASH = '24e659a4f8d70b46db15a679b91d44d5cb6d19e42fd3208568a96d0552dbd106';
    private const ABSENT = "\0absent";

    /** @return array<string, list<array{mixed, bool}>> field => [value, passes] */
    private static function shapes(): array
    {
        $at = static fn (int $offset): string => (string) ((self::RECEIVED + $offset) * 1000);

        return [
            'requestPackageName' => [[self::PACKAGE, true], ['com.other.app', false], [self::ABSENT, false],
                [[self::PACKAGE], false], [self::PACKAGE . ' ', false]],
            'packageName' => [[self::PACKAGE, true], [self::ABSENT, true], [null, true], ['com.other.app', false], [[self::PACKAGE], false]],
            'requestHash' => [[self::HASH, true], [self::ABSENT, false], [strtoupper(self::HASH), false],
                [str_repeat('0', 64), false], [[self::HASH], false]],
            'timestampMillis' => [[$at(-30), true], [(self::RECEIVED - 30) * 1000, true], [$at(-IntegrityPolicy::MAX_TOKEN_AGE), true],
                [$at(IntegrityPolicy::CLOCK_SKEW), true], [$at(-IntegrityPolicy::MAX_TOKEN_AGE - 1), false],
                [$at(IntegrityPolicy::CLOCK_SKEW + 1), false], [self::ABSENT, false],
                [(float) ((self::RECEIVED - 30) * 1000), false], ['1e15', false]],
            'appRecognitionVerdict' => [['PLAY_RECOGNIZED', true], ['UNRECOGNIZED_VERSION', false],
                [self::ABSENT, false], ['play_recognized', false], [['PLAY_RECOGNIZED'], false]],
            'deviceRecognitionVerdict' => [[['MEETS_DEVICE_INTEGRITY'], true], [['MEETS_STRONG_INTEGRITY'], true],
                [['MEETS_BASIC_INTEGRITY', 'MEETS_DEVICE_INTEGRITY'], true], [['MEETS_BASIC_INTEGRITY'], false],
                [[], false], [self::ABSENT, false], ['MEETS_DEVICE_INTEGRITY', false],
                [['a' => 'MEETS_DEVICE_INTEGRITY'], false], [[['MEETS_DEVICE_INTEGRITY']], false]],
            'appLicensingVerdict' => [['LICENSED', true], ['UNEVALUATED', true], [self::ABSENT, true], [null, true], ['UNLICENSED', false]],
        ];
    }

    /** @return \Generator<int, array<string, array{mixed, bool}>> */
    private static function combinations(): \Generator
    {
        $shapes = self::shapes();
        $names = array_keys($shapes);
        $index = array_fill(0, count($names), 0);
        while (true) {
            $pick = [];
            foreach ($names as $i => $name) {
                $pick[$name] = $shapes[$name][$index[$i]];
            }
            yield $pick;
            for ($i = count($names) - 1; $i >= 0; $i--) {
                if (++$index[$i] < count($shapes[$names[$i]])) {
                    continue 2;
                }
                $index[$i] = 0;
            }

            return;
        }
    }

    public function testAVerdictIsValidOnlyWhenEveryFieldPasses(): void
    {
        $valid = 0;
        $checked = Property::exhaust(
            'judge() answers valid exactly when every field holds a passing value',
            self::combinations(),
            static function (array $pick) use (&$valid): void {
                $payload = ['requestDetails' => [], 'appIntegrity' => [], 'deviceIntegrity' => [], 'accountDetails' => []];
                $home = ['requestPackageName' => 'requestDetails', 'requestHash' => 'requestDetails', 'timestampMillis' => 'requestDetails',
                    'packageName' => 'appIntegrity', 'appRecognitionVerdict' => 'appIntegrity',
                    'deviceRecognitionVerdict' => 'deviceIntegrity', 'appLicensingVerdict' => 'accountDetails'];
                $passes = true;
                foreach ($pick as $field => [$value, $ok]) {
                    $passes = $passes && $ok;
                    if ($value !== self::ABSENT) {
                        $payload[$home[$field]][$field] = $value;
                    }
                }
                $judgement = IntegrityPolicy::judge($payload, self::PACKAGE, self::HASH, self::RECEIVED);
                self::assertSame($passes, $judgement->valid, $judgement->code);
                self::assertSame($passes, $judgement->code === 'valid');
                self::assertLessThanOrEqual(1024, strlen($judgement->summaryJson()));
                $valid += (int) $passes;
            }
        );
        self::assertSame(5 * 5 * 5 * 9 * 5 * 9 * 5, $checked);
        self::assertSame(1 * 3 * 1 * 4 * 1 * 3 * 4, $valid);
    }

    public function testAFieldInAShapeGoogleDoesNotSendNeverPasses(): void
    {
        $home = ['requestPackageName' => 'requestDetails', 'requestHash' => 'requestDetails', 'timestampMillis' => 'requestDetails',
            'packageName' => 'appIntegrity', 'appRecognitionVerdict' => 'appIntegrity', 'deviceRecognitionVerdict' => 'deviceIntegrity'];
        $at = (string) ((self::RECEIVED - 30) * 1000);
        $odd = [null, true, false, 0, 1, -1, 1.5, '', '0', ' ', [], [true], [null], ['x' => 'y'], 'COM.EXAMPLE.SUMMIT', 'MEETS_VIRTUAL_INTEGRITY',
            ['MEETS_VIRTUAL_INTEGRITY'], ' ' . $at, $at . ' ', '+' . $at, '0' . $at, PHP_INT_MAX, (string) PHP_INT_MAX, '99999999999999999'];
        $domain = [];
        foreach (array_keys($home) as $field) {
            foreach ($odd as $value) {
                if ($field === 'packageName' && $value === null) {
                    continue; // absent: Google sends it only when it recognised the app
                }
                $domain[] = [$field, $value];
            }
        }
        $checked = Property::exhaust(
            'one required field in an unexpected shape, everything else passing, is not valid',
            $domain,
            static function (array $in) use ($home): void {
                [$field, $value] = $in;
                $payload = IntegrityPolicyTest::passing();
                $payload[$home[$field]][$field] = $value;
                self::assertFalse(IntegrityPolicy::judge($payload, self::PACKAGE, self::HASH, self::RECEIVED)->valid);
            }
        );
        self::assertSame(6 * 24 - 1, $checked);
    }

    public function testAVerdictWithoutItsSectionsIsNeverValid(): void
    {
        $whole = IntegrityPolicyTest::passing();
        self::assertTrue(IntegrityPolicy::judge($whole, self::PACKAGE, self::HASH, self::RECEIVED)->valid);
        $domain = [];
        foreach (['requestDetails', 'appIntegrity', 'deviceIntegrity'] as $section) {
            foreach ([self::ABSENT, null, 'x', 1, true, []] as $shape) {
                $domain[] = [$section, $shape];
            }
        }
        Property::exhaust(
            'a verdict whose required section is missing or not an object is not valid',
            $domain,
            static function (array $in) use ($whole): void {
                [$section, $shape] = $in;
                $payload = $whole;
                unset($payload[$section]);
                if ($shape !== self::ABSENT) {
                    $payload[$section] = $shape;
                }
                self::assertFalse(IntegrityPolicy::judge($payload, self::PACKAGE, self::HASH, self::RECEIVED)->valid);
            }
        );
    }

    public function testOnlyTheThreeWrittenModesAreNotRequire(): void
    {
        $stored = ['off', 'observe', 'require', 'OFF', 'Off', 'off ', ' off', 'of', '', '0', 'none', 'false', null, 0, false, true, [], 1.0, "off\0"];
        Property::exhaust(
            'a stored mode that is not exactly off or observe requires Play Integrity',
            $stored,
            static function (mixed $value): void {
                $mode = IntegrityMode::fromStored($value);
                self::assertSame($value === 'off' ? IntegrityMode::OFF : ($value === 'observe' ? IntegrityMode::OBSERVE : IntegrityMode::REQUIRE), $mode);
            }
        );
        foreach (IntegrityMode::cases() as $mode) {
            foreach ([true, false] as $token) {
                $state = IntegrityState::onArrival($mode, $token);
                self::assertNotSame(IntegrityState::VALID, $state, 'no install arrives verified');
                self::assertSame($mode->decodes() && $token, $state === IntegrityState::PENDING);
            }
        }
    }
}
