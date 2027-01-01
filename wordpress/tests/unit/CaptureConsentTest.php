<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Capture\Consent;

final class CaptureConsentTest extends TestCase
{
    /** The same samples run through the script's own copy of these patterns in tests/e2e/capture-consent.js. */
    public function samples(): array
    {
        $samples = json_decode(file_get_contents(__DIR__ . '/capture-cookies.json'), true);
        self::assertIsArray($samples);
        return array_map(static function ($sample) {
            return $sample;
        }, $samples);
    }

    /** @dataProvider samples */
    public function testAnswersInCookies(string $banner, string $cookies, string $expected): void
    {
        self::assertSame($expected, Consent::readCookies($cookies, array(Consent::COOKIES[$banner])), $banner . ': ' . $cookies);
        self::assertSame($expected, Consent::readCookies($cookies, array_values(Consent::COOKIES)), 'with every banner\'s patterns: ' . $cookies);
    }

    public function testEveryBannerHasAYesAndANo(): void
    {
        $seen = array();
        foreach ($this->samples() as $sample) {
            $seen[$sample[0]][$sample[2]] = true;
        }
        foreach (array_keys(Consent::COOKIES) as $banner) {
            self::assertArrayHasKey('no', $seen[$banner] ?? array(), $banner);
            if ($banner !== 'Cookie Consent') {
                self::assertArrayHasKey('yes', $seen[$banner], $banner);
            }
        }
    }

    public function testNothingIsNotAnAnswer(): void
    {
        self::assertSame('', Consent::readCookies('; PHPSESSID=x; wp_consent=1;', array_values(Consent::COOKIES)));
    }

    public function testARefusalOutweighsAnotherBannersYes(): void
    {
        self::assertSame('no', Consent::readCookies('; cookie_notice_accepted=true; cookieconsent_status=deny;', array_values(Consent::COOKIES)));
    }
}
