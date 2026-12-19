<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;
use Prosper202\Cron\AutoCronProof;

/**
 * 202-cronjobs/autocron-proof.php's answer: HMAC-SHA256 of the service's
 * challenge keyed by this install's live nonce, the same bytes the Worker
 * computes (p202-edge workers/autocron/scheduler.js hmacHex(): the key and
 * message are the hex strings' bytes), and nothing for a challenge that is
 * not 64 lower-case hex or when no nonce is live.
 */
final class AutoCronProofTest extends TestCase
{
    public function testTheAnswerIsTheWorkersHmac(): void
    {
        // WebCrypto's HMAC-SHA256 (as the Worker's hmacHex() calls it) of these two values.
        $nonce = str_repeat('ab', 32);
        $challenge = str_repeat('01', 32);
        self::assertSame('a376b085d8b50e4afc69f26083c5cd43480be9df2b3d25f514001c9627807e8d', AutoCronProof::answer($nonce, $challenge));
    }

    public function testNoAnswerWithoutALiveNonceOrForAChallengeThatIsNotOne(): void
    {
        $nonce = bin2hex(random_bytes(32));
        $challenge = bin2hex(random_bytes(32));
        self::assertNull(AutoCronProof::answer(null, $challenge));
        foreach ([strtoupper($challenge), substr($challenge, 1), $challenge . '0', $challenge . "\n", '', null, 7, [$challenge]] as $bad) {
            self::assertNull(AutoCronProof::answer($nonce, $bad), var_export($bad, true));
        }
        self::assertNull(AutoCronProof::answer('short', $challenge));
    }
}
