<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** How a column that is there compares with the one a definition asks for (ColumnType::fit()). */
enum Fit: string
{
    case Same = 'same';
    /** It holds every value the definition's column holds, and more. */
    case Wider = 'wider';
    /** Of the same kind, but it cuts or refuses some of them. */
    case Narrower = 'narrower';
    /** Of another kind, or not one this can read. */
    case Different = 'different';

    public function holds(): bool
    {
        return $this === self::Same || $this === self::Wider;
    }
}
