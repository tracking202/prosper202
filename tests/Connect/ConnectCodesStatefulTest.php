<?php

declare(strict_types=1);

namespace Tests\Connect;

use Api\V3\Support\ServerStateStore;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * An AI connection's approval code is exchanged at most once, for the
 * approval it was issued for (documentation/invariants/auth.md, AUTH-17).
 *
 * Sequences of issue, exchange and look over four codes against the real
 * store in a directory of its own, beside a model that holds the live codes:
 * an exchange answers a grant exactly when the model holds the code, the
 * grant is that code's, and the code is gone afterwards. Generated
 * sequences: a search for a counterexample, not a proof. Two exchanges at
 * once are the store's file lock's to order, which this does not run.
 */
final class ConnectCodesStatefulTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p202-connect-codes-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testACodeIsExchangedOnceForItsOwnApproval(): void
    {
        $dir = $this->dir;
        $serial = 0;
        Property::forAllSequences(
            'consumeConnectCode() answers a grant exactly once per issue, and the grant issued under that code',
            static function () use ($dir, &$serial): array {
                $sub = $dir . '/' . (++$serial);
                mkdir($sub, 0700);

                return ['store' => new ServerStateStore($sub), 'live' => new \ArrayObject()];
            },
            static fn (Randomizer $r, int $i): array => [['issue', 'consume', 'has'][$r->getInt(0, 2)], $r->getInt(0, 3), $i],
            static function (array $subject, array $op): void {
                [$what, $code, $i] = $op;
                $hash = hash('sha256', 'code-' . $code);
                $store = $subject['store'];
                $live = $subject['live'];
                if ($what === 'issue') {
                    $store->issueConnectCode($hash, ['user_id' => 100 + $i, 'scope' => 'x', 'code_challenge' => 'c'], 600);
                    $live[$code] = 100 + $i;
                } elseif ($what === 'has') {
                    self::assertSame(isset($live[$code]), $store->hasConnectCode($hash));
                } else {
                    $grant = $store->consumeConnectCode($hash);
                    if (isset($live[$code])) {
                        self::assertIsArray($grant);
                        self::assertSame($live[$code], $grant['user_id'], 'the grant of the latest issue under this code');
                        unset($live[$code]);
                    } else {
                        self::assertNull($grant, 'a code not issued, or exchanged already');
                    }
                    self::assertNull($store->consumeConnectCode($hash), 'a second exchange');
                }
            },
            60,
            14
        );
    }
}
