<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;
use Prosper202\Consent\BannerSettings;
use Prosper202\Consent\ConsentIntake;
use Prosper202\Consent\ConsentProof;
use Prosper202\Click\PurLinkProof;
use Prosper202\Click\RecordedClicks;

final class BannerSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        RecordedClicks::reset();
    }

    public function testAnEmptyWordingIsTheDefaultAndASwitchIsOnUnlessZero(): void
    {
        $s = BannerSettings::fromRow(['user_pref_consent_banner' => '1', 'user_pref_consent_tools' => 0]);
        self::assertTrue($s->bannerOn);
        self::assertFalse($s->readsTools);
        self::assertSame(BannerSettings::DEFAULT_TITLE, $s->texts['user_consent_title']);
        self::assertSame('', $s->policyUrl);
        foreach ([null, '2', 'x', 1] as $unread) {
            $read = BannerSettings::fromRow(['user_pref_consent_banner' => $unread]);
            self::assertTrue($read->bannerOn, var_export($unread, true));
        }
        self::assertFalse(BannerSettings::fromRow(['user_pref_consent_banner' => 0])->bannerOn);
        self::assertTrue(BannerSettings::defaults()->bannerOn);
        self::assertFalse(
            BannerSettings::unreadable()->bannerOn,
            'a page that may have its own tool gets no second banner'
        );
        self::assertTrue(BannerSettings::unreadable()->readsTools);
    }

    public function testAStoredLinkThatWouldBeRefusedIsNotShown(): void
    {
        self::assertSame('', BannerSettings::fromRow(['user_consent_policy_url' => 'javascript:alert(1)'])->policyUrl);
        $padded = BannerSettings::fromRow(['user_consent_policy_url' => ' https://example.com/p ']);
        self::assertSame('https://example.com/p', $padded->policyUrl);
    }

    public function testTheNoticeHashChangesWithEveryPartAndCannotBeMovedBetweenParts(): void
    {
        $base = BannerSettings::fromRow([]);
        $hashes = [$base->noticeHash()];
        foreach (array_keys(BannerSettings::TEXT_COLUMNS) as $column) {
            $hashes[] = BannerSettings::fromRow([$column => 'x'])->noticeHash();
        }
        $hashes[] = BannerSettings::fromRow(['user_consent_policy_url' => 'https://example.com/'])->noticeHash();
        self::assertCount(count($hashes), array_unique($hashes));
        $a = BannerSettings::fromRow(['user_consent_accept' => 'ab', 'user_consent_reject' => 'c']);
        $b = BannerSettings::fromRow(['user_consent_accept' => 'a', 'user_consent_reject' => 'bc']);
        self::assertNotSame($a->noticeHash(), $b->noticeHash());
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $base->forScript()['notice']);
        self::assertSame($base->noticeHash(), $base->forScript()['notice']);
    }

    public function testWordingIsHeldToItsColumn(): void
    {
        self::assertSame('Hi', BannerSettings::acceptedText('user_consent_title', '  Hi '));
        self::assertSame('', BannerSettings::acceptedText('user_consent_title', ''));
        $eighty = str_repeat('é', 80);
        self::assertSame($eighty, BannerSettings::acceptedText('user_consent_title', $eighty), 'characters, not bytes');
        foreach ([str_repeat('a', 81), "a\x01b", "\xff"] as $bad) {
            try {
                BannerSettings::acceptedText('user_consent_title', $bad);
                self::fail('accepted ' . bin2hex($bad));
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame("Line one\nLine two", BannerSettings::acceptedText('user_consent_text', "Line one\nLine two"));
    }

    public function testThePolicyLinkIsAnHttpAddressOrNothing(): void
    {
        self::assertSame('', BannerSettings::acceptedPolicyUrl(' '));
        self::assertSame(
            'https://example.com/privacy',
            BannerSettings::acceptedPolicyUrl('https://example.com/privacy')
        );
        self::assertSame('HTTP://example.com', BannerSettings::acceptedPolicyUrl('HTTP://example.com'));
        $refused = [
            'javascript:alert(1)', '/privacy', 'https://', 'ftp://example.com', 'https://example.com/"x',
            'https://exa mple.com', 'https://example.com/' . str_repeat('a', 250), 'data:text/html,hi',
        ];
        foreach ($refused as $bad) {
            try {
                BannerSettings::acceptedPolicyUrl($bad);
                self::fail('accepted ' . $bad);
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAChoiceIsReadStrictly(): void
    {
        $ok = ConsentIntake::parse([
            'proof' => 'p',
            'choice' => 'granted',
            'source' => 'banner',
            'notice' => str_repeat('a', 64),
            'p202lpid' => 'x',
            'cust' => '',
        ]);
        self::assertIsArray($ok);
        self::assertSame(['p202lpid' => 'x'], $ok['signals'], 'an empty field is not sent');
        self::assertSame(str_repeat('a', 64), $ok['notice']);
        $banner = ['proof' => 'p', 'choice' => 'granted', 'source' => 'banner'];
        $refused = [
            'unknown field' => ['proof' => 'p', 'choice' => 'granted', 'source' => 'page', 'extra' => '1'],
            'list' => ['proof' => 'p', 'choice' => ['granted'], 'source' => 'page'],
            'no proof' => ['choice' => 'granted', 'source' => 'page'],
            'bad choice' => ['proof' => 'p', 'choice' => 'yes', 'source' => 'page'],
            'no choice' => ['proof' => 'p', 'source' => 'page'],
            'bad source' => ['proof' => 'p', 'choice' => 'granted', 'source' => 'cmp'],
            'bad notice' => $banner + ['notice' => 'A' . str_repeat('a', 63)],
            'notice with newline' => $banner + ['notice' => str_repeat('a', 64) . "\n"],
        ];
        foreach ($refused as $name => $fields) {
            self::assertIsString(ConsentIntake::parse($fields), $name);
        }
    }

    public function testTheConsentProofNamesItsClickForConsentOnly(): void
    {
        $key = str_repeat('k', 32);
        $keyOf = static fn (): string => $key;
        self::assertSame(
            '',
            ConsentProof::script(22, 4, 8, 1_700_000_000, $keyOf),
            'a click this request did not allocate'
        );
        RecordedClicks::note(22);
        $script = ConsentProof::script(22, 4, 8, 1_700_000_000, $keyOf);
        self::assertSame(1, preg_match('/window\.p202ConsentProof\(("[^"]+")\)/', $script, $m), $script);
        $proof = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
        $claims = PurLinkProof::verify($proof, PurLinkProof::CONSENT, 1_700_000_001, $key);
        self::assertSame([22, 4, 8], [$claims['click_id'], $claims['landing_page_id'], $claims['user_id']]);
        self::assertNull(
            PurLinkProof::verify($proof, PurLinkProof::EXIT, 1_700_000_001, $key),
            'not a click-out proof'
        );
        $expired = 1_700_000_000 + ConsentProof::LIFETIME + 1;
        self::assertNull(PurLinkProof::verify($proof, PurLinkProof::CONSENT, $expired, $key));
        self::assertSame(
            '',
            ConsentProof::script(22, 4, 8, 1_700_000_000, static fn (): ?string => null),
            'no key, no proof'
        );
    }
}
