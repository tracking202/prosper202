<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Report\Csv;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

final class LabelTest extends TestCase
{
    /** @var string */
    private $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'p202');
        $this->clean();
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        $this->clean();
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE external_id LIKE '999000%%'", Schema::table('labels')));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE campaign_id LIKE '999000%%'", Schema::table('touches')));
    }

    public function testAFileWithOneWrongLineSavesNothing(): void
    {
        file_put_contents($this->file, "platform,level,id,name\ngoogle,campaign,9990001,One\ngoogle,nonsense,9990002,Two\n");
        $done = Labels::import($this->file);
        $this->assertSame(0, $done['saved']);
        $this->assertStringContainsString('Line 3', $done['errors'][0]);
        $this->assertSame('', Labels::name('google', 'campaign', '9990001'));
    }

    public function testTheFileGoesOutAndComesBackTheSame(): void
    {
        Touches::store(bin2hex(random_bytes(16)), array('is_ad' => 2, 'platform' => 'meta', 'campaign_id' => '99900012345678901', 'campaign' => 'In the link', 'source' => 'fb'), time());
        Touches::store(bin2hex(random_bytes(16)), array('is_ad' => 2, 'platform' => 'google', 'campaign_id' => '9990003', 'campaign' => '9990003', 'source' => 'google'), time());
        Labels::save('google', 'campaign', '9990003', '=HYPERLINK("http://x.example")');
        $text = '';
        foreach (Labels::lines() as $line) {
            $text .= Csv::line($line);
        }
        $this->assertStringContainsString("meta,campaign,'99900012345678901,In the link", $text, 'a long number is marked as text, or a spreadsheet rounds it');
        $this->assertStringNotContainsString(',=HYPERLINK', $text);
        $this->assertStringNotContainsString(',"=HYPERLINK', $text);
        file_put_contents($this->file, $text);
        $this->assertSame(array(), Labels::import($this->file)['errors']);
        $this->assertSame('=HYPERLINK("http://x.example")', Labels::name('google', 'campaign', '9990003'));
        $this->assertSame('In the link', Labels::name('meta', 'campaign', '99900012345678901'));
    }

    public function testTheFileHoldsEveryIdOfALargeStore(): void
    {
        global $wpdb;
        for ($i = 0; $i < 5300; $i += 530) {
            $rows = array();
            for ($j = $i; $j < $i + 530; $j++) {
                $rows[] = $wpdb->prepare('(%s, %s, %s, 2, %s, %s, %s)', md5('many' . $j), md5('who' . $j), gmdate('Y-m-d H:i:s'), $j < 2650 ? 'google' : 'meta', '999000' . (100000 + $j), 'x');
            }
            $this->assertSame(530, $wpdb->query($wpdb->prepare('INSERT INTO %i (touch_key, visitor, touched_gmt, is_ad, platform, campaign_id, click_id) VALUES ', Schema::table('touches')) . implode(', ', $rows)));
        }
        // One beyond the first thousand, and the same id at another platform.
        Labels::save('meta', 'campaign', '999000105299', 'The last');
        Labels::save('google', 'campaign', '999000105299', 'Not this one');
        $found = array();
        foreach (Labels::lines() as $line) {
            if ($line[1] === 'campaign' && strpos($line[2], '9990001') === 0) {
                $found[$line[0]][$line[2]] = $line[3];
            }
        }
        $this->assertSame(array('google' => 2650, 'meta' => 2650), array_map('count', $found));
        $this->assertSame('The last', $found['meta']['999000105299']);
        $this->assertSame('', $found['meta']['999000105298']);
    }

    public function testAnAddOnNeverOverwritesANameTypedByHand(): void
    {
        Labels::save('google', 'campaign', '9990004', 'Mine');
        Labels::saveRead('google', 'campaign', array('9990004' => 'Theirs', '9990005' => 'New'), 'google');
        $this->assertSame('Mine', Labels::name('google', 'campaign', '9990004'));
        $this->assertSame('New', Labels::name('google', 'campaign', '9990005'));
        Labels::saveRead('google', 'campaign', array('9990005' => 'Newer'), 'google');
        $this->assertSame('Newer', Labels::name('google', 'campaign', '9990005'));
    }

    public function testWhatIsNoNameOrIdIsRefusedInWords(): void
    {
        foreach (array(array('nowhere', 'campaign', '1', 'x'), array('google', 'keyword', '1', 'x'), array('google', 'campaign', '', 'x'), array('google', 'campaign', '9990006', str_repeat('é', 191))) as $one) {
            $this->assertNotSame('', Labels::save($one[0], $one[1], $one[2], $one[3]));
        }
        $this->assertSame('', Labels::save('google', 'campaign', '9990006', str_repeat('é', 190)));
        $this->assertSame(str_repeat('é', 190), Labels::name('google', 'campaign', '9990006'));
    }
}
