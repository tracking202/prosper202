<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Orders\Credit;

final class CreditTest extends TestCase
{
    const ORDER = 1700000000;
    const DAY = 86400;

    private static function touch(int $id, int $secondsBefore, int $isAd): array
    {
        // Strings, as the database answers them.
        return array('touch_id' => (string) $id, 'touched_gmt' => gmdate('Y-m-d H:i:s', self::ORDER - $secondsBefore), 'is_ad' => (string) $isAd);
    }

    /** @dataProvider cases */
    public function testTheAdOfAnOrder(array $touches, int $ad, int $last, int $first): void
    {
        $want = array('ad_touch_id' => $ad, 'last_touch_id' => $last, 'first_touch_id' => $first);
        $this->assertSame($want, Credit::pick($touches, self::ORDER, 30));
        $this->assertSame($want, Credit::pick(array_reverse($touches), self::ORDER, 30), 'the order the rows come in must not matter');
    }

    public function cases(): array
    {
        $t = static function (...$a) {
            return self::touch(...$a);
        };
        return array(
            'nothing' => array(array(), 0, 0, 0),
            'one ad' => array(array($t(7, 60, 2)), 7, 7, 7),
            'the last of two ads' => array(array($t(1, 900, 2), $t(2, 60, 2)), 2, 2, 1),
            'a newsletter after the ad does not take the order' => array(array($t(1, 900, 2), $t(2, 60, 0)), 1, 2, 1),
            'a maybe-ad after a proven ad does not take the order' => array(array($t(1, 900, 2), $t(2, 60, 1)), 1, 2, 1),
            'a maybe-ad counts when nothing is proven' => array(array($t(1, 900, 1), $t(2, 300, 1), $t(3, 60, 0)), 2, 3, 1),
            'only a newsletter' => array(array($t(4, 60, 0)), 0, 4, 4),
            'a click in the same second as the order' => array(array($t(5, 0, 2)), 5, 5, 5),
            'a click one second after the order' => array(array($t(5, -1, 2)), 0, 0, 0),
            'a click exactly as old as the window' => array(array($t(5, 30 * self::DAY, 2)), 5, 5, 5),
            'a click one second older than the window' => array(array($t(5, 30 * self::DAY + 1, 2)), 0, 0, 0),
            'a proven ad outside the window leaves the order to a maybe-ad inside it' => array(array($t(1, 31 * self::DAY, 2), $t(2, 60, 1)), 2, 2, 2),
            'two in one second: the one stored later is later' => array(array($t(9, 60, 2), $t(10, 60, 2)), 10, 10, 9),
            'ids out of step with time: time decides' => array(array($t(10, 900, 2), $t(3, 60, 2)), 3, 3, 10),
        );
    }

    public function testADateTheDatabaseCouldNotHoldIsNoArrival(): void
    {
        $this->assertSame(array('ad_touch_id' => 0, 'last_touch_id' => 0, 'first_touch_id' => 0), Credit::pick(array(array('touch_id' => 1, 'touched_gmt' => 'broken', 'is_ad' => 2)), self::ORDER, 30));
    }
}
