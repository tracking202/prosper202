<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;
use Prosper202\Consent\Signals\ConsentSignals;
use Prosper202\Consent\Signals\SignalAnswer;
use Prosper202\Consent\Signals\SignalPolicy;
use Prosper202\Consent\Signals\TcfString;
use Prosper202\Consent\Signals\UsPrivacyString;
use Prosper202\User\PreferenceRules;

/** The TCF strings are IAB Tech Lab's encoder's (@iabgpp/cmpapi 3.2.0), purposes as each key says. */
final class ConsentSignalsTest extends TestCase
{
    private const YES = 'CQvrpYAQvrpYAAfAAAENAAFgAMIAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA';
    private const NO = 'CQvrpYAQvrpYAAfAAAENAAFgAAAAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA';

    /** @return array<string, array{string, SignalAnswer}> */
    public static function tcf(): array
    {
        return [
            'purposes 1, 2 and 7' => [self::YES, SignalAnswer::Yes],
            'none' => [self::NO, SignalAnswer::No],
            'purpose 1 alone' => ['CQvrpYAQvrpYAAfAAAENAAFgAIAAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA', SignalAnswer::No],
            'purpose 7 alone' => ['CQvrpYAQvrpYAAfAAAENAAFgAAIAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA', SignalAnswer::No],
            'all but purpose 1' => ['CQvrpYAQvrpYAAfAAAENAAFgAH_AAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YAAAAAAAAAAA', SignalAnswer::No],
            'purpose 1 to all, 7 to the publisher' =>
                ['CQvrpYAQvrpYAAfAAAENAAFgAIAAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.YEAAAAAAAAAA', SignalAnswer::Yes],
            'both to the publisher' =>
                ['CQvrpYAQvrpYAAfAAAENAAFgAAAAAAAAAAAAF5wAwABAAGAXmAAAAAAA.IAAA.cEAAAAAAAAAA', SignalAnswer::Yes],
            'the specification\'s example, which consents to nothing' =>
                ['CQSbk4AQSbk4ANwAAAENAwCgAAAAAAAAAAYgACPAAAAA.IDKQA4AAgAKAGQAygAAA.YAAAAAAAAAAA', SignalAnswer::No],
            'the core alone' => ['CQvrpYAQvrpYAAfAAAENAAFgAMIAAAAAAAAAF5wAwABAAGAXmAAAAAAA', SignalAnswer::Yes],
            // Bit 138 cleared: a global-scope string, no longer valid.
            'not service specific' =>
                ['CQvrpYAQvrpYAAfAAAENAAFAAMIAAAAAAAAAF5wAwABAAGAXmAAAAAAA', SignalAnswer::Unreadable],
            'TCF v1' => ['BOEFEAyOEFEAyAHABDENAI4AAAB9vABAASA', SignalAnswer::Unreadable],
            'cut short' => ['CQvrpYAQvrpYAAfAAAENAAFgAMI', SignalAnswer::Unreadable],
            'not a string of the kind' => ['yes', SignalAnswer::Unreadable],
        ];
    }

    /** @dataProvider tcf */
    public function testATcfStringIsAYesOnlyForPurposesOneAndSeven(string $string, SignalAnswer $expected): void
    {
        self::assertSame($expected, TcfString::answer($string));
    }

    /** @return array<string, array{string, ?SignalAnswer}> */
    public static function usPrivacy(): array
    {
        return ['not opted out' => ['1YNN', SignalAnswer::Yes], 'opted out' => ['1NYN', SignalAnswer::No],
            'opted out, the rest unknown' => ['1-Y-', SignalAnswer::No], 'does not apply' => ['1---', null],
            'sale unknown while the rest applies' => ['1Y-N', SignalAnswer::Unreadable],
            'version 2' => ['2YNN', SignalAnswer::Unreadable], 'lower case' => ['1ynn', SignalAnswer::Unreadable],
            'a newline after it' => ["1YNN\n", SignalAnswer::Unreadable]];
    }

    /** @dataProvider usPrivacy */
    public function testAUsPrivacyString(string $string, ?SignalAnswer $expected): void
    {
        self::assertSame($expected, UsPrivacyString::answer($string));
    }

    public function testTheMostRestrictiveCookieDecides(): void
    {
        $read = static fn (array $cookies): array => array_values((array) ConsentSignals::fromCookies($cookies));
        self::assertSame([null, null], $read([]));
        self::assertSame([null, null], $read(['euconsent-v2' => ' ', '__gpp' => '']));
        self::assertSame([SignalAnswer::Yes, null], $read(['euconsent-v2' => self::YES]));
        self::assertSame([SignalAnswer::No, null], $read(['euconsent-v2' => self::YES, '__gpp' => 'DBABMA~' . self::NO]));
        self::assertSame([SignalAnswer::Unreadable, null], $read(['euconsent-v2' => [self::YES]]));
        self::assertSame([null, SignalAnswer::No], $read(['usprivacy' => '1YYN', 'us_privacy' => '1YNN']));
        self::assertSame([null, SignalAnswer::No], $read(['us_privacy' => '1YYN']));
        self::assertSame(
            [null, SignalAnswer::Yes],
            $read(['__gpp' => 'DBABLA~CAASAAAAAABA.QA', '__gpp_sid' => '8', 'usprivacy' => '1YNN']),
            'the national section is not in force'
        );
    }

    /** @return array<string, array{string, bool, array<string, string>, array<string, string>, ?string}> */
    public static function decisions(): array
    {
        $yes = ['euconsent-v2' => self::YES];
        $no = ['euconsent-v2' => self::NO];
        $out = ['usprivacy' => '1YYN'];
        $in = ['usprivacy' => '1YNN'];
        $bad = ['usprivacy' => 'x'];

        // setting, held back, cookies, the request's own answer => p202_consent
        return [
            'off reads nothing' => ['off', true, $no, [], null],
            'no cookie decides nothing' => ['all', true, [], [], null],
            'restricted: a yes lets a held visitor through' => ['restricted', true, $yes, [], '1'],
            'restricted: a no refuses for them' => ['restricted', true, $no, [], '0'],
            'restricted: an opt-out refuses for them' => ['restricted', true, $out, [], '0'],
            'restricted: not opting out is no yes' => ['restricted', true, $in, [], null],
            'restricted: a string that does not read is no yes' => ['restricted', true, ['euconsent-v2' => 'x'], [], null],
            'restricted: nobody else is touched by a no' => ['restricted', false, $no, [], null],
            'restricted: nor by an opt-out' => ['restricted', false, $out, [], null],
            'all: an opt-out refuses' => ['all', false, $out, [], '0'],
            'all: an opt-out that does not read refuses' => ['all', false, $bad, [], '0'],
            'all: a TCF no refuses' => ['all', false, $no, [], '0'],
            'all: not opting out leaves the visitor as they are' => ['all', false, $in, [], null],
            'all: a held visitor with an unreadable opt-out still needs a yes' => ['all', true, $bad, [], null],
            'the request\'s refusal stands over a cookie\'s yes' => ['all', true, $yes, ['p202_consent' => '0'], '0'],
            'a cookie\'s no wins over the request\'s yes' => ['all', true, $no, ['p202_consent' => '1'], '0'],
            'the request\'s yes stands over a string that does not read' =>
                ['restricted', true, ['euconsent-v2' => 'x'], ['p202_consent' => '1'], '1'],
        ];
    }

    /** @dataProvider decisions */
    public function testThePolicy(string $setting, bool $held, array $cookies, array $get, ?string $expected): void
    {
        $out = SignalPolicy::apply($get + ['t202id' => '1'], ConsentSignals::fromCookies($cookies), $setting, static fn () => $held);
        self::assertSame($expected, $out['p202_consent'] ?? null);
        self::assertSame('1', $out['t202id']);
    }

    public function testThePreferenceTakesExactlyTheSettingsThePolicyKnows(): void
    {
        self::assertSame(SignalPolicy::SETTINGS, PreferenceRules::CHOICES[SignalPolicy::COLUMN]);
    }

    public function testTheSettingFollowsTheConsentToolsSwitchUntilChosen(): void
    {
        self::assertSame('restricted', SignalPolicy::fromRow([]));
        self::assertSame('restricted', SignalPolicy::fromRow(['user_pref_consent_tools' => 1]));
        self::assertSame('off', SignalPolicy::fromRow(['user_pref_consent_tools' => '0']));
        self::assertSame('all', SignalPolicy::fromRow(['user_pref_consent_tools' => 0, 'user_pref_consent_signals' => 'all']));
        self::assertSame('all', SignalPolicy::fromRow(['user_pref_consent_signals' => 'OFF']), 'an unreadable value holds back');
    }
}
