<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Prosper202\User\SignInAds;

/** What the wallpaper service's answer may put on the pages before a login. */
final class SignInAdsTest extends TestCase
{
    private const GOOD = ['img' => 'https://sponsors.tracking202.com/i/7-0123456789abcdef.png',
        'url' => 'https://sponsors.tracking202.com/c/7', 'alt' => 'Host with us'];

    public function testAGoodBannerIsReadAsSent(): void
    {
        self::assertSame(self::GOOD, SignInAds::banner(['wallpaperImg' => 'x', 'banner' => self::GOOD]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function notBanners(): iterable
    {
        yield 'none, as an older service answers' => [null];
        yield 'text' => ['<script>'];
        yield 'empty' => [[]];
        yield 'no description' => [['alt' => null] + self::GOOD];
        yield 'a description that is a list' => [['alt' => ['x']] + self::GOOD];
        yield 'a description that is not UTF-8' => [['alt' => "\xff"] + self::GOOD];
        foreach (self::badAddresses() as $why => $address) {
            yield "image: $why" => [['img' => $address] + self::GOOD];
            yield "link: $why" => [['url' => $address] + self::GOOD];
        }
    }

    /** @return iterable<string, mixed> */
    private static function badAddresses(): iterable
    {
        yield 'http' => 'http://sponsors.tracking202.com/c/7';
        yield 'script' => 'javascript:alert(1)';
        yield 'data' => 'data:image/svg+xml,<svg/>';
        yield 'no scheme' => '//sponsors.tracking202.com/c/7';
        yield 'another host' => 'https://evil.example/c/7';
        yield 'a host that only ends alike' => 'https://eviltracking202.com/c/7';
        yield 'a new name that only ends alike' => 'https://evilprosper202.com/c/7';
        yield 'a new name that only starts alike' => 'https://prosper202.com.evil.example/c/7';
        yield 'a host that only starts alike' => 'https://tracking202.com.evil.example/c/7';
        yield 'a user name' => 'https://sponsors.tracking202.com@evil.example/c/7';
        yield 'a backslash host' => 'https://evil.example\\.tracking202.com/c/7';
        yield 'a port' => 'https://sponsors.tracking202.com:8443/c/7';
        yield 'a quote' => 'https://sponsors.tracking202.com/c/7"onclick="x';
        yield 'an apostrophe' => "https://sponsors.tracking202.com/c/7'x";
        yield 'a bracket' => 'https://sponsors.tracking202.com/c/7)x';
        yield 'a tag' => 'https://sponsors.tracking202.com/<script>';
        yield 'a line break after' => "https://sponsors.tracking202.com/c/7\n";
        yield 'a wallpaper host' => 'https://tracking202-static.s3.amazonaws.com/wallpaper202.jpg';
        yield 'a list' => ['https://sponsors.tracking202.com/c/7'];
        yield 'null' => null;
    }

    /** @dataProvider notBanners */
    public function testAnythingElseIsNoBanner(mixed $banner): void
    {
        self::assertNull(SignInAds::banner(['banner' => $banner]));
    }

    public function testTheDescriptionIsOneShortLine(): void
    {
        $read = static fn (string $alt): ?string => SignInAds::banner(['banner' => ['alt' => $alt] + self::GOOD])['alt'] ?? null;
        self::assertSame('Two lines', $read(" Two\r\n\tlines\u{202E} "));
        self::assertSame('Ad', $read(" \n "));
        self::assertSame(125, mb_strlen((string) $read(str_repeat('é', 400)), 'UTF-8'));
    }

    /** Every answer a released service gives, and getWallpaper()'s own fallback, still shows. */
    public function testTheWallpapersThatExistAreShown(): void
    {
        foreach ([
            ['https://dp5k1x6z3k332.cloudfront.net/wallpaper202.jpg', 'http://prosper.tracking202.com/apps/?utm_source=p202pro'],
            ['https://tracking202-static.s3.amazonaws.com/wallpaper202.jpg', 'https://prosper.tracking202.com/apps/?utm_source=p202profb'],
            ['https://tracking202-static.s3.amazonaws.com/wallpaper202.jpg', 'https://prosper202.com/apps/?utm_source=p202profb'],
            ['https://my.prosper202.com/i/1', 'https://my.prosper202.com/c/1'],
            ['https://sponsors.tracking202.com/i/1', 'https://sponsors.tracking202.com/c/1'],
        ] as [$img, $url]) {
            self::assertSame(['img' => $img, 'url' => $url], SignInAds::wallpaper(['wallpaperImg' => $img, 'wallpaperUrl' => $url]));
        }
    }

    public function testAWallpaperFromElsewhereIsNotShown(): void
    {
        $img = 'https://sponsors.tracking202.com/i/1';
        $url = 'https://sponsors.tracking202.com/c/1';
        foreach ([[], ['wallpaperImg' => $img], ['wallpaperImg' => 'http://sponsors.tracking202.com/i/1', 'wallpaperUrl' => $url],
            ['wallpaperImg' => 'https://evil.example/x.jpg', 'wallpaperUrl' => $url], ['wallpaperImg' => $img, 'wallpaperUrl' => 'https://evil.example/'],
            ['wallpaperImg' => [$img], 'wallpaperUrl' => $url], ['wallpaperImg' => $img . "');x:url('", 'wallpaperUrl' => $url]] as $answer) {
            self::assertNull(SignInAds::wallpaper($answer), json_encode($answer, JSON_THROW_ON_ERROR));
        }
    }

    /** No server names Google's ad script again, in a page or in what the pages load. */
    public function testNoPageNamesGooglesAdScript(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['202-login.php', '202-config/functions-standalone-ui.php'] as $file) {
            self::assertDoesNotMatchRegularExpression('/googletag|gpt\.js|doubleclick/i', (string) file_get_contents("$root/$file"), $file);
        }
    }
}
