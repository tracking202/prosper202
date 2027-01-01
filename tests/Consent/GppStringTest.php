<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;
use Prosper202\Consent\Signals\GppString;
use Prosper202\Consent\Signals\SignalAnswer;

/**
 * GppString against strings written by IAB Tech Lab's encoder
 * (@iabgpp/cmpapi 3.2.0) and the examples of the published specifications.
 */
final class GppStringTest extends TestCase
{
    /** section => [not opted out, opted out of sale, opted out of sharing or targeted ads, GPC set (null: it has none)] */
    private const US = [
        'usnat' => ['DBABLA~CAAiAAAAAABA.QA', 'DBABLA~CAASAAAAAABA.QA', 'DBABLA~CAAhAAAAAABA.QA', 'DBABLA~CAAiAAAAAABA.YA'],
        'usca' => ['DBABBg~BAoAAABA.QA', 'DBABBg~BAYAAABA.QA', 'DBABBg~BAkAAABA.QA', 'DBABBg~BAoAAABA.YA'],
        'usva' => ['DBABRg~BAoAABA', 'DBABRg~BAYAABA', 'DBABRg~BAkAABA', null],
        'usco' => ['DBABJg~BAoAAEA.QA', 'DBABJg~BAYAAEA.QA', 'DBABJg~BAkAAEA.QA', 'DBABJg~BAoAAEA.YA'],
        'usut' => ['DBABFg~BAKAAAQA', 'DBABFg~BAGAAAQA', 'DBABFg~BAJAAAQA', null],
        'usct' => ['DBABVg~BAoAAAEA.QA', 'DBABVg~BAYAAAEA.QA', 'DBABVg~BAkAAAEA.QA', 'DBABVg~BAoAAAEA.YA'],
        'usfl' => ['DBABAw~BAoAAABA', 'DBABAw~BAYAAABA', 'DBABAw~BAkAAABA', null],
        'usmt' => ['DBABQw~BAoAAABA.QA', 'DBABQw~BAYAAABA.QA', 'DBABQw~BAkAAABA.QA', 'DBABQw~BAoAAABA.YA'],
        'usor' => ['DBABIw~BAoAAAABAA.QA', 'DBABIw~BAYAAAABAA.QA', 'DBABIw~BAkAAAABAA.QA', 'DBABIw~BAoAAAABAA.YA'],
        'ustx' => ['DBABEw~BAoAAAQA.QA', 'DBABEw~BAYAAAQA.QA', 'DBABEw~BAkAAAQA.QA', 'DBABEw~BAoAAAQA.YA'],
        'usde' => ['DBABUw~BAoAAAABAA.QA', 'DBABUw~BAYAAAABAA.QA', 'DBABUw~BAkAAAABAA.QA', 'DBABUw~BAoAAAABAA.YA'],
        'usia' => ['DBABCw~BAKAAAQA.QA', 'DBABCw~BAGAAAQA.QA', 'DBABCw~BAJAAAQA.QA', 'DBABCw~BAKAAAQA.YA'],
        'usne' => ['DBABSw~BAoAAAQA.QA', 'DBABSw~BAYAAAQA.QA', 'DBABSw~BAkAAAQA.QA', 'DBABSw~BAoAAAQA.YA'],
        'usnh' => ['DBABKw~BAoAAABA.QA', 'DBABKw~BAYAAABA.QA', 'DBABKw~BAkAAABA.QA', 'DBABKw~BAoAAABA.YA'],
        'usnj' => ['DBABAYA~BAoAAAAAQA.QA', 'DBABAYA~BAYAAAAAQA.QA', 'DBABAYA~BAkAAAAAQA.QA', 'DBABAYA~BAoAAAAAQA.YA'],
        'ustn' => ['DBABQYA~BAoAAAQA.QA', 'DBABQYA~BAYAAAQA.QA', 'DBABQYA~BAkAAAQA.QA', 'DBABQYA~BAoAAAQA.YA'],
        'usmn' => ['DBABIYA~BAoAAAQA.QA', 'DBABIYA~BAYAAAQA.QA', 'DBABIYA~BAkAAAQA.QA', 'DBABIYA~BAoAAAQA.YA'],
        'usmd' => ['DBABEYA~BQCg.QA', 'DBABEYA~BQBg.QA', 'DBABEYA~BQCQ.QA', 'DBABEYA~BQCg.YA'],
        'usin' => ['DBABUYA~BQCg.AAA', 'DBABUYA~BQBg.AAA', 'DBABUYA~BQCQ.AAA', null],
        'usky' => ['DBABCYA~BQCg.AAA', 'DBABCYA~BQBg.AAA', 'DBABCYA~BQCQ.AAA', null],
        'usri' => ['DBABSYA~BQCg.AAA', 'DBABSYA~BQBg.AAA', 'DBABSYA~BQCQ.AAA', null],
    ];

    /** @return iterable<string, array{string, ?SignalAnswer}> */
    public static function usSections(): iterable
    {
        foreach (self::US as $section => [$none, $sale, $other, $gpc]) {
            yield "$section, not opted out" => [$none, SignalAnswer::Yes];
            yield "$section, opted out of sale" => [$sale, SignalAnswer::No];
            yield "$section, opted out of sharing or targeted ads" => [$other, SignalAnswer::No];
            if ($gpc !== null) {
                yield "$section, GPC" => [$gpc, SignalAnswer::No];
            }
        }
    }

    /** @dataProvider usSections */
    public function testAUsSectionSaysWhetherTheVisitorOptedOut(string $string, ?SignalAnswer $us): void
    {
        self::assertSame(['tcf' => null, 'us' => $us], GppString::answers($string, null));
    }

    public function testEveryDefinedUsSectionIsCovered(): void
    {
        self::assertCount(21, self::US, 'usnat and the 20 states with a section (ids 7 to 27)');
    }

    /** @return array<string, array{string, ?string, ?SignalAnswer, ?SignalAnswer}> */
    public static function severalSections(): array
    {
        // Sections 2, 6, 7, 8 and 16: TCF yes, 1-N-, usnat opted out of sale, usca and ustx not.
        $mixed = 'DBADPbBg~CQvrpYAQvrpYAAfAAAENAAFgAIIAAAAAAAAAAAAAAAAA.IAAA.YAAAAAAAAAAA~1-N-~CAAQAAAAAABA.QA'
            . '~BAoAAABA.QA~BAoAAAQA.QA';

        return [
            'every section counts without __gpp_sid' => [$mixed, null, SignalAnswer::Yes, SignalAnswer::No],
            'only the sections in force' => [$mixed, '2', SignalAnswer::Yes, null],
            'a state in force, national not' => [$mixed, '8,16', null, SignalAnswer::Yes],
            'as some tools join them' => [$mixed, '7_8', null, SignalAnswer::No],
            'a list that does not read leaves every section counting' => [$mixed, 'x', SignalAnswer::Yes, SignalAnswer::No],
            'the specification\'s TCF and US Privacy example' =>
                ['DBACNY~CPXxRfAPXxRfAAfKABENB-CgAAAAAAAAAAYgAAAAAAAA~1YNN', '6', null, SignalAnswer::Yes],
            'its padded form' =>
                ['DBACNYA~CPXxRfAPXxRfAAfKABENB-CgAAAAAAAAAAYgAAAAAAAA~1YYN', '6', null, SignalAnswer::No],
        ];
    }

    /** @dataProvider severalSections */
    public function testSectionsAreReadAsTheyAreInForce(string $string, ?string $sid, ?SignalAnswer $tcf, ?SignalAnswer $us): void
    {
        self::assertSame(['tcf' => $tcf, 'us' => $us], GppString::answers($string, $sid));
    }

    /** @return array<string, array{int, SignalAnswer}> */
    public static function nationalVersion3(): array
    {
        return ['does not apply' => [0, SignalAnswer::Yes], 'opted out' => [1, SignalAnswer::No],
            'did not opt out' => [2, SignalAnswer::Yes], 'undefined' => [3, SignalAnswer::Unreadable]];
    }

    /** @dataProvider nationalVersion3 */
    public function testNationalVersion3(int $optOut, SignalAnswer $expected): void
    {
        // Header: section id 7, version 3, subsections [1]. Core: MspaVersion, MspaNotice, MspaOptOut, MspaId. GPC.
        $string = static fn (int $gpc): string => 'DBABLA~'
            . self::encode('000111' . '000011' . '000000000001' . '0' . '11')
            . '.' . self::encode('000101' . '01' . sprintf('%02b', $optOut) . '00000000101010')
            . '.' . self::encode('01' . $gpc);
        self::assertSame($expected, GppString::answers($string(0), null)['us']);
        if ($expected === SignalAnswer::Yes) {
            self::assertSame(SignalAnswer::No, GppString::answers($string(1), null)['us'], 'GPC opts out');
        }
    }

    public function testTheSpecificationsRangeExampleReads(): void
    {
        // Sections 3, 5, 6, 7 and 8, as "Range (Fibonacci)" writes them.
        $header = self::encode('000011' . '000001' . '000000000010' . '0' . '0011' . '1' . '011' . '0011');
        self::assertSame(
            ['tcf' => null, 'us' => SignalAnswer::No],
            GppString::answers("$header~x~y~1YYN~CAAiAAAAAABA.QA~BAoAAABA.QA", null)
        );
    }

    /** @return array<string, array{string}> */
    public static function unreadable(): array
    {
        return [
            'not base64url' => ['DBABLA!~CAAiAAAAAABA.QA'],
            'no section for an id' => ['DBABLA'],
            'a section no id names' => ['DBABLA~CAAiAAAAAABA.QA~1YNN'],
            'another header type' => ['EBABLA~CAAiAAAAAABA.QA'],
            'another header version' => ['DCABLA~CAAiAAAAAABA.QA'],
            'a header cut short' => ['DBA~CAAiAAAAAABA.QA'],
            'a section version not known' => ['DBABLA~EAAiAAAAAABA.QA'],
            'a section cut short' => ['DBABLA~CAA'],
            'an opt-out field out of range' => ['DBABLA~CAAzAAAAAABA.QA'],
        ];
    }

    /** @dataProvider unreadable */
    public function testAStringThatDoesNotReadIsNoAnswerInFavour(string $string): void
    {
        self::assertSame(SignalAnswer::Unreadable, GppString::answers($string, null)['us']);
    }

    private static function encode(string $bits): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $out = '';
        foreach (str_split($bits, 6) as $six) {
            $out .= $alphabet[bindec(str_pad($six, 6, '0'))];
        }

        return $out;
    }
}
