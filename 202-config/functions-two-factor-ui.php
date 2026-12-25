<?php

/**
 * What 202-two-factor.php (before the sign-in is finished) and Account ›
 * Two-factor sign-in both draw: the QR code an authenticator app scans, the
 * field for its code, and the recovery codes.
 */

declare(strict_types=1);

use Prosper202\Qr\QrCode;
use Prosper202\User\TwoFactor\Base32;
use Prosper202\User\TwoFactor\Totp;

/** null is "could not be read". */
function p202_two_factor_pill(?bool $on): string
{
    return match ($on) {
        true => '<span class="p202-pill p202-pill--good">On</span>',
        false => '<span class="p202-pill">Off</span>',
        null => '<span class="p202-pill p202-pill--warn">Unknown</span>',
    };
}

/** The first two steps of a setup: the app, then the QR code or the key typed by hand. */
function p202_two_factor_scan(#[\SensitiveParameter] string $secret, string $userName, string $host): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $key = implode(' ', str_split(Base32::encode($secret), 4));
    $uri = Totp::uri($secret, 'Prosper202', $userName . ' (' . $host . ')');
    $qr = strlen($uri) <= QrCode::MAX_BYTES
        ? '<p>Scan this with an authenticator app, such as Google Authenticator, Microsoft Authenticator, 1Password or Authy.</p>'
            . '<div class="text-center mb-3" id="two-factor-qr">' . QrCode::of($uri)->svg(208, 'QR code for your authenticator app') . '</div>'
        : '<p>Add this key to an authenticator app, such as Google Authenticator, Microsoft Authenticator, 1Password or Authy.</p>';

    return $qr
        . '<div class="form-label">Or type this key into the app</div>'
        . '<div class="p202-code mb-3"><pre class="p202-code__value" id="two-factor-key">' . $e($key) . '</pre>'
        . '<button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . $e(str_replace(' ', '', $key))
        . '"><i class="bi bi-clipboard"></i> Copy</button></div>';
}

/** The field for the app's six digits; a phone offers its number pad, and a password manager its code. */
function p202_two_factor_code_field(string $label, string $error = '', bool $focus = false, string $id = 'code'): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

    return '<div class="mb-3"><label class="form-label" for="' . $e($id) . '">' . $e($label) . '</label>'
        . '<input type="text" class="form-control' . ($error === '' ? '' : ' is-invalid') . '" id="' . $e($id)
        . '" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="32" required' . ($focus ? ' autofocus' : '') . '>'
        . ($error === '' ? '' : '<div class="invalid-feedback d-block">' . $e($error) . '</div>') . '</div>';
}

/** Why a right code can be refused at a setup: the two clocks. */
function p202_two_factor_clock_hint(int $now): string
{
    return 'This server\'s clock reads ' . gmdate('H:i:s', $now) . ' UTC. If your phone\'s differs by more than half a minute,'
        . ' set the phone\'s time to automatic.';
}

/** @param non-empty-list<string> $codes */
function p202_two_factor_codes(#[\SensitiveParameter] array $codes): string
{
    $text = htmlspecialchars(implode("\n", $codes), ENT_QUOTES, 'UTF-8');

    return '<p>Each code signs you in once if you lose your phone. Keep them somewhere other than the phone, such as a'
        . ' password manager. <strong>They are not shown again.</strong></p>'
        . '<div class="p202-code mb-3"><pre class="p202-code__value" id="recovery-codes">' . $text . '</pre>'
        . '<button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . $text
        . '"><i class="bi bi-clipboard"></i> Copy</button></div>';
}
