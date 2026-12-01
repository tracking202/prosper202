<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;

/** A resource with one field of each kind the base controller reads, for tests that need no database. */
final class StrictReaderFields extends Controller
{
    protected function tableName(): string
    {
        return 'strict_reader_fields';
    }

    protected function primaryKey(): string
    {
        return 'id';
    }

    protected function fields(): array
    {
        return [
            'whole' => ['type' => 'i', 'range' => [PHP_INT_MIN, PHP_INT_MAX]],
            'amount' => ['type' => 'd'],
            'cents' => ['type' => 'd', 'range' => [-999999.99, 999999.99], 'scale' => 2],
        ];
    }
}
