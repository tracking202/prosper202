<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\MockObject\MockObject;

/** A mysqli mock answers Connection::atOneMoment()'s snapshot as the server does; a mock left alone refuses it. */
final class BeginsASnapshot
{
    public static function on(\mysqli&MockObject $db): \mysqli&MockObject
    {
        $db->method('query')->willReturnCallback(static fn (string $sql): bool => str_starts_with($sql, 'SET TRANSACTION '));
        foreach (['begin_transaction', 'commit', 'rollback'] as $boundary) {
            $db->method($boundary)->willReturn(true);
        }

        return $db;
    }
}
