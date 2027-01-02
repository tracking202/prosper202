<?php

defined('ABSPATH') || exit;

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Capture\Endpoint;
use Prosper202\OrderAttribution\Capture\Visitor;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

require_once __DIR__ . '/OrderHelpers.php';

/** Who buys without an ad, comes by one there later, and then buys on another device. */
final class CaptureBuyerTest extends TestCase
{
    use OrderHelpers {
        setUp as private helpersUp;
    }

    protected function setUp(): void
    {
        $this->helpersUp();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36';
        $this->option(Settings::OPTION, Settings::DEFAULTS);
        $this->on('prosper202_oa_page_cache', '__return_false');
    }

    /** What the script leaves at the checkout when a buyer may be remembered. */
    private static function note(): void
    {
        $_COOKIE[Visitor::CLICK] = 'prosper202_consent=&prosper202_at=' . time();
    }

    public function checkouts(): array
    {
        return array('classic, a guest' => array(false, 0), 'block, a guest' => array(true, 0), 'classic, with an account' => array(false, 987654321), 'block, with an account' => array(true, 987654321));
    }

    /** @dataProvider checkouts */
    public function testAnAdThatBringsABuyerBackIsKnownToBeTheirs(bool $block, int $account): void
    {
        $account = $account ? $account + random_int(1, 1000000) : 0;
        $email = $this->email();
        self::note();
        $first = $this->order($email, array('customer' => $account));
        $row = $this->checkout($first, $block);
        $number = Visitor::current();
        self::assertNotSame('', $number);
        self::assertSame(array('none', $number), array($row['evidence'], $row['visitor']));
        self::assertSame(array($number), $this->links($email));
        self::assertSame($account ? array($number) : array(), Identities::visitors('account', Identities::hash('account', $account)));
        self::assertSame(array(), Touches::between(array($number), 0, time() + 10));

        $this->nextRequest();
        unset($_COOKIE[Visitor::CLICK]);
        $id = 'Back_' . bin2hex(random_bytes(6));
        self::assertSame(array(200, 'stored'), Endpoint::record('prosper202_at=' . time() . '&prosper202_now=' . time() . '&gclid=' . $id));
        self::assertSame($number, Visitor::current());

        // Another device, and with an account another email too.
        $_COOKIE = array();
        $this->nextRequest();
        self::note();
        $second = $this->order($account ? $this->email() : $email, array('customer' => $account));
        $row = $this->checkout($second, $block);
        self::assertNotSame($number, $row['visitor']);
        self::assertSame(array($account ? 'account' : 'email', $id), array($row['evidence'], Touches::get((int) $row['ad_touch_id'])['click_id'] ?? ''));
        self::assertSame('none', $this->row($first)['evidence'], 'it came after that one');
    }

    public function testABuyerWhoMayNotBeRememberedGetsNoNumber(): void
    {
        foreach (array('the script is silent' => array(), 'a banner waits' => array(Visitor::KNOWN => 'asked')) as $why => $cookies) {
            $_COOKIE = $cookies;
            $email = $this->email();
            $row = $this->checkout($this->order($email));
            self::assertSame(array($cookies ? 'no_answer' : 'none', '', array(), $cookies), array($row['evidence'], $row['visitor'], $this->links($email), $_COOKIE), $why);
            $this->nextRequest();
        }
        $_COOKIE = array();
        self::note();
        $this->setting('respect_gpc', 1);
        $_SERVER['HTTP_SEC_GPC'] = '1';
        try {
            self::assertSame('', $this->checkout($this->order($this->email()))['visitor']);
        } finally {
            unset($_SERVER['HTTP_SEC_GPC']);
        }
    }

    public function testALinkWithoutAClickLivesAsLongAsTheOthers(): void
    {
        global $wpdb;
        $this->setting('keep_days', 30);
        $email = $this->email();
        self::note();
        $this->checkout($this->order($email));
        $number = Visitor::current();
        $seen = static function (int $days) use ($wpdb, $number) {
            self::assertNotFalse($wpdb->update(Schema::table('identities'), array('seen_gmt' => gmdate('Y-m-d H:i:s', time() - $days * 86400)), array('visitor' => $number)));
        };
        $tomorrow = function () {
            $this->option(Background::PLACE, array());
            for ($i = 0; $i < 20; $i++) {
                if (Background::run(30)['finished']) {
                    return;
                }
            }
            self::fail('the background work did not finish');
        };
        $seen(29);
        $tomorrow();
        self::assertSame(array($number), $this->links($email));
        $seen(31);
        $tomorrow();
        self::assertSame(array(), $this->links($email));
    }
}
