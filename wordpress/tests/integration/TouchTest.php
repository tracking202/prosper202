<?php

defined('ABSPATH') || exit;

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

/** When two sightings are one arrival, and what is counted against a browser that reports too many. */
final class TouchTest extends TestCase
{
    /** @var string[] */
    private $visitors = array();
    /** @var int */
    private $at;

    protected function setUp(): void
    {
        // The start of a half hour, so that a test crosses its edge only where it means to.
        $this->at = intdiv(time(), 1800) * 1800 - 5400;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->visitors as $visitor) {
            $wpdb->delete(Schema::table('touches'), array('visitor' => $visitor));
        }
    }

    private function visitor(): string
    {
        return $this->visitors[] = bin2hex(random_bytes(16));
    }

    private function link(string $campaign, string $adGroup = ''): array
    {
        return array('platform' => 'meta', 'source' => 'facebook', 'medium' => 'paid', 'campaign' => $campaign, 'adgroup_id' => $adGroup, 'is_ad' => 2);
    }

    private function click(string $id): array
    {
        return array('platform' => 'google', 'click_id' => $id, 'click_id_type' => 'gclid', 'is_ad' => 2);
    }

    public function testTheSameAdAfterAnotherIsANewArrival(): void
    {
        $visitor = $this->visitor();
        $a = Touches::store($visitor, $this->link('A'), $this->at);
        $b = Touches::store($visitor, $this->link('B'), $this->at + 5);
        $this->assertSame($a, Touches::store($visitor, $this->link('A'), $this->at + 1), 'the script saw A late');
        $this->assertSame($b, Touches::store($visitor, $this->link('B'), $this->at + 6));
        $again = Touches::store($visitor, $this->link('A'), $this->at + 60);
        $this->assertGreaterThan($b, $again);
        $this->assertSame($again, Touches::store($visitor, $this->link('A'), $this->at + 61));
        $this->assertCount(3, Touches::between(array($visitor), 0, time()));
    }

    public function testOneArrivalSeenOnBothSidesOfAHalfHourIsOne(): void
    {
        $visitor = $this->visitor();
        $seen = Touches::store($visitor, $this->link('A'), $this->at - 1);
        $this->assertSame($seen, Touches::store($visitor, $this->link('A'), $this->at + 1));
        $this->assertNotSame($seen, Touches::store($visitor, $this->link('A'), $this->at + 1801));
    }

    public function testAdGroupsOfOneCampaignAreTwoArrivals(): void
    {
        $visitor = $this->visitor();
        $this->assertNotSame(Touches::store($visitor, $this->link('A', '1'), $this->at), Touches::store($visitor, $this->link('A', '2'), $this->at + 1));
    }

    public function testAClickIdNamesOneClickWheneverItIsSeen(): void
    {
        $visitor = $this->visitor();
        $first = Touches::store($visitor, $this->click('x1'), $this->at);
        $this->assertSame($first, Touches::store($visitor, $this->click('x1'), $this->at + 4000));
        $link = Touches::store($visitor, $this->link('A'), $this->at + 10);
        $second = Touches::store($visitor, $this->click('x2'), $this->at + 20);
        $this->assertGreaterThan($second, Touches::store($visitor, $this->link('A'), $this->at + 30), 'a click id came between');
        $this->assertGreaterThan($first, $link);
    }

    public function testWhatABrowserStoredIsCountedByWhenItWasStored(): void
    {
        $visitor = $this->visitor();
        Touches::store($visitor, $this->click('old'), time() - 6 * 86400);
        Touches::store($visitor, $this->click('new'), time());
        $this->assertSame(2, Touches::storedSince($visitor, time() - 60));
        $this->assertSame(0, Touches::storedSince($visitor, time() + 60));
        $this->assertSame(0, Touches::storedSince($this->visitor(), 0));
    }
}
