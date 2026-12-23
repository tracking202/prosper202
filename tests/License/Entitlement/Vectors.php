<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\RootKeys;

/**
 * The format's computed vectors (fixtures/entitlement-vectors.json), and more
 * tokens signed with their keys, which are public and trusted nowhere.
 */
final class Vectors
{
    public const string ISSUER = 'https://my.tracking202.com';
    public const string PARTNER = 'https://partners.example.test';
    public const string DOMAIN = 'track.example.com';
    /** The vectors' "now": when most of their licences were issued. */
    public const int NOW = 1798000000;
    public const int DAY = 86400;

    /** @var array<string, mixed>|null */
    private static ?array $all = null;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return self::$all ??= json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/entitlement-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /** @return array<string, string> the vectors' root, as RootKeys gives a shipped one */
    public static function roots(string $name = 'root'): array
    {
        return RootKeys::usable([self::all()['keys'][$name]['x']]);
    }

    public static function identity(?string $domain = null): Identity
    {
        return new Identity(self::all()['install']['sub'], null, $domain ?? self::DOMAIN);
    }

    public static function document(string $name = 'current'): string
    {
        return self::all()['key_documents'][$name];
    }

    /** A key document whose licence key signs at any time, for a test that runs by the real clock. */
    public static function lastingDocument(): string
    {
        $claims = self::claims(self::document());
        $claims['keys'] = array_map(
            static fn (array $key): array => ['not_before' => 1, 'not_after' => null] + $key,
            $claims['keys']
        );

        return self::sign('p202-key-document+jws', $claims, 'root');
    }

    public static function revocations(string $name = 'list'): string
    {
        return self::all()['revocations'][$name];
    }

    /** @return array{name: string, document: string, token: string} */
    public static function entitlement(string $name = 'pro install'): array
    {
        foreach (self::all()['entitlements'] as $vector) {
            if ($vector['name'] === $name) {
                return $vector;
            }
        }
        throw new \OutOfBoundsException($name);
    }

    /** @param array<string, mixed> $claims */
    public static function sign(string $typ, array $claims, string $key = 'licence_1'): string
    {
        $pair = sodium_crypto_sign_seed_keypair((string) hex2bin(self::all()['keys'][$key]['seed_hex']));
        $header = ['alg' => 'EdDSA', 'typ' => $typ, 'kid' => self::all()['keys'][$key]['kid']];
        $signed = self::b64(json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) . '.'
            . self::b64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $signed . '.' . self::b64(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($pair)));
    }

    /**
     * A licence for the vectors' install.
     *
     * @param array<string, mixed> $with
     */
    public static function licence(int $iat, array $with = [], string $key = 'licence_1'): string
    {
        return self::sign('p202-entitlement+jws', $with + [
            'iss' => self::ISSUER,
            'jti' => 'ent_' . md5($iat . json_encode($with)),
            'sub' => self::all()['install']['sub'],
            'tracking_domain' => self::DOMAIN,
            'license_class' => 'clickserver_pro',
            'iat' => $iat,
            'exp' => $iat + 35 * self::DAY,
            'grace_until' => $iat + 35 * self::DAY,
        ], $key);
    }

    /** The tenant the vectors' partner licence is for. */
    public static function tenant(?string $domain = null): Identity
    {
        $claims = self::claims(self::entitlement('partner tenant with 30 days of grace')['token']);

        return new Identity($claims['sub'], $claims['deployment_id'], $domain ?? $claims['tracking_domain']);
    }

    /**
     * A licence the vectors' partner issues that tenant: 35 days, and 30 of grace.
     *
     * @param array<string, mixed> $with
     */
    public static function tenantLicence(int $iat, array $with = [], string $key = 'partner_1'): string
    {
        return self::sign('p202-entitlement+jws', $with + [
            'jti' => 'ent_' . md5($iat . json_encode($with)),
            'iat' => $iat,
            'exp' => $iat + 35 * self::DAY,
            'grace_until' => $iat + 65 * self::DAY,
        ] + self::claims(self::entitlement('partner tenant with 30 days of grace')['token']), $key);
    }

    /** @param list<string> $revoked */
    public static function revocationsAt(int $iat, array $revoked, string $key = 'licence_1'): string
    {
        return self::sign('p202-revocations+jws', ['iss' => $key === 'partner_1' ? self::PARTNER : self::ISSUER, 'iat' => $iat, 'revoked' => $revoked], $key);
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> a token's claims, unchecked */
    public static function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true, 32, JSON_THROW_ON_ERROR);
    }
}
