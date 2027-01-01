<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Capture\ClickParams;

final class CaptureClickParamsTest extends TestCase
{
    const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';
    const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
    const IPAD = 'Mozilla/5.0 (iPad; CPU OS 12_0 like Mac OS X) AppleWebKit/605.1.15 Version/12.0 Mobile/15E148 Safari/604.1';

    private static function read(string $query, string $referrer = '', string $path = '/a/', string $agent = self::CHROME): ?array
    {
        return ClickParams::read(ClickParams::parse($query), $referrer, $path, $agent);
    }

    public function links(): array
    {
        // query, is_ad, platform, channel, other columns
        return array(
            'google' => array('gclid=Cj0KC_-Ab9&utm_source=google&utm_medium=cpc', 2, 'google', 'paid_search', array('click_id_type' => 'gclid', 'click_id' => 'Cj0KC_-Ab9')),
            'google keeps the case of values, not of names' => array('GcLiD=AbCdEf', 2, 'google', 'paid_search', array('click_id' => 'AbCdEf')),
            'gclid before gbraid' => array('gbraid=0AAA&gclid=XyZ', 2, 'google', 'paid_search', array('click_id_type' => 'gclid', 'click_id' => 'XyZ')),
            'wbraid' => array('wbraid=CkQ', 2, 'google', 'paid_search', array('click_id_type' => 'wbraid')),
            'an ad id beats a free listing id' => array('srsltid=AfmB&gclid=Q', 2, 'google', 'paid_search', array('click_id_type' => 'gclid')),
            'gclid stripped by the browser' => array('gad_source=1&gad_campaignid=21034567890', 2, 'google', 'paid_search', array('click_id_type' => '', 'campaign_id' => '21034567890')),
            'dclid' => array('dclid=CJ', 2, 'google', 'display', array('click_id_type' => 'dclid')),
            'google display network' => array('gclid=x&network=d&device=t', 2, 'google', 'display', array('device' => 'tablet')),
            'microsoft' => array('msclkid=abc123&utm_source=bing', 2, 'microsoft', 'paid_search', array('click_id_type' => 'msclkid')),
            'tiktok' => array('ttclid=E.C.P.x', 2, 'tiktok', 'paid_social', array('click_id' => 'E.C.P.x')),
            'x by its tags' => array('utm_source=x&utm_medium=paid', 2, 'x', 'paid_social', array()),
            'x' => array('twclid=2-abc', 2, 'x', 'paid_social', array()),
            'linkedin' => array('li_fat_id=6c0a7c3e-1', 2, 'linkedin', 'paid_social', array()),
            'snapchat' => array('ScCid=ab-12', 2, 'snapchat', 'paid_social', array('click_id_type' => 'sccid', 'click_id' => 'ab-12')),
            'reddit' => array('rdt_cid=55', 2, 'reddit', 'paid_social', array()),
            'chatgpt ads' => array('oppref=gAAAA', 2, 'other', 'paid_other', array('click_id_type' => 'other', 'source' => 'chatgpt')),
            'taboola' => array('tblci=GiA', 2, 'other', 'paid_other', array('click_id_type' => 'other', 'source' => 'taboola')),
            'fbclid alone may be a post' => array('fbclid=IwAR0', 1, 'meta', 'social', array('click_id_type' => 'fbclid')),
            'fbclid with paid tags' => array('fbclid=IwAR0&utm_source=fb&utm_medium=paid_social&utm_id=120210000&utm_content=Blue+mug', 2, 'meta', 'paid_social', array('campaign_id' => '120210000', 'content' => 'Blue mug', 'source' => 'fb')),
            'fbclid with the ad named' => array('fbclid=IwAR0&ad_id=120213', 2, 'meta', 'paid_social', array('ad_id' => '120213')),
            'fbclid on a newsletter read in facebook' => array('fbclid=IwAR0&utm_medium=email', 0, '', 'email', array()),
            'fbclid on an organic post' => array('fbclid=IwAR0&utm_source=facebook&utm_medium=social', 1, 'meta', 'social', array()),
            'pinterest alone' => array('epik=dj0', 1, 'pinterest', 'social', array('click_id_type' => 'epik')),
            'pinterest paid' => array('epik=dj0&pp=0', 2, 'pinterest', 'paid_social', array()),
            'pinterest saved copy of an ad' => array('epik=dj0&pp=1', 0, 'pinterest', 'organic_social', array()),
            'paid tags only' => array('utm_source=partner.example&utm_medium=cpc', 2, 'other', 'paid_other', array('source' => 'partner.example')),
            'paid shopping tags' => array('utm_source=google&utm_medium=paidshopping', 2, 'google', 'paid_shopping', array()),
            'hsa tags' => array('hsa_cam=12345&hsa_grp=678&hsa_ad=90&hsa_net=adwords&hsa_src=g&hsa_kw=mug', 2, 'google', 'paid_search', array('campaign_id' => '12345', 'adgroup_id' => '678', 'ad_id' => '90', 'term' => 'mug')),
            'a campaign number alone is not proof' => array('campaignid=12345678901', 1, 'other', 'paid_other', array('campaign_id' => '12345678901')),
            'a long number as the campaign name' => array('gclid=x&utm_campaign=21034567890', 2, 'google', 'paid_search', array('campaign' => '21034567890', 'campaign_id' => '21034567890')),
            'a short number is a name' => array('gclid=x&utm_campaign=2026', 2, 'google', 'paid_search', array('campaign' => '2026', 'campaign_id' => '')),
            'free listing' => array('srsltid=AfmBOo', 0, 'google', 'organic_shopping', array('click_id' => '', 'source' => 'google')),
            'free listing with google\'s own tags' => array('srsltid=AfmBOo&utm_source=google&utm_medium=organic', 0, 'google', 'organic_shopping', array()),
            'newsletter' => array('utm_source=klaviyo&utm_medium=email&utm_campaign=May', 0, '', 'email', array('campaign' => 'May')),
            'newsletter named only by source' => array('utm_source=newsletter', 0, '', 'email', array()),
            'affiliate' => array('irclickid=Q1', 0, '', 'affiliate', array('click_id_type' => 'other', 'source' => 'impact')),
            'affiliate paid per sale is not an ad' => array('awc=1_2&utm_medium=cpa', 0, '', 'affiliate', array()),
            'chatgpt answer' => array('utm_source=chatgpt.com', 0, '', 'other', array()),
            'organic social' => array('utm_source=instagram&utm_medium=social', 0, 'meta', 'organic_social', array()),
            'a seminar is not sem' => array('utm_source=x.example&utm_medium=seminar', 0, '', 'other', array()),
        );
    }

    /** @dataProvider links */
    public function testLinks(string $query, int $isAd, string $platform, string $channel, array $more): void
    {
        $touch = self::read($query);
        self::assertIsArray($touch, $query);
        self::assertSame(array($isAd, $platform, $channel), array($touch['is_ad'], $touch['platform'], $touch['channel']), $query);
        $found = array_intersect_key($touch, $more);
        ksort($more);
        ksort($found);
        self::assertSame($more, $found);
        self::assertContains($touch['channel'], ClickParams::CHANNELS);
    }

    /** The same links are given to the script in e2e/capture-consent.js. */
    public function shared(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/capture-links.json'), true);
        return array_combine(array_column($rows, 0), $rows);
    }

    /** @dataProvider shared */
    public function testSharedLinks(string $query, ?array $expected): void
    {
        $touch = self::read($query);
        self::assertSame($expected, $touch === null ? null : array_intersect_key(array_merge($expected ?? $touch, $touch), $expected ?? $touch));
    }

    public function testALongBrokenIdIsRefusedQuickly(): void
    {
        $from = microtime(true);
        for ($i = 0; $i < 200; $i++) {
            self::assertNull(self::read('gclid=' . str_repeat('a', 999) . '%3C'));
        }
        self::assertLessThan(0.5, microtime(true) - $from);
    }

    public function testAHostWithALineBreakIsNone(): void
    {
        self::assertSame('', ClickParams::host("shop.example\n.evil"));
        self::assertSame('shop.example', ClickParams::host("shop.example\n"));
    }

    public function nothing(): array
    {
        return array(
            'empty' => array(''),
            'a shop\'s own filters' => array('keyword=mug&device=phone&network=5g&placement=top&campaign_id=7'),
            'a list, not a value' => array('gclid[]=abc&utm_source[x]=y'),
            'empty values' => array('gclid=&utm_source=%20'),
            'macros nobody filled in' => array('gclid={gclid}&utm_campaign={{campaign.name}}&ttclid=__CLICKID__&utm_source=undefined'),
            'words where an id belongs' => array('creative=summer&ad_id=blue&utm_id=spring'),
            'a click id no platform sends' => array('gclid=%3Cscript%3Ealert(1)%3C/script%3E'),
            'a click id with a line break' => array('gclid=abc%0D%0ASet-Cookie:x'),
            'a click id too long to be one' => array('gclid=' . str_repeat('a', 1001)),
            'a click id of broken bytes' => array('fbclid=%FF%FE'),
        );
    }

    /** @dataProvider nothing */
    public function testNothingToRecord(string $query): void
    {
        self::assertNull(self::read($query));
    }

    public function testLongValues(): void
    {
        $id = str_repeat('Ab', 500);
        self::assertSame($id, self::read('gclid=' . $id)['click_id']);
        self::assertSame('', self::read('gclid=x&utm_campaign=' . str_repeat('a', 2001))['campaign'], 'refused, not cut');
    }

    public function testListsGivenByPhpAreRefused(): void
    {
        self::assertNull(ClickParams::read(array('gclid' => array('a'), 'utm_source' => array('b' => array('c'))), '', '/', ''));
        self::assertSame('a', ClickParams::read(array('GCLID' => 'a', 5 => 'x'), '', '/', '')['click_id']);
    }

    public function testTextIsAlwaysOneLineOfValidUtf8(): void
    {
        $touch = self::read('gclid=x&utm_campaign=caf%E9%20noir&utm_content=a%00b%0Ac&utm_term=%F0%9F%8D%B5&utm_source=%C3%A9t%C3%A9', '', '/caf%C3%A9%FF/?x=1');
        self::assertSame('café noir', $touch['campaign']);
        self::assertSame('a b c', $touch['content']);
        self::assertSame('🍵', $touch['term']);
        self::assertSame('été', $touch['source']);
        foreach ($touch as $value) {
            self::assertSame(1, preg_match('//u', (string) $value));
        }
        self::assertStringNotContainsString('?', $touch['landing_path']);
    }

    public function testPlaceAndDevice(): void
    {
        $touch = self::read('gclid=x', 'https://user:pass@www.Google.com:443/search?q=secret', '/product/tea%20tin/?gclid=x#top', self::IPHONE);
        self::assertSame('www.google.com', $touch['referrer_host']);
        self::assertSame('/product/tea tin/', $touch['landing_path']);
        self::assertSame('mobile', $touch['device']);
        self::assertSame('tablet', self::read('gclid=x', '', '/', self::IPAD)['device']);
        self::assertSame('desktop', self::read('gclid=x', 'javascript:alert(1)')['device']);
        self::assertSame('', self::read('gclid=x', 'javascript:alert(1)//x')['referrer_host']);
        self::assertSame('', self::read('gclid=x', '', 'https://evil.example/')['landing_path']);
    }

    public function testEveryNameIsReadSomewhere(): void
    {
        self::assertSame(array(), array_diff(ClickParams::triggers(), ClickParams::names()));
        foreach (ClickParams::names() as $name) {
            self::assertSame(strtolower($name), $name);
        }
        foreach (ClickParams::triggers() as $name) {
            self::assertNotNull(self::read($name . '=1234567'), $name);
        }
    }

    public function testEveryPlatformAndTypeIsOneTheExamKnows(): void
    {
        $platforms = array('', 'google', 'microsoft', 'meta', 'tiktok', 'pinterest', 'x', 'linkedin', 'snapchat', 'reddit', 'other');
        $types = array('gclid', 'wbraid', 'gbraid', 'dclid', 'msclkid', 'fbclid', 'ttclid', 'epik', 'twclid', 'li_fat_id', 'sccid', 'rdt_cid', 'other');
        foreach (ClickParams::CLICK_IDS as $name => $known) {
            self::assertContains($known[0], $platforms, $name);
            self::assertContains($known[1], $types, $name);
        }
    }

    public function testAHugeAddressIsReadQuickly(): void
    {
        $start = microtime(true);
        self::read(str_repeat('utm_source=a%F0&', 20000) . 'gclid=late');
        self::assertLessThan(0.5, microtime(true) - $start);
    }

    /** What the store reads of its own report and of a sealed click must be what it read of the address. */
    public function testTheKnownNamesKeepTheirOrderAndOneValueEach(): void
    {
        self::assertSame(array('utm_source' => 'x', 'msclkid' => 'm', 'gclid' => 'new'), ClickParams::parse('gclid=old&utm_source=x&msclkid=m&gclid=new'));
        $long = 'gclid=whole&utm_term=' . str_repeat('a', 1500) . '&color=' . str_repeat('b', ClickParams::QUERY_MAX - 1550) . '&gclid=' . str_repeat('c', 500);
        self::assertSame('whole', ClickParams::parse($long)['gclid'], 'half an id is another id');
        self::assertSame('whole', ClickParams::parse(substr($long, 0, 100))['gclid']);
    }
}
