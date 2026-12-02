<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * An ad group ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportGroup extends \stdClass
{
    public mixed $campaign = null;
    public mixed $name = null;
    public mixed $kws = null;
    public mixed $ads = null;
    public mixed $explicit = null;
    public mixed $status = null;
    public mixed $key = null;
    public mixed $live = null;
    public mixed $c = null;
}
