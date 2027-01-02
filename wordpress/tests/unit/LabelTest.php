<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Report\Csv;

final class LabelTest extends TestCase
{
    public function testEveryFileASpreadsheetSavesIsRead(): void
    {
        $want = array(array('google', 'campaign', '20987654321', 'Spring, and "more"'), array('meta', 'ad', '120210000000000311', 'Mug – video'));
        $text = "platform,level,id,name\r\ngoogle,campaign,20987654321,\"Spring, and \"\"more\"\"\"\r\nMeta,Ad,'120210000000000311,Mug – video\r\n,,,\r\n";
        $files = array(
            'plain' => $text,
            'with a byte order mark' => "\xEF\xBB\xBF" . $text,
            'with semicolons' => "platform;level;id;name\ngoogle;campaign;20987654321;\"Spring, and \"\"more\"\"\"\nmeta;ad;120210000000000311;Mug – video\n",
            'with tabs' => "name\tid\tlevel\tplatform\n\"Spring, and \"\"more\"\"\"\t20987654321\tcampaign\tgoogle\nMug – video\t120210000000000311\tad\tmeta\n",
            'UTF-16' => "\xFF\xFE" . mb_convert_encoding(str_replace(',', "\t", "platform,level,id,name\n") . "google\tcampaign\t20987654321\t\"Spring, and \"\"more\"\"\"\nmeta\tad\t120210000000000311\tMug – video\n", 'UTF-16LE', 'UTF-8'),
        );
        foreach ($files as $kind => $file) {
            $read = Labels::readText($file);
            $this->assertSame(array(), $read['errors'], $kind);
            $this->assertSame($want, $read['rows'], $kind);
        }
    }

    public function testAFullDiskIsNotAnEndOfTheFile(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('this system has no /dev/full');
        }
        $write = new ReflectionMethod(Csv::class, 'write');
        $write->setAccessible(true);
        $this->expectExceptionMessage('the disk may be full');
        $write->invoke(null, fopen('/dev/full', 'w'), Csv::line(array('a', 'b')));
    }

    /** The list is downloaded, its names filled in, and brought back: what the file marked as text is not part of a name. */
    public function testOurOwnFileComesBackWithEveryNameAsItWas(): void
    {
        $rows = array(
            array('meta', 'ad', '120210000000000311', "'90s sale"),
            array('meta', 'ad', '120210000000000312', 'sale;=40+2;'),
            array('google', 'campaign', '007', '-20% off'),
            array('google', 'campaign', 'Spring', "'=quoted"),
            array('google', 'campaign', '5', '120210000000000399'),
        );
        $text = Csv::line(array('platform', 'level', 'id', 'name'));
        foreach ($rows as $row) {
            $text .= Csv::line($row);
        }
        $this->assertStringContainsString("'120210000000000311", $text);
        $this->assertSame(array('rows' => $rows, 'blank' => 0, 'errors' => array()), Labels::readText($text));
        $this->assertSame('123', Labels::readText("platform,level,id,name\ngoogle,campaign,'123,One\n")['rows'][0][2], 'a mark typed by hand');
    }

    public function testALineWithoutANameIsLeftAlone(): void
    {
        $read = Labels::readText("platform,level,id,name\ngoogle,campaign,1,\ngoogle,campaign,2,Two\n");
        $this->assertSame(1, $read['blank']);
        $this->assertSame(array(array('google', 'campaign', '2', 'Two')), $read['rows']);
    }

    /** @dataProvider wrongFiles */
    public function testAWrongFileIsRefusedNamingTheLine(string $text, string $says): void
    {
        $read = Labels::readText($text);
        $this->assertNotSame(array(), $read['errors']);
        $this->assertStringContainsString($says, implode("\n", $read['errors']));
    }

    public static function wrongFiles(): array
    {
        $head = "platform,level,id,name\n";
        return array(
            'empty' => array('', 'empty'),
            'not UTF-8' => array($head . "google,campaign,1,Fr\xFChling\n", 'UTF-8'),
            'no id column' => array("platform,level,name\ngoogle,campaign,x\n", 'Missing: id'),
            'an id a spreadsheet rounded' => array($head . "google,campaign,1,One\nmeta,ad,1.2021E+17,Mug\n", 'Line 3'),
            'no such platform' => array($head . "gogle,campaign,1,One\n", 'Line 2'),
            'no such level' => array($head . "google,keyword,1,One\n", 'Line 2'),
            'no id' => array($head . "google,campaign,,One\n", 'Line 2'),
            'a name that is too long' => array($head . 'google,campaign,1,' . str_repeat('x', 191) . "\n", 'Line 2'),
        );
    }
}
