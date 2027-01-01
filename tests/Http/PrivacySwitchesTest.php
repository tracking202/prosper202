<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\PrivacyMode;
use Prosper202\Http\PrivacyPurpose;
use Prosper202\Http\PrivacySwitches;

final class PrivacySwitchesTest extends TestCase
{
    /** @return array<string, string> */
    private static function columns(string $single, string $masking, string $cookies, string $consent): array
    {
        return [
            'user_pref_privacy' => $single,
            'user_pref_privacy_masking' => $masking,
            'user_pref_privacy_cookies' => $cookies,
            'user_pref_privacy_consent' => $consent,
        ];
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function rows(): iterable
    {
        yield 'no purpose columns yet' => [['user_pref_privacy' => 'eu'], self::columns('eu', 'eu', 'eu', 'eu')];
        yield 'purposes unset follow the single setting' => [
            ['user_pref_privacy' => 'disabled', 'user_pref_privacy_masking' => null, 'user_pref_privacy_cookies' => null],
            self::columns('disabled', 'disabled', 'disabled', 'disabled'),
        ];
        yield 'split' => [
            self::columns('all', 'all', 'disabled', 'eu'),
            self::columns('all', 'all', 'disabled', 'eu'),
        ];
        yield 'an older version loosened the single setting' => [
            self::columns('disabled', 'all', 'eu', 'eu'),
            self::columns('disabled', 'disabled', 'disabled', 'disabled'),
        ];
        yield 'an older version tightened it' => [
            self::columns('all', 'disabled', 'eu', 'eu'),
            self::columns('all', 'all', 'all', 'all'),
        ];
        yield 'a purpose that is no setting holds back' => [
            self::columns('disabled', 'EU', 'disabled', 'disabled'),
            self::columns('all', 'all', 'disabled', 'disabled'),
        ];
        yield 'a single setting that is none holds back' => [
            ['user_pref_privacy' => 'off'],
            self::columns('all', 'all', 'all', 'all'),
        ];
        yield 'no setting at all holds back' => [[], self::columns('all', 'all', 'all', 'all')];
    }

    /**
     * @dataProvider rows
     * @param array<string, mixed> $row
     * @param array<string, string> $want
     */
    public function testARowReadsAsItsSwitches(array $row, array $want): void
    {
        self::assertSame($want, PrivacySwitches::fromRow($row)->columns());
    }

    /**
     * An account whose three switches are its old setting decides everything
     * as the setting did: the upgrade changes nothing.
     */
    public function testUniformSwitchesDecideAsTheSingleSettingDid(): void
    {
        foreach (['disabled', 'eu', 'all'] as $setting) {
            foreach ([true, false] as $inEu) {
                $mayBeInEu = static fn (): bool => $inEu;
                $inFull = PrivacyMode::tracksInFull($setting, $mayBeInEu);
                $switches = PrivacySwitches::fromRow(['user_pref_privacy' => $setting]);
                foreach (PrivacyPurpose::cases() as $purpose) {
                    self::assertSame(!$inFull, $switches->holdsBack($purpose, $mayBeInEu), "$setting {$purpose->value}");
                }
                foreach ([true, false] as $saidYes) {
                    self::assertSame($inFull, $switches->mayRecognise($saidYes, $mayBeInEu), "$setting, a yes changes nothing");
                }
                self::assertSame($setting, $switches->overall());
                self::assertSame($setting, $switches->addressSharing());
            }
        }
    }

    public function testTheConsentSwitchAloneLetsAYesThrough(): void
    {
        $eu = static fn (): bool => true;
        $askFirst = PrivacySwitches::fromRow(self::columns('eu', 'disabled', 'disabled', 'eu'));
        self::assertFalse($askFirst->mayRecognise(false, $eu));
        self::assertTrue($askFirst->mayRecognise(true, $eu));
        self::assertTrue($askFirst->mayRecognise(false, static fn (): bool => false), 'nobody outside Europe is asked');

        $noCookies = PrivacySwitches::fromRow(self::columns('eu', 'disabled', 'eu', 'disabled'));
        self::assertFalse($noCookies->mayRecognise(true, $eu), 'the cookie switch does not take a yes');
        self::assertFalse($noCookies->holdsBack(PrivacyPurpose::Masking, $eu));
    }

    public function testTwoAccountsTakeTheStricterOfEachSwitch(): void
    {
        $install = PrivacySwitches::fromRow(self::columns('eu', 'eu', 'disabled', 'disabled'));
        $owner = PrivacySwitches::fromRow(self::columns('all', 'disabled', 'all', 'disabled'));
        self::assertSame(self::columns('all', 'eu', 'all', 'disabled'), $install->with($owner)->columns());
    }

    public function testAChangeWritesOnlyTheSwitchItNames(): void
    {
        $now = PrivacySwitches::uniform('eu');
        self::assertSame(
            self::columns('eu', 'eu', 'disabled', 'eu'),
            $now->changedBy(['user_pref_privacy_cookies' => 'disabled'])->columns()
        );
        self::assertSame(
            self::columns('all', 'all', 'all', 'all'),
            $now->changedBy(['user_pref_privacy' => 'all'])->columns(),
            'the single setting alone sets every switch'
        );
        self::assertSame(
            self::columns('eu', 'eu', 'eu', 'disabled'),
            $now->changedBy(self::columns('eu', 'eu', 'eu', 'disabled'))->columns(),
            'a GET body with one switch changed'
        );
        $split = PrivacySwitches::fromRow(self::columns('eu', 'eu', 'disabled', 'disabled'));
        self::assertSame(
            self::columns('eu', 'eu', 'eu', 'eu'),
            $split->changedBy(['user_pref_privacy' => 'eu'])->columns(),
            'alone it is no echo, whatever it holds now'
        );
    }

    /** A GET body with only the single setting changed says two things: neither is dropped unsaid. */
    public function testASingleSettingItsSwitchesContradictIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('come to eu');
        PrivacySwitches::uniform('eu')->changedBy(self::columns('disabled', 'eu', 'eu', 'eu'));
    }

    public function testEffectiveAnswersNoColumnTheRowLacks(): void
    {
        self::assertSame(['user_pref_privacy' => 'eu'], PrivacySwitches::effective(['user_pref_privacy' => 'eu']));
        self::assertSame(
            ['user_pref_privacy' => 'eu', 'user_pref_privacy_masking' => 'eu'],
            PrivacySwitches::effective(['user_pref_privacy' => 'eu', 'user_pref_privacy_masking' => null])
        );
    }
}
