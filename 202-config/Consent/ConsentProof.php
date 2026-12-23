<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Api\V3\Apps\Android\InstallTokenKey;
use Prosper202\Click\PurLinkProof;
use Prosper202\Identity\RequestSignals;

/**
 * The proof a landing page's script sends with a consent choice made after
 * its pageview was recorded (ConsentIntake), given to the script in the
 * record request's answer, as PurLinkPageview gives its proofs: never in a
 * URL or a cookie.
 */
final class ConsentProof
{
    /** A day: a choice is made while the page is open. */
    public const LIFETIME = 86400;

    private function __construct()
    {
    }

    /**
     * The statement that hands the proof to the page's script, or '' when
     * it cannot be signed (logged: the choice then counts from the next
     * pageview on, which carries it). The caller invokes this only after
     * its click transaction commits.
     *
     * @param callable(): ?string $key the installation key
     */
    public static function script(int $clickId, int $landingPageId, int $userId, int $now, callable $key): string
    {
        if ($clickId < 1 || $landingPageId < 1 || $userId < 1) {
            return '';
        }
        try {
            $secret = $key();
            if ($secret === null) {
                throw new \RuntimeException('installation token key is missing');
            }
            $proof = PurLinkProof::issue(
                PurLinkProof::CONSENT,
                $clickId,
                $landingPageId,
                $userId,
                $now,
                self::LIFETIME,
                $secret
            );
            $json = json_encode(
                $proof,
                JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
        } catch (\Throwable $error) {
            error_log('p202 consent: no proof for click ' . $clickId . '\'s later choice: ' . $error->getMessage());

            return '';
        }

        return "try { if (typeof window.p202ConsentProof === 'function') window.p202ConsentProof("
            . $json . "); } catch (e) {}\n";
    }

    public static function forDatabase(int $clickId, int $landingPageId, int $userId, \mysqli $db): string
    {
        // No later yes undoes an opt-out, which the page's script cannot see.
        if (RequestSignals::optedOut($_SERVER)) {
            return '';
        }
        $key = static fn (): ?string => InstallTokenKey::load($db);

        return self::script($clickId, $landingPageId, $userId, time(), $key);
    }
}
