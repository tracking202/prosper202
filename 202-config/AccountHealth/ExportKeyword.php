<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * A keyword ExportReader read. A \stdClass, as the checks were written
 * for, with its fields declared: an export can hold tens of thousands of
 * rows, and a declared field takes a fraction of a dynamic one's memory.
 */
final class ExportKeyword extends \stdClass
{
    public mixed $campaign = null;
    public mixed $adgroup = null;
    public mixed $status = null;
    public mixed $gstatus = null;
    public mixed $cstatus = null;
    public mixed $impr = null;
    public mixed $clicks = null;
    public mixed $cost = null;
    public mixed $conv = null;
    public mixed $value = null;
    public mixed $text = null;
    public mixed $raw = null;
    public mixed $match = null;
    public mixed $qs = null;
    public mixed $ectr = null;
    public mixed $arel = null;
    public mixed $lp = null;
    public mixed $url = null;
    public mixed $live = null;
    public mixed $c = null;
    public mixed $tracked = null;
    public mixed $googleConv = null;
    public mixed $googleValue = null;
    public mixed $trackedConv = null;
    public mixed $trackedValue = null;
    /** The share of the row's clicks whose sales its count covers (TrackedSales; 1 for Google's own). */
    public mixed $cover = null;
    public mixed $trackedCover = null;
    /** Whose count conv holds now: TrackedSales::PROSPER202 or TrackedSales::GOOGLE. */
    public mixed $countedBy = null;
}
