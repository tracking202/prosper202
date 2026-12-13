<?php

declare(strict_types=1);

namespace Prosper202\Skills;

/**
 * A signed update of a skill that ships with the app: newer instructions
 * (skills.json's entry and its skill-text) published on my.tracking202.com
 * when an ad platform changes, so an install need not wait for a release.
 *
 * The envelope is {"format", "key_id", "payload", "signature"}: payload is
 * base64 of the payload's JSON bytes, and signature is a detached Ed25519
 * signature of FORMAT . "\n" . those bytes by the key key_id names. The
 * payload is {"format", "skill", "text", "min_prosper202", "published_at",
 * "notes"}. An update is used only when every check passes; otherwise the
 * skill as shipped is served and the reason is kept.
 *
 * TRUSTED_KEYS holds the public half of the skill signing key; the
 * secret half is kept offline (RELEASING.md, "Signed skill updates").
 * With no key that decodes, nothing is fetched and nothing is accepted.
 */
final class SkillUpdate
{
    public const string FORMAT = 'p202-skill-update/1';
    /** key_id => base64 Ed25519 public key. */
    public const array TRUSTED_KEYS = [
        'skill-2027a' => 'EgQpFRpb9unQAhT+VtdpI/jQbVsAyh0ZOOwcee/y0C0=',
    ];
    public const int MAX_ENVELOPE_BYTES = 262_144;

    /** @param array<string, string> $keys key_id => base64 public key; TRUSTED_KEYS in production */
    public function __construct(private readonly array $keys = self::TRUSTED_KEYS)
    {
    }

    /** Why no update can be checked here (no sodium, no key), or null. */
    public function notReady(): ?string
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return "This server's PHP has no sodium extension, so skill updates cannot be checked.";
        }
        foreach ($this->keys as $key) {
            if (self::decode($key, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) !== null) {
                return null;
            }
        }
        return 'This release has no key to check skill updates with, so the skills are served as shipped.';
    }

    /**
     * The update in $envelope for skill $id, checked against $bundle (the
     * skills as shipped) and the running version $prosper202.
     *
     * @return array{ok: true, skill: array<string, mixed>, text: string, version: string, published_at: string, notes: string}|array{ok: false, problem: string}
     */
    public function verify(string $envelope, string $id, SkillBundle $bundle, string $prosper202): array
    {
        $notReady = $this->notReady();
        if ($notReady !== null) {
            return self::refused($notReady);
        }
        if (strlen($envelope) > self::MAX_ENVELOPE_BYTES) {
            return self::refused('The update is over ' . self::MAX_ENVELOPE_BYTES . ' bytes.');
        }
        try {
            $outer = json_decode($envelope, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::refused('The update is not JSON.');
        }
        if (!is_array($outer) || array_diff(array_keys($outer), ['format', 'key_id', 'payload', 'signature']) !== []
            || ($outer['format'] ?? null) !== self::FORMAT) {
            return self::refused('The update is not a ' . self::FORMAT . ' envelope.');
        }
        $keyId = $outer['key_id'] ?? null;
        if (!is_string($keyId) || !isset($this->keys[$keyId])) {
            return self::refused('The update is signed by a key this release does not trust.');
        }
        $key = self::decode($this->keys[$keyId], SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $signature = is_string($outer['signature'] ?? null) ? self::decode($outer['signature'], SODIUM_CRYPTO_SIGN_BYTES) : null;
        $payload = is_string($outer['payload'] ?? null) ? base64_decode($outer['payload'], true) : false;
        if ($key === null || $signature === null || $payload === false || $payload === '') {
            return self::refused('The update\'s signature or payload is malformed.');
        }
        try {
            $valid = sodium_crypto_sign_verify_detached($signature, self::FORMAT . "\n" . $payload, $key);
        } catch (\SodiumException) {
            $valid = false;
        }
        if (!$valid) {
            return self::refused('The update\'s signature does not verify.');
        }

        return $this->payloadAnswer($payload, $id, $bundle, $prosper202);
    }

    /**
     * @return array{ok: true, skill: array<string, mixed>, text: string, version: string, published_at: string, notes: string}|array{ok: false, problem: string}
     */
    private function payloadAnswer(string $payload, string $id, SkillBundle $bundle, string $prosper202): array
    {
        try {
            $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::refused('The signed payload is not JSON.');
        }
        $keys = ['format', 'skill', 'text', 'min_prosper202', 'published_at', 'notes'];
        if (!is_array($data) || array_diff(array_keys($data), $keys) !== [] || array_diff($keys, array_keys($data)) !== []
            || ($data['format'] ?? null) !== self::FORMAT) {
            return self::refused('The signed payload is not a ' . self::FORMAT . ' payload.');
        }
        foreach (['text', 'min_prosper202', 'published_at', 'notes'] as $field) {
            if (!is_string($data[$field])) {
                return self::refused("The signed payload's $field is not text.");
            }
        }
        $skill = $data['skill'];
        $shape = SkillBundle::shapeProblem($skill);
        if ($shape !== null) {
            return self::refused('The updated skill is not one this release reads: ' . $shape . '.');
        }
        /** @var array<string, mixed> $skill */
        if ($skill['id'] !== $id) {
            return self::refused('The update is for ' . $skill['id'] . ', not ' . $id . '.');
        }
        if (!$bundle->has($id)) {
            return self::refused('This release ships no skill named ' . $id . ', and an update only replaces one it ships.');
        }
        $shipped = $bundle->version($id);
        if ($shipped === null) {
            return self::refused('The skill ' . $id . ' takes no updates.');
        }
        if (!isset($skill['version'])) {
            return self::refused('The updated skill has no version.');
        }
        if (version_compare($skill['version'], $shipped, '<=')) {
            return self::refused('The update is version ' . $skill['version'] . ', not newer than the ' . $shipped . ' this release ships.');
        }
        if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $data['min_prosper202']) !== 1) {
            return self::refused('The update\'s min_prosper202 is not a version.');
        }
        if (version_compare($prosper202, $data['min_prosper202'], '<')) {
            return self::refused('The update needs Prosper202 ' . $data['min_prosper202'] . ' or later; this is ' . $prosper202 . '.');
        }
        $textProblem = SkillBundle::textProblem($data['text']);
        if ($textProblem !== null) {
            return self::refused('The updated text ' . $textProblem);
        }
        if (strlen($data['text']) > SkillFormat::MAX_BYTES) {
            return self::refused('The updated text is too long.');
        }
        $rendered = $bundle->withUpdate($id, $skill, $data['text'])->render($id, SkillSettings::read([], 'USD'));
        $formatProblems = SkillFormat::problems($rendered, $id);
        if ($formatProblems !== []) {
            return self::refused('The updated skill is not a valid SKILL.md: ' . $formatProblems[0]);
        }

        return [
            'ok' => true,
            'skill' => $skill,
            'text' => $data['text'],
            'version' => $skill['version'],
            'published_at' => $data['published_at'],
            'notes' => $data['notes'],
        ];
    }

    /** @return array{ok: false, problem: string} */
    private static function refused(string $problem): array
    {
        return ['ok' => false, 'problem' => $problem];
    }

    private static function decode(string $base64, int $bytes): ?string
    {
        $raw = base64_decode(trim($base64), true);
        return is_string($raw) && strlen($raw) === $bytes ? $raw : null;
    }
}
