<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * A search term ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportTerm extends \stdClass
{
    public mixed $campaign = null;
    public mixed $adgroup = null;
    public mixed $text = null;
    public mixed $raw = null;
    public mixed $added = null;
    public mixed $kw = null;
    public mixed $impr = null;
    public mixed $clicks = null;
    public mixed $cost = null;
    public mixed $conv = null;
    public mixed $value = null;
}
