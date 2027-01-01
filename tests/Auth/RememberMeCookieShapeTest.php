<?php

declare(strict_types=1);

namespace Tests\Auth;

use AUTH;
use PHPUnit\Framework\TestCase;

/**
 * The remember-me cookie is read only in the shape remember_me_on_auth()
 * writes it, before any part of it reaches a query.
 */
final class RememberMeCookieShapeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../202-config/functions-auth.php';
    }

    private static function key(): string
    {
        return str_repeat('aZ09', 12);
    }

    private static function sig(): string
    {
        return hash_hmac('sha256', '7-' . self::key(), 'secret');
    }

    public function testTheShapeTheSignInWritesIsRead(): void
    {
        $this->assertSame(['7', self::key(), self::sig()], AUTH::parseRememberMeCookie('7-' . self::key() . '-' . self::sig()));
        $this->assertSame(['4294967295', self::key(), self::sig()], AUTH::parseRememberMeCookie('4294967295-' . self::key() . '-' . self::sig()));
    }

    /** @return array<string, array{0: mixed}> */
    public static function refused(): array
    {
        $key = self::key();
        $sig = self::sig();

        return [
            'not a string' => [['7', $key, $sig]],
            'null' => [null],
            'empty' => [''],
            'letter in the id' => ['7a-' . $key . '-' . $sig],
            'space in the id' => ['7 -' . $key . '-' . $sig],
            'id of 0' => ['0-' . $key . '-' . $sig],
            'leading zero' => ['07-' . $key . '-' . $sig],
            'id of 11 digits' => ['12345678901-' . $key . '-' . $sig],
            'signed id' => ['+7-' . $key . '-' . $sig],
            'short key' => ['7-' . substr($key, 1) . '-' . $sig],
            'long key' => ['7-' . $key . 'a-' . $sig],
            'dot in the key' => ['7-' . substr($key, 1) . '.-' . $sig],
            'uppercase signature' => ['7-' . $key . '-' . strtoupper($sig)],
            'short signature' => ['7-' . $key . '-' . substr($sig, 1)],
            'fourth part' => ['7-' . $key . '-' . $sig . '-x'],
            'two parts' => ['7-' . $key],
            'trailing newline' => ['7-' . $key . '-' . $sig . "\n"],
        ];
    }

    /** @dataProvider refused */
    public function testAnythingElseIsRefused(mixed $cookie): void
    {
        $this->assertNull(AUTH::parseRememberMeCookie($cookie));
    }
}
