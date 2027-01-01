<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Webhooks\StandardWebhook;

/**
 * What an extension's page is shown instead of the session: a JWT (HS256,
 * the extension's own signing secret) that names the account and the slot, for
 * two minutes. It opens nothing here: this install never
 * accepts one.
 */
final class SlotToken
{
    public const int SECONDS = 120;
    public const string TYPE = 'p202-slot+jwt';

    private function __construct()
    {
    }

    /**
     * @param array{extension: string, installation_id: int, account_id: int,
     *     slot: string, slot_version: int, context: array<string, int|string>} $claims
     */
    public static function mint(#[\SensitiveParameter] string $secret, array $claims, int $now): string
    {
        $payload = [
            'iss' => 'prosper202',
            'aud' => $claims['extension'],
            'installation_id' => $claims['installation_id'],
            'account_id' => $claims['account_id'],
            'slot' => $claims['slot'],
            'slot_version' => $claims['slot_version'],
            'context' => (object) $claims['context'],
            'iat' => $now,
            'exp' => $now + self::SECONDS,
            'jti' => bin2hex(random_bytes(16)),
        ];
        $signed = self::part(['alg' => 'HS256', 'typ' => self::TYPE]) . '.' . self::part($payload);

        return $signed . '.' . self::base64url(hash_hmac('sha256', $signed, StandardWebhook::keyFor($secret), true));
    }

    /** @param array<string, mixed> $part */
    private static function part(array $part): string
    {
        return self::base64url(json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
