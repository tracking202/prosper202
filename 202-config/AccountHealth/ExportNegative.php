<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * A negative keyword ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportNegative extends \stdClass
{
    public mixed $campaign = null;
    public mixed $adgroup = null;
    public mixed $text = null;
    public mixed $match = null;
    public mixed $level = null;
    public mixed $status = null;
}
