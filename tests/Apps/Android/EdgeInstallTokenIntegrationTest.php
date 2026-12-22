<?php

declare(strict_types=1);

namespace Tests\Apps\Android;

use Api\V3\Apps\Android\InstallToken;
use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Apps\Android\PendingClickSettler;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeKeys;

/**
 * An install that arrives with a token the edge signed: it claims the edge's
 * click while an edge is set up, whether the click came before it or after,
 * and nothing once the edge is turned off.
 *
 * @group integration
 */
final class EdgeInstallTokenIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as androidSetUp;
        tearDownAfterClass as androidTearDown;
    }

    private const CLICK = ClickId::EDGE_FIRST + 500;

    private EdgeKeys $keys;

    protected function setUp(): void
    {
        $this->androidSetUp();
        $this->keys = new EdgeKeys(new Connection(self::$db));
        $this->keys->revokeAll($this->clock);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->query('DELETE FROM 202_edge_keys');
            InstallTokenKey::deleteEdge(new Connection(self::$db));
        }
        self::androidTearDown();
    }

    private static function uuid(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    /** The answer's match for an install claiming the click with that token. */
    private function claim(int $n, string $token): string
    {
        $this->install(self::body(self::uuid($n), 'p202=' . $token));

        return (string) self::installRow(self::uuid($n))['match_state'];
    }

    public function testAnInstallClaimsAnEdgeClickWithTheEdgesTokenUntilTheEdgeIsTurnedOff(): void
    {
        $issued = $this->keys->issue(1, $this->clock);
        $edge = (string) hex2bin($issued['install_token_key']);
        self::assertNotSame(self::key(), $edge, 'the edge never holds the install\'s key');
        foreach ([self::CLICK, self::CLICK + 1, self::CLICK + 2, 500] as $click) {
            $this->click($click);
        }
        self::assertSame('attributed', $this->claim(1, InstallToken::forClick(self::CLICK, $edge)));
        self::assertSame('bad_token', $this->claim(2, InstallToken::forClick(500, $edge)), 'a click of the install\'s own');

        $replaced = $this->keys->issue(1, $this->clock);
        self::assertSame($issued['install_token_key'], $replaced['install_token_key'], 'tokens in circulation outlive a new edge key');

        $this->keys->revokeAll($this->clock);
        self::assertSame('bad_token', $this->claim(3, InstallToken::forClick(self::CLICK + 1, $edge)));
        self::assertSame('attributed', $this->claim(4, self::tokenFor(self::CLICK + 2)), 'one the install signed still works');
        $again = $this->keys->issue(1, $this->clock);
        self::assertNotSame($issued['install_token_key'], $again['install_token_key']);
        self::assertSame('bad_token', $this->claim(5, InstallToken::forClick(self::CLICK + 1, $edge)), 'and a new edge does not bring it back');
    }

    /** The edge sends its clicks afterwards, so an install can be first. */
    public function testAnInstallThatArrivesBeforeTheEdgesClickIsSettledWithIt(): void
    {
        $edge = (string) hex2bin($this->keys->issue(1, $this->clock)['install_token_key']);
        self::assertSame('pending_click', $this->claim(1, InstallToken::forClick(self::CLICK, $edge)));
        self::assertSame('pending_click', $this->claim(2, InstallToken::forClick(self::CLICK + 1, $edge)));
        $this->click(self::CLICK);
        $settler = new PendingClickSettler(self::$db, fn (): int => $this->clock);
        self::assertSame(['attributed' => 1], $settler->run()['settled']);

        $this->keys->revokeAll($this->clock);
        $this->click(self::CLICK + 1);
        $this->clock += 86400;
        $log = ini_set('error_log', '/dev/null');
        try {
            $settler->run();
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame('bad_token', self::installRow(self::uuid(2))['match_state']);
    }
}
