<?php

declare(strict_types=1);

namespace Tests\Extension;

use PHPUnit\Framework\Assert;

/**
 * What extension API 1 promised, read from the record `p202 extension test`
 * is built with. A minor adds fields; one that is gone, or of another type,
 * takes a new major and a new record.
 */
final class ExtensionApiRecord
{
    public const string FILE = 'go-cli/internal/extensioncheck/extension-api.v1.json';

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $text = file_get_contents(dirname(__DIR__, 2) . '/' . self::FILE);
        Assert::assertIsString($text);

        return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
    }

    /** @param string $body the envelope as it is sent */
    public static function assertEvent(string $event, string $body): void
    {
        $record = self::read()['events'];
        Assert::assertArrayHasKey($event, $record, 'the record has no example of ' . $event);
        self::assertMessage($event, $record[$event]['data'], $body);
    }

    public static function assertHook(string $hook, string $body): void
    {
        self::assertMessage($hook, self::read()['hooks'][$hook]['data'], $body);
    }

    /** @param array<string, mixed> $data the answer's data, as the controller made it */
    public static function assertSelf(array $data): void
    {
        $sent = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        Assert::assertSame([], self::missing(self::read()['self'], $sent, 'self'));
    }

    public static function assertSlotToken(string $claims): void
    {
        Assert::assertSame(
            [],
            self::missing(self::read()['slot_token'], json_decode($claims, true, 64, JSON_THROW_ON_ERROR), 'claims')
        );
    }

    /**
     * What was recorded and is gone or of another type, by path.
     *
     * @return list<string>
     */
    public static function missing(mixed $recorded, mixed $sent, string $at): array
    {
        if ($recorded === null) {
            // Recorded as null: null and a value are both sent.
            return [];
        }
        if (!is_array($recorded)) {
            $number = static fn (mixed $v): bool => is_int($v) || is_float($v);

            return get_debug_type($recorded) === get_debug_type($sent) || ($number($recorded) && $number($sent))
                ? []
                : [$at . ' was ' . get_debug_type($recorded) . ' and is ' . get_debug_type($sent)];
        }
        if (
            !is_array($sent)
            || ($recorded !== [] && $sent !== [] && array_is_list($recorded) !== array_is_list($sent))
        ) {
            return [$at . ' was ' . (array_is_list($recorded) ? 'a list' : 'an object') . ' and is not'];
        }
        if (array_is_list($recorded)) {
            return $recorded === [] || $sent === [] ? [] : self::missing($recorded[0], $sent[0], $at . '[0]');
        }
        $missing = [];
        foreach ($recorded as $key => $value) {
            $missing = [
                ...$missing,
                ...(array_key_exists($key, $sent) ? self::missing(
                    $value,
                    $sent[$key],
                    "$at.$key"
                ) : ["$at.$key is gone"]),
            ];
        }

        return $missing;
    }

    /** @param array<string, mixed> $data */
    private static function assertMessage(string $name, array $data, string $body): void
    {
        $recorded = [
            'type' => $name . '.v1',
            'timestamp' => '',
            'data' => $data,
            'id' => '',
            'event' => $name,
            'occurred_at' => 0,
        ];
        $sent = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        Assert::assertSame([], self::missing($recorded, $sent, $name));
        Assert::assertSame([$name . '.v1', $name], [$sent['type'], $sent['event']]);
    }
}
