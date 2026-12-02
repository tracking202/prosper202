<?php

declare(strict_types=1);

namespace Prosper202\Destinations\Capi;

/**
 * Which platform's clean-up, if any, produced a hash someone sent: the email
 * or phone number as they have it is cleaned up each platform's way and
 * hashed, and each result is compared with the hash. A port of the browser
 * tool's matcher (HashMatchParityTest). Nothing is stored or sent.
 *
 * Clean-ups: an email is trimmed, lowercased and stripped of spaces (Meta,
 * TikTok and LinkedIn); Google also drops dots and a +tag in a Gmail or
 * Googlemail address. A phone number becomes E.164 with the + (Google and
 * TikTok) or its digits without it (Meta and LinkedIn); one without its
 * country code takes the calling code given.
 */
final class HashMatch
{
    /**
     * @return array{verdict: string, message: string, matched: string|null, candidates: list<array{used_by: string, value: string, sha256: string, match: bool}>}
     *         verdict: none (nothing typed), unreadable (neither an email nor a phone number), match, no_cleanup
     *         (the hash is of the value as typed), no_match, not_a_hash, or listed (no hash given)
     */
    public static function match(string $value, string $callingCode, string $hash): array
    {
        $want = strtolower(Js::trim($hash));
        $email = self::email($value, false);
        $google = self::email($value, true);
        $phone = self::phone($value, $callingCode);
        $candidates = [];
        if ($email !== '') {
            $candidates[] = ['Meta, TikTok, LinkedIn email', $email];
            $candidates[] = [$google !== $email ? 'Google email (Gmail clean-up)' : 'Google email', $google];
        }
        if ($phone !== '' && $email === '') {
            $candidates[] = ['Google and TikTok phone (with +)', $phone];
            $candidates[] = ['Meta and LinkedIn phone (no +)', substr($phone, 1)];
        }
        if (Js::trim($value) === '') {
            return ['verdict' => 'none', 'message' => 'Type an email or a phone number.', 'matched' => null, 'candidates' => []];
        }
        if ($candidates === []) {
            return ['verdict' => 'unreadable', 'message' => 'That isn’t an email address, and it can’t be read as a phone number with the calling code given.', 'matched' => null, 'candidates' => []];
        }
        $rows = array_map(static function (array $c) use ($want): array {
            $sha = hash('sha256', $c[1]);

            return ['used_by' => $c[0], 'value' => $c[1], 'sha256' => $sha, 'match' => $want !== '' && $sha === $want];
        }, $candidates);
        $hit = null;
        foreach ($rows as $row) {
            if ($row['match']) {
                $hit = $row['used_by'];
                break;
            }
        }
        if ($want === '') {
            return ['verdict' => 'listed', 'message' => '', 'matched' => null, 'candidates' => $rows];
        }
        $raw = hash('sha256', $value) === $want || hash('sha256', Js::trim($value)) === $want;
        [$verdict, $message] = match (true) {
            $hit !== null => ['match', 'Your hash is the ' . $hit . ' version.'],
            $raw => ['no_cleanup', 'Your hash is of the value exactly as typed, without lowercasing or formatting. Platforms won’t match it.'],
            preg_match('/\A[0-9a-f]{64}\z/', $want) === 1 => ['no_match', 'None of the expected versions produce your hash. Check for extra spaces, a different phone format, or a hash of something else.'],
            default => ['not_a_hash', 'A SHA-256 hash is 64 characters, 0–9 and a–f.'],
        };

        return ['verdict' => $verdict, 'message' => $message, 'matched' => $hit, 'candidates' => $rows];
    }

    /** The email cleaned up for Meta, TikTok and LinkedIn, or with $google for Google; '' when it is not an email address. */
    public static function email(string $value, bool $google): string
    {
        $e = (string) preg_replace('/\s+/u', '', mb_strtolower(Js::trim($value)));
        if (preg_match('/\A[^@\s]+@[^@\s]+\.[^@\s]+\z/u', $e) !== 1) {
            return '';
        }
        if ($google) {
            [$user, $domain] = explode('@', $e, 2);
            if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
                $e = str_replace('.', '', explode('+', $user, 2)[0]) . '@' . $domain;
            }
        }

        return $e;
    }

    /** E.164 with the + ('+447700900123'), or '' when it cannot be made into one. */
    public static function phone(string $value, string $callingCode): string
    {
        $x = str_replace('(0)', '', Js::trim($value));
        if ($x === '') {
            return '';
        }
        $lead = (string) preg_replace('/[^\d+]/', '', $x);
        $plus = str_starts_with($lead, '+') || str_starts_with($lead, '00');
        $digits = (string) preg_replace('/\D/', '', $x);
        if (str_starts_with($lead, '00')) {
            $digits = (string) preg_replace('/\A00/', '', $digits);
        }
        $cc = (string) preg_replace('/\D/', '', $callingCode);
        if (!$plus) {
            if ($cc === '1' && strlen($digits) === 11 && $digits[0] === '1') {
                // already has the 1
            } elseif ($cc !== '') {
                $digits = $cc . ltrim($digits, '0');
            } else {
                return '';
            }
        }
        if (strlen($digits) < 8 || strlen($digits) > 15 || $digits[0] === '0') {
            return '';
        }

        return '+' . $digits;
    }
}
