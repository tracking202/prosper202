<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

use Prosper202\Database\Connection;

/**
 * Whether a postback or pixel request may change an account's conversions:
 * pb.php, gpb.php, px.php, gpx.php and upx.php ask it, for the account whose
 * campaign (pb, px) or click (gpb, gpx, upx) the request names, before
 * anything is written. A Shopify order webhook on gpb.php is verified by
 * shopify.php against Shopify's signature and does not come here.
 *
 * What decides is the saved postback the URL names (p202_postback,
 * PostbackReference), by its own mode and credentials, or the account's
 * setting when it names none. The name is a claim: it is looked up only
 * among that account's postbacks, and one that is malformed, unknown,
 * another account's or deleted is refused in every mode, never held to the
 * account's setting instead, which may ask for less.
 *
 * - Mode off (every account already there at the 1.9.80 upgrade, until its
 *   owner changes it or the switch the 1.9.81 upgrade dated for it takes
 *   effect and stores token; PostbackAuthStore): every request that names the account passes and
 *   nothing is opened (one that names no account is refused first, in every
 *   mode). Refusing
 *   a wrong token there would stop no one (leaving it out passes) and would
 *   lose the conversions of URLs still carrying a replaced token.
 * - Otherwise a request presenting a token or a signature is held to it: a
 *   wrong one is refused, never read as absent. The token is checked
 *   against the URL token, a signature against the signing secret.
 * - Mode token: the token or a signature is needed.
 * - Mode signed: a signature is needed; the token alone is refused. A pixel
 *   is fetched by a browser and cannot sign, so a pixel request is refused
 *   unless it is signed.
 * - Outside mode off, a row that cannot be read throws: the caller refuses
 *   (500; gpx.php has sent its image and only logs), never a pass.
 *   Only what the request presents is opened: a request presenting nothing
 *   is decided by the mode alone.
 *
 * A PurLink SubID's MAC is not authentication here: it says which click and
 * offer the SubID names, not who sent the postback.
 */
final class PostbackAuthGate
{
    /** The schema version that brings 202_postback_auth. */
    public const SINCE = '1.9.80';

    public function __construct(private readonly PostbackAuthStore $store, private readonly SavedPostbackStore $saved)
    {
    }

    public static function forConnection(Connection $conn): self
    {
        return new self(new PostbackAuthStore($conn), new SavedPostbackStore($conn));
    }

    /** @param array<array-key, mixed> $read the request as the endpoint read it, form fields included (PostbackReference::fromRequest()) */
    public function check(int $userId, string $endpoint, string $queryString, int $now, array $read = []): ?PostbackAuthRefusal
    {
        if ($userId <= 0) {
            return new PostbackAuthRefusal('no_account', 'The request names no account this install can authenticate it for.');
        }
        $userId = $this->store->credentialAccount($userId);
        $named = $this->named($userId, $queryString, $now, $read);
        if ($named instanceof PostbackAuthRefusal) {
            return $named;
        }
        // Mode off accepts every request for the account and opens nothing: a stale token on a
        // network's URL keeps converting, and a credential that cannot be read
        // stops nothing.
        $requirement = $named === null ? $this->store->requirement($userId, $now) : $named->requirement();
        if ($requirement->mode === PostbackAuthMode::OFF) {
            return null;
        }
        $presented = PresentedCredentials::fromQueryString($queryString);
        $needed = $presented->problem === null ? self::needed($presented) : [];
        if ($needed === []) {
            return self::decide($requirement, $presented, $endpoint, $now, $named !== null);
        }

        return self::decide($this->settings($userId, $named, $needed, $now), $presented, $endpoint, $now, $named !== null);
    }

    /** What presented() answers: nothing, the token, a signature that verifies, or credentials that do not. */
    public const PRESENTED = ['none', 'token', 'signed', 'invalid'];

    /**
     * What the request presents, whatever the mode: `none`, `token` (the
     * token of the postback it names, or the account's), `signed` (a
     * signature that secret verifies) or `invalid` (credentials that would be
     * refused, or a postback that would). The inbound log keeps it, so a
     * postback still in mode off can show which senders a stricter mode would
     * refuse. A read that fails throws.
     */
    public function presented(int $userId, string $endpoint, string $queryString, int $now): string
    {
        return $this->seen($userId, $endpoint, $queryString, $now)['auth'];
    }

    /**
     * presented(), with the saved postback the request came in on: its id,
     * 0 for one named that is not the account's, null for none named.
     *
     * @param array<array-key, mixed> $read
     * @return array{auth: string, postback: int|null}
     */
    public function seen(int $userId, string $endpoint, string $queryString, int $now, array $read = []): array
    {
        $userId = $this->store->credentialAccount($userId);
        $named = $this->named($userId, $queryString, $now, $read);
        if ($named instanceof PostbackAuthRefusal) {
            return ['auth' => 'invalid', 'postback' => $named->postbackId ?? 0];
        }
        $presented = PresentedCredentials::fromQueryString($queryString);
        $needed = $presented->problem === null ? self::needed($presented) : [];
        $auth = $presented->problem !== null ? 'invalid' : 'none';
        if ($needed !== []) {
            $asToken = $this->settings($userId, $named, $needed, $now)->withMode(PostbackAuthMode::TOKEN);
            $auth = self::decide($asToken, $presented, $endpoint, $now) !== null ? 'invalid' : ($presented->isSigned() ? 'signed' : 'token');
        }

        return ['auth' => $auth, 'postback' => $named?->id];
    }

    /**
     * The saved postback the request names, null when it names none, or why
     * the one it names cannot be used.
     *
     * @param array<array-key, mixed> $read
     */
    private function named(int $userId, string $queryString, int $now, array $read): SavedPostback|PostbackAuthRefusal|null
    {
        $reference = PostbackReference::fromRequest($queryString, $read);
        if ($reference->problem !== null) {
            return new PostbackAuthRefusal('postback_malformed', $reference->problem);
        }
        if ($reference->publicId === null) {
            return null;
        }
        $postback = $this->saved->named($userId, $reference->publicId, $now);
        if ($postback === null) {
            return new PostbackAuthRefusal('postback_unknown', 'p202_postback names no saved postback of the account this request is'
                . ' for; copy the URL again from Setup › Postback / Pixel.');
        }
        if ($postback->isDeleted()) {
            return new PostbackAuthRefusal('postback_deleted', 'The saved postback this URL names was deleted, so its URLs no longer'
                . ' work; copy the URL of another from Setup › Postback / Pixel.', $postback->id);
        }

        return $postback;
    }

    /** @return list<PostbackCredential> the credentials to open to check what is presented; none when nothing is */
    private static function needed(PresentedCredentials $presented): array
    {
        $needed = [];
        if ($presented->token !== null) {
            $needed[] = PostbackCredential::TOKEN;
        }
        if ($presented->isSigned()) {
            $needed[] = PostbackCredential::SIGNING_SECRET;
        }

        return $needed;
    }

    /** @param list<PostbackCredential> $needed */
    private function settings(int $userId, ?SavedPostback $postback, array $needed, int $now): PostbackAuthSettings
    {
        return $postback === null ? $this->store->settings($userId, $needed, $now) : $this->saved->settings($postback, $needed, $now);
    }

    /** check()'s decision for the settings as read: the account's, or with $saved a saved postback's. */
    public static function decide(PostbackAuthSettings $settings, PresentedCredentials $presented, string $endpoint, int $now, bool $saved = false): ?PostbackAuthRefusal
    {
        if ($settings->mode === PostbackAuthMode::OFF) {
            return null;
        }
        if ($presented->problem !== null) {
            return new PostbackAuthRefusal('credentials_malformed', $presented->problem);
        }
        $pixel = in_array($endpoint, ['px', 'gpx', 'upx'], true);
        $who = $saved ? 'This saved postback' : 'This account';
        $its = $saved ? 'this saved postback\'s' : 'this account\'s';
        $signingOnly = $who . ' accepts only signed postbacks: p202_ts and p202_sig, keyed with its signing secret'
            . ($saved ? ' (Setup › Postback / Pixel)' : ' (Account › API Integrations › Postback authentication)') . ', not p202_token alone.'
            . ($pixel ? ' A pixel is loaded by the visitor\'s browser and cannot sign, so an unsigned ' . $endpoint . '.php request is refused'
                . ($saved ? ' while the postback' : ' while the account') . ' accepts only signed postbacks.' : '');
        if ($presented->presentsNothing()) {
            $switchedAt = $settings->switchedAt();
            return match ($settings->mode) {
                PostbackAuthMode::OFF => null,
                // The Inbound Log keeps this sentence: it says the switch did it, and when.
                PostbackAuthMode::TOKEN => $switchedAt !== null
                    ? new PostbackAuthRefusal('token_required_since_switch', $who . ' has required p202_token'
                        . ($saved ? '' : ' on its postbacks and pixels') . ' since ' . gmdate('M j, Y H:i', $switchedAt) . ' UTC, when the switch announced'
                        . ' after the 1.9.81 upgrade took effect: add p202_token (the URLs in Setup › Postback / Pixel carry it), or sign the'
                        . ' request with p202_ts and p202_sig.')
                    : new PostbackAuthRefusal('token_required', $who . ' accepts only authenticated'
                    . ' postbacks and pixels: add p202_token (the URLs in Setup › Postback / Pixel carry it), or sign the'
                    . ' request with p202_ts and p202_sig.'),
                PostbackAuthMode::SIGNED => new PostbackAuthRefusal('signature_required', $signingOnly),
            };
        }

        if ($presented->token !== null) {
            $tokens = $settings->validTokens($now);
            if ($tokens === []) {
                return new PostbackAuthRefusal('token_wrong', 'The request carries p202_token, and ' . lcfirst($who) . ' has no'
                    . ' postback token yet: copy the URL from Setup › Postback / Pixel, which makes one.');
            }
            if (!self::oneOf($presented->token, $tokens)) {
                return new PostbackAuthRefusal('token_wrong', 'p202_token is not ' . $its . ($saved ? '' : ' postback') . ' token; copy the URL'
                    . ' again from Setup › Postback / Pixel (the token may have been rotated).');
            }
        }
        if ($presented->isSigned()) {
            $ts = PostbackSignature::timestamp((string) $presented->timestamp);
            if ($ts === null) {
                return new PostbackAuthRefusal('signature_malformed', 'p202_ts must be Unix seconds, digits only.');
            }
            if (abs($now - $ts) > PostbackSignature::WINDOW) {
                return new PostbackAuthRefusal('signature_expired', 'p202_ts is more than ' . PostbackSignature::WINDOW
                    . ' seconds from this server\'s clock (' . $now . '); sign each request when it is sent.');
            }
            $signed = false;
            foreach ($settings->validSecrets($now) as $secret) {
                $signed = PostbackSignature::matches($endpoint, $presented->pairs, (string) $presented->signature, $secret) || $signed;
            }
            if (!$signed) {
                return new PostbackAuthRefusal('signature_wrong', 'p202_sig does not sign this request for ' . $endpoint
                    . '.php with ' . $its . ' signing secret (the secret, not the URL token; see "Signed postbacks" in'
                    . ' the postback documentation).');
            }
        } elseif ($settings->mode === PostbackAuthMode::SIGNED) {
            return new PostbackAuthRefusal('signature_required', $signingOnly);
        }

        return null;
    }

    /** @param list<string> $valid */
    private static function oneOf(string $presented, array $valid): bool
    {
        $match = false;
        foreach ($valid as $token) {
            $match = hash_equals($token, $presented) || $match;
        }

        return $match;
    }
}
